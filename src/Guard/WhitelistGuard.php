<?php

declare(strict_types=1);

namespace acme\webguard\Guard;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Service\Blocker;
use acme\webguard\Service\BypassCookie;
use acme\webguard\Service\CaptchaService;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Settings;
use acme\webguard\Support\Csv;
use acme\webguard\Support\DomainMatcher;
use acme\webguard\Support\Ip;
use acme\webguard\Support\Tracking;
use acme\webguard\Support\UrlMatcher;

/**
 * Белый список: кука _bypass, UTM/click-id, IP/CIDR, Referrer, URL.
 *
 * Порт AdvancedWebGuardWhitelist. Логика разбита на независимые публичные
 * методы, потому что главный конвейер вызывает их в разном порядке:
 * кука и URL проверяются отдельно от остальных правил (см. Webguard::guard()).
 *
 * @package acme\webguard\Guard
 */
class WhitelistGuard extends BaseGuard
{
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        private readonly BypassCookie $bypassCookie,
        ?CaptchaService $captcha = null,
        array $config = [],
    ) {
        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Проверка куки _bypass.
     *
     * ВАЖНО: не зависит от whitelist_enabled — кука имеет наивысший приоритет
     * и пропускает запрос даже при включённой URL-блокировке чёрного списка.
     */
    public function bypassCookieAllowed(RequestContext $ctx): bool
    {
        if (!$ctx->hasBypassCookie()) {
            return false;
        }

        $this->logPass('COOKIE', '_bypass');

        return true;
    }

    /**
     * Все правила белого списка по порядку плагина: UTM → IP → Referrer → URL.
     *
     * @return bool true — запрос пропущен по одному из правил
     */
    public function check(RequestContext $ctx): bool
    {
        if ($this->bypassCookieAllowed($ctx)) {
            return true;
        }

        if (!$this->settings->bool('whitelist_enabled')) {
            return false;
        }

        if ($this->settings->bool('wl_utm_enabled', true) && $this->checkUtm($ctx)) {
            $this->logPass('UTM', $ctx->param('utm_source') !== '' ? $ctx->param('utm_source') : 'click_id');

            return true;
        }

        if ($this->settings->bool('wl_ip_enabled') && $this->checkIp($ctx)) {
            $this->logPass('IP', $ctx->ip);

            return true;
        }

        if ($this->settings->bool('wl_ref_enabled') && $this->checkReferrer($ctx)) {
            $this->logPass('REF', $ctx->referrer);

            return true;
        }

        if ($this->settings->bool('wl_url_enabled') && $this->matchesUrl($ctx)) {
            $this->logPass('URL', $ctx->requestUri);

            return true;
        }

        return false;
    }

    // -----------------------------------------------------------------
    //  Правило 1: UTM и клик-идентификаторы
    // -----------------------------------------------------------------

    /**
     * Пропускает посетителей с UTM-метками или клик-идентификаторами.
     *
     * В режиме 'any' достаточно любого UTM/click-id, в режиме 'strict' —
     * только utm_source из списка wl_utm_sources ('*' — любой).
     */
    public function checkUtm(RequestContext $ctx): bool
    {
        $mode = $this->settings->string('wl_utm_mode', 'any');

        if ($mode === 'any') {
            if ($this->hasAnyUtmParam($ctx) || $this->hasAnyClickId($ctx)) {
                $this->setBypassCookie();

                return true;
            }

            return false;
        }

        // Режим 'strict'
        $utmSource = $ctx->param('utm_source');
        if ($utmSource === '') {
            return false;
        }

        $sources = Csv::multiline($this->settings->string('wl_utm_sources', ''));
        if ($sources === []) {
            return false;
        }

        if (in_array('*', $sources, true)) {
            $this->setBypassCookie();

            return true;
        }

        $caseSensitive = $this->settings->bool('wl_utm_case_sensitive');

        foreach ($sources as $allowed) {
            $match = $caseSensitive
                ? $utmSource === $allowed
                : strcasecmp($utmSource, $allowed) === 0;

            if ($match) {
                $this->setBypassCookie();

                return true;
            }
        }

        return false;
    }

    /**
     * Есть ли в запросе любой стандартный UTM-параметр.
     */
    public function hasAnyUtmParam(RequestContext $ctx): bool
    {
        return $ctx->hasAnyParam(Tracking::UTM_KEYS);
    }

    /**
     * Есть ли клик-идентификатор из включённых групп.
     */
    public function hasAnyClickId(RequestContext $ctx): bool
    {
        foreach (Tracking::clickGroups() as $flag => $keys) {
            if (!$this->settings->bool($flag, true)) {
                continue;
            }

            if ($ctx->hasAnyParam($keys)) {
                return true;
            }
        }

        return false;
    }

    // -----------------------------------------------------------------
    //  Правило 2: IP / CIDR
    // -----------------------------------------------------------------

    /**
     * Пропускает посетителей с разрешённых IP/CIDR (кука _bypass НЕ ставится —
     * как и в плагине, IP-правило куку не устанавливает).
     */
    public function checkIp(RequestContext $ctx): bool
    {
        if ($ctx->ip === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('wl_ip_list', ''));
        if ($entries === []) {
            return false;
        }

        return Ip::inAny($ctx->ip, $entries);
    }

    // -----------------------------------------------------------------
    //  Правило 3: Referrer
    // -----------------------------------------------------------------

    /**
     * Пропускает посетителей с доверенных доменов (ставит куку _bypass).
     */
    public function checkReferrer(RequestContext $ctx): bool
    {
        $host = DomainMatcher::hostFromUrl($ctx->referrer);
        if ($host === '') {
            return false;
        }

        $patterns = Csv::multiline($this->settings->string('wl_ref_domains', ''));
        if ($patterns === []) {
            return false;
        }

        if (DomainMatcher::matchAny($host, $patterns)) {
            $this->setBypassCookie();

            return true;
        }

        return false;
    }

    // -----------------------------------------------------------------
    //  Правило 4: URL (публичный — вызывается и из основного конвейера)
    // -----------------------------------------------------------------

    /**
     * Совпадает ли URL запроса с маской из белого списка.
     *
     * Кука _bypass НЕ устанавливается: правило действует только на текущий запрос.
     */
    public function matchesUrl(RequestContext $ctx): bool
    {
        if ($ctx->requestUri === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('wl_url_list', ''));
        if ($entries === []) {
            return false;
        }

        return UrlMatcher::matchAny($ctx->requestUri, $entries);
    }

    // -----------------------------------------------------------------
    //  Служебное
    // -----------------------------------------------------------------

    /**
     * Ставит куку _bypass (делегирует в сервис — вместо статического Utils).
     */
    protected function setBypassCookie(): void
    {
        $this->bypassCookie->set();
    }

    /**
     * Логирует пропуск по белому списку.
     */
    protected function logPass(string $rule, string $detail = ''): void
    {
        if (!$this->settings->bool('whitelist_log', true)) {
            return;
        }

        $this->logger->event(
            'WHITELIST_' . $rule,
            'Whitelisted by ' . $rule . ($detail !== '' ? ': ' . $detail : ''),
            ['rule' => $rule, 'detail' => $detail]
        );
    }
}
