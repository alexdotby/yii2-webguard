<?php

declare(strict_types=1);

namespace acme\webguard\Guard;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Service\Blocker;
use acme\webguard\Service\BotCache;
use acme\webguard\Service\BotVerifier;
use acme\webguard\Service\CaptchaService;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Settings;
use acme\webguard\Support\BotMatcher;
use acme\webguard\Support\Csv;

/**
 * Обнаружение поддельных поисковых роботов.
 *
 * Порт AdvancedWebGuardBotdetect. Самый тяжёлый guard (DNS + WHOIS), поэтому
 * стоит последним в конвейере.
 *
 * Алгоритм сохранён 1:1:
 *   1. User-Agent совпал с известным ботом;
 *   2. Reverse DNS + Forward DNS подтвердили принадлежность IP;
 *   3. если DNS не прошёл — WHOIS-фолбэк (true / false / null);
 *   4. результат кэшируется с TTL по состоянию (см. BotCache);
 *   5. страны из botdetect_country_bypass пропускаются.
 *
 * @package acme\webguard\Guard
 */
class BotdetectGuard extends BaseGuard
{
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        private readonly BotVerifier $verifier,
        private readonly BotCache $cache,
        ?CaptchaService $captcha = null,
        array $config = [],
    ) {
        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Проверяет, не маскируется ли посетитель под поискового робота.
     *
     * @return bool всегда false: блокировка не возвращает управление
     */
    public function check(RequestContext $ctx): bool
    {
        if (!$this->settings->bool('botdetect_enabled')) {
            return false;
        }

        if ($ctx->userAgent === '') {
            return false;
        }

        $knownBots  = Csv::knownBots($this->settings->string('botdetect_known_bots', ''));
        $matchedBot = BotMatcher::detectBot($ctx->userAgent, $knownBots);

        if ($matchedBot === null) {
            return false; // не робот — пропускаем
        }

        // DNS-проверка отключена — считаем бота легитимным.
        if (!$this->settings->bool('botdetect_dns_verify', true)) {
            return false;
        }

        if ($ctx->ip === '') {
            return false;
        }

        if ($this->verifyBotIp($ctx, $matchedBot, BotMatcher::domainsOf($matchedBot, $knownBots))) {
            return false;
        }

        // Страны-исключения: блокировка фейк-ботов для них не действует.
        $bypassCountries = RequestContext::countries($this->settings->string('botdetect_country_bypass', ''));
        if ($bypassCountries !== [] && in_array(strtoupper($ctx->country), $bypassCountries, true)) {
            $this->logger->event(
                'FAKEBOT_BYPASS_COUNTRY',
                'Fake bot ' . $matchedBot . ' from ' . $ctx->country . ' — allowed by country bypass'
            );

            return false;
        }

        $this->blockOrCaptcha('FAKEBOT_' . strtoupper($matchedBot));

        return false;
    }

    /**
     * Двухэтапная проверка IP бота с кэшированием результата.
     *
     * @param string[] $allowedDomains
     * @return bool true — бот легитимен
     */
    protected function verifyBotIp(RequestContext $ctx, string $botName, array $allowedDomains): bool
    {
        $state = $this->cache->get($ctx->ip, $botName);

        if ($state !== null) {
            // STATE_FAKE — подтверждённый фейк в рамках TTL, остальные — пропуск.
            return $state !== BotCache::STATE_FAKE;
        }

        // Этап 1: Reverse DNS + Forward DNS.
        if ($this->verifier->dnsVerify($ctx->ip, $allowedDomains)) {
            $this->cache->set($ctx->ip, $botName, BotCache::STATE_VALID);

            return true;
        }

        // Этап 2: WHOIS-фолбэк.
        if ($this->settings->bool('botdetect_whois_fallback', true)) {
            $result = $this->verifier->whoisVerify($ctx->ip, $allowedDomains);

            if ($result === true) {
                $this->logger->event('BOT_WHOIS_OK', 'Bot passed WHOIS fallback: ' . $botName);
                $this->cache->set($ctx->ip, $botName, BotCache::STATE_VALID);

                return true;
            }

            if ($result === null) {
                // WHOIS недоступен — пропускаем с коротким TTL.
                $this->logger->event(
                    'BOT_WHOIS_EMPTY',
                    'WHOIS unavailable for ' . $botName . ' IP: ' . $ctx->ip . ' — allowed (cached 60s)'
                );
                $this->cache->set($ctx->ip, $botName, BotCache::STATE_UNKNOWN);

                return true;
            }
        }

        // Обе проверки провалены — фейк.
        $this->cache->set($ctx->ip, $botName, BotCache::STATE_FAKE);

        return false;
    }
}
