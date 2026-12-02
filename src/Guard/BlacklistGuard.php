<?php

declare(strict_types=1);

namespace acme\webguard\Guard;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Service\Blocker;
use acme\webguard\Service\CaptchaService;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Settings;
use acme\webguard\Support\Csv;
use acme\webguard\Support\Ip;
use acme\webguard\Support\UrlMatcher;

/**
 * Чёрный список: блокировка по IP и по URL-маскам.
 *
 * Порт AdvancedWebGuardBlacklist. Правила разделены на два публичных метода,
 * потому что конвейер вызывает их в разных местах:
 *   - checkUrl() — ДО белого списка IP (URL-блокировка приоритетнее белого IP);
 *   - checkIp()  — ПОСЛЕ белого списка (жёсткая блокировка без капчи).
 *
 * IP-правило всегда блокирует жёстко, URL-правило — через blockOrCaptcha()
 * (то есть с капчей, если она включена) — как в плагине.
 *
 * @package acme\webguard\Guard
 */
class BlacklistGuard extends BaseGuard
{
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        ?CaptchaService $captcha = null,
        array $config = [],
    ) {
        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Выполняет оба правила (совместимость с интерфейсом GuardInterface).
     *
     * @return bool всегда false: блокировка не возвращает управление
     */
    public function check(RequestContext $ctx): bool
    {
        $this->checkIp($ctx);
        $this->checkUrl($ctx);

        return false;
    }

    /**
     * Правило IP: жёсткая блокировка без капчи.
     */
    public function checkIp(RequestContext $ctx): void
    {
        if (!$this->settings->bool('blacklist_enabled')) {
            return;
        }

        if (!$this->settings->bool('bl_ip_enabled') || !$this->matchesIp($ctx)) {
            return;
        }

        $this->logBlock('IP', $ctx->ip);
        $this->blocker->block('BLACKLIST');
    }

    /**
     * Правило URL: блокировка либо капча (в зависимости от captcha_enabled).
     */
    public function checkUrl(RequestContext $ctx): void
    {
        if (!$this->settings->bool('blacklist_enabled')) {
            return;
        }

        if (!$this->settings->bool('bl_url_enabled') || !$this->matchesUrl($ctx)) {
            return;
        }

        $this->logBlock('URL', $ctx->requestUri);
        $this->blockOrCaptcha('BLACKLIST_URL');
    }

    /**
     * Находится ли IP посетителя в чёрном списке.
     */
    public function matchesIp(RequestContext $ctx): bool
    {
        if ($ctx->ip === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('bl_ip_list', ''));
        if ($entries === []) {
            return false;
        }

        return Ip::inAny($ctx->ip, $entries);
    }

    /**
     * Совпадает ли URL запроса с маской из чёрного списка.
     */
    public function matchesUrl(RequestContext $ctx): bool
    {
        if ($ctx->requestUri === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('bl_url_list', ''));
        if ($entries === []) {
            return false;
        }

        return UrlMatcher::matchAny($ctx->requestUri, $entries);
    }

    /**
     * Логирует блокировку по чёрному списку.
     */
    protected function logBlock(string $rule, string $detail = ''): void
    {
        $this->logger->event(
            'BLACKLIST_' . $rule,
            'Blacklisted by ' . $rule . ($detail !== '' ? ': ' . $detail : ''),
            ['rule' => $rule, 'detail' => $detail]
        );
    }
}
