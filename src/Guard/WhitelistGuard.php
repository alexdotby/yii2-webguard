<?php

/**
 * Белый список: кука _bypass, UTM/click-id, IP/CIDR, Referrer, URL.
 *
 * Порт AdvancedWebGuardWhitelist. Логика разбита на независимые публичные
 * методы, потому что главный конвейер вызывает их в разном порядке:
 * кука и URL проверяются отдельно от остальных правил (см. Webguard::guard()).
 *
 * @package alexdotby\webguard\Guard
 */

namespace alexdotby\webguard\Guard;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\BypassCookie;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\Csv;
use alexdotby\webguard\Support\DomainMatcher;
use alexdotby\webguard\Support\Ip;
use alexdotby\webguard\Support\Tracking;
use alexdotby\webguard\Support\UrlMatcher;

class WhitelistGuard extends BaseGuard
{
    /** @var BypassCookie */
    private $bypassCookie;

    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param Blocker             $blocker
     * @param BypassCookie        $bypassCookie
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        BypassCookie $bypassCookie,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        $this->bypassCookie = $bypassCookie;

        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Проверка куки _bypass.
     *
     * ВАЖНО: не зависит от whitelist_enabled — кука имеет наивысший приоритет
     * и пропускает запрос даже при включённой URL-блокировке чёрного списка.
     *
     * @param RequestContext $ctx
     * @param bool           $dryRun true — только определить результат, не
     *                               записывая событие в журнал
     * @return bool
     */
    public function bypassCookieAllowed(RequestContext $ctx, $dryRun = false)
    {
        if (!$ctx->hasBypassCookie()) {
            return false;
        }

        $this->logPass('COOKIE', '_bypass', $dryRun);

        return true;
    }

    /**
     * Все правила белого списка по порядку плагина: UTM → IP → Referrer → URL.
     *
     * @param RequestContext $ctx
     * @param bool           $dryRun true — режим «только показать, что было бы»:
     *                               кука _bypass НЕ ставится и события в журнал
     *                               НЕ пишутся. Нужен dry-run'у, который обязан
     *                               быть безопасным наблюдателем: иначе он сам
     *                               меняет реальное поведение (выставляет куку
     *                               обхода, которая переживёт выключение dryRun).
     * @return bool true — запрос пропущен по одному из правил
     */
    public function check(RequestContext $ctx, $dryRun = false)
    {
        if ($this->bypassCookieAllowed($ctx, $dryRun)) {
            return true;
        }

        if (!$this->settings->bool('whitelist_enabled')) {
            return false;
        }

        if ($this->settings->bool('wl_utm_enabled', true) && $this->checkUtm($ctx, $dryRun)) {
            $this->logPass('UTM', $ctx->param('utm_source') !== '' ? $ctx->param('utm_source') : 'click_id', $dryRun);

            return true;
        }

        if ($this->settings->bool('wl_ip_enabled') && $this->checkIp($ctx)) {
            $this->logPass('IP', $ctx->getIp(), $dryRun);

            return true;
        }

        if ($this->settings->bool('wl_ref_enabled') && $this->checkReferrer($ctx, $dryRun)) {
            $this->logPass('REF', $ctx->getReferrer(), $dryRun);

            return true;
        }

        if ($this->settings->bool('wl_url_enabled') && $this->matchesUrl($ctx)) {
            $this->logPass('URL', $ctx->getRequestUri(), $dryRun);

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
     *
     * @param RequestContext $ctx
     * @param bool           $dryRun true — не ставить куку _bypass
     * @return bool
     */
    public function checkUtm(RequestContext $ctx, $dryRun = false)
    {
        $mode = $this->settings->string('wl_utm_mode', 'any');

        if ($mode === 'any') {
            if ($this->hasAnyUtmParam($ctx) || $this->hasAnyClickId($ctx)) {
                $this->setBypassCookie($dryRun);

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
            $this->setBypassCookie($dryRun);

            return true;
        }

        $caseSensitive = $this->settings->bool('wl_utm_case_sensitive');

        foreach ($sources as $allowed) {
            $match = $caseSensitive
                ? $utmSource === $allowed
                : strcasecmp($utmSource, $allowed) === 0;

            if ($match) {
                $this->setBypassCookie($dryRun);

                return true;
            }
        }

        return false;
    }

    /**
     * Есть ли в запросе любой стандартный UTM-параметр.
     *
     * @param RequestContext $ctx
     * @return bool
     */
    public function hasAnyUtmParam(RequestContext $ctx)
    {
        return $ctx->hasAnyParam(Tracking::UTM_KEYS);
    }

    /**
     * Есть ли клик-идентификатор из включённых групп.
     *
     * @param RequestContext $ctx
     * @return bool
     */
    public function hasAnyClickId(RequestContext $ctx)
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
     *
     * @param RequestContext $ctx
     * @return bool
     */
    public function checkIp(RequestContext $ctx)
    {
        if ($ctx->getIp() === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('wl_ip_list', ''));
        if ($entries === []) {
            return false;
        }

        return Ip::inAny($ctx->getIp(), $entries);
    }

    // -----------------------------------------------------------------
    //  Правило 3: Referrer
    // -----------------------------------------------------------------

    /**
     * Пропускает посетителей с доверенных доменов (ставит куку _bypass).
     *
     * @param RequestContext $ctx
     * @param bool           $dryRun true — не ставить куку _bypass
     * @return bool
     */
    public function checkReferrer(RequestContext $ctx, $dryRun = false)
    {
        $host = DomainMatcher::hostFromUrl($ctx->getReferrer());
        if ($host === '') {
            return false;
        }

        $patterns = Csv::multiline($this->settings->string('wl_ref_domains', ''));
        if ($patterns === []) {
            return false;
        }

        if (DomainMatcher::matchAny($host, $patterns)) {
            $this->setBypassCookie($dryRun);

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
     *
     * @param RequestContext $ctx
     * @return bool
     */
    public function matchesUrl(RequestContext $ctx)
    {
        if ($ctx->getRequestUri() === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('wl_url_list', ''));
        if ($entries === []) {
            return false;
        }

        return UrlMatcher::matchAny($ctx->getRequestUri(), $entries);
    }

    // -----------------------------------------------------------------
    //  Служебное
    // -----------------------------------------------------------------

    /**
     * Ставит куку _bypass (делегирует в сервис — вместо статического Utils).
     *
     * @param bool $dryRun true — ничего не делать: dry-run не должен оставлять
     *                     побочных эффектов, иначе выставленная им кука обхода
     *                     продолжит действовать после выключения dryRun.
     * @return void
     */
    protected function setBypassCookie($dryRun = false)
    {
        if ($dryRun) {
            return;
        }

        $this->bypassCookie->set();
    }

    /**
     * Логирует пропуск по белому списку.
     *
     * @param string $rule
     * @param string $detail
     * @param bool   $dryRun true — не писать событие в журнал
     * @return void
     */
    protected function logPass($rule, $detail = '', $dryRun = false)
    {
        if ($dryRun) {
            return;
        }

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
