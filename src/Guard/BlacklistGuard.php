<?php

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
 * @package alexdotby\webguard\Guard
 */

namespace alexdotby\webguard\Guard;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\Csv;
use alexdotby\webguard\Support\Ip;
use alexdotby\webguard\Support\UrlMatcher;

class BlacklistGuard extends BaseGuard
{
    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param Blocker             $blocker
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Выполняет оба правила (совместимость с интерфейсом GuardInterface).
     *
     * @param RequestContext $ctx
     * @return bool всегда false: блокировка не возвращает управление
     */
    public function check(RequestContext $ctx)
    {
        $this->checkIp($ctx);
        $this->checkUrl($ctx);

        return false;
    }

    /**
     * Правило IP: жёсткая блокировка без капчи.
     *
     * @param RequestContext $ctx
     * @return void
     */
    public function checkIp(RequestContext $ctx)
    {
        if (!$this->settings->bool('blacklist_enabled')) {
            return;
        }

        if (!$this->settings->bool('bl_ip_enabled') || !$this->matchesIp($ctx)) {
            return;
        }

        $this->logBlock('IP', $ctx->getIp());
        $this->blocker->block('BLACKLIST');
    }

    /**
     * Правило URL: блокировка либо капча (в зависимости от captcha_enabled).
     *
     * @param RequestContext $ctx
     * @return void
     */
    public function checkUrl(RequestContext $ctx)
    {
        if (!$this->settings->bool('blacklist_enabled')) {
            return;
        }

        if (!$this->settings->bool('bl_url_enabled') || !$this->matchesUrl($ctx)) {
            return;
        }

        $this->logBlock('URL', $ctx->getRequestUri());
        $this->blockOrCaptcha('BLACKLIST_URL');
    }

    /**
     * Находится ли IP посетителя в чёрном списке.
     *
     * @param RequestContext $ctx
     * @return bool
     */
    public function matchesIp(RequestContext $ctx)
    {
        if ($ctx->getIp() === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('bl_ip_list', ''));
        if ($entries === []) {
            return false;
        }

        return Ip::inAny($ctx->getIp(), $entries);
    }

    /**
     * Совпадает ли URL запроса с маской из чёрного списка.
     *
     * @param RequestContext $ctx
     * @return bool
     */
    public function matchesUrl(RequestContext $ctx)
    {
        if ($ctx->getRequestUri() === '') {
            return false;
        }

        $entries = Csv::multiline($this->settings->string('bl_url_list', ''));
        if ($entries === []) {
            return false;
        }

        return UrlMatcher::matchAny($ctx->getRequestUri(), $entries);
    }

    /**
     * Логирует блокировку по чёрному списку.
     *
     * @param string $rule
     * @param string $detail
     * @return void
     */
    protected function logBlock($rule, $detail = '')
    {
        $this->logger->event(
            'BLACKLIST_' . $rule,
            'Blacklisted by ' . $rule . ($detail !== '' ? ': ' . $detail : ''),
            ['rule' => $rule, 'detail' => $detail]
        );
    }
}
