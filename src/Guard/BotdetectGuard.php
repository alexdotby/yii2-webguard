<?php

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
 * @package alexdotby\webguard\Guard
 */

namespace alexdotby\webguard\Guard;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\BotCache;
use alexdotby\webguard\Service\BotVerifier;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\BotMatcher;
use alexdotby\webguard\Support\Csv;

class BotdetectGuard extends BaseGuard
{
    /** @var BotVerifier */
    private $verifier;

    /** @var BotCache */
    private $cache;

    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param Blocker             $blocker
     * @param BotVerifier         $verifier
     * @param BotCache            $cache
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        BotVerifier $verifier,
        BotCache $cache,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        $this->verifier = $verifier;
        $this->cache    = $cache;

        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Проверяет, не маскируется ли посетитель под поискового робота.
     *
     * @param RequestContext $ctx
     * @return bool всегда false: блокировка не возвращает управление
     */
    public function check(RequestContext $ctx)
    {
        if (!$this->settings->bool('botdetect_enabled')) {
            return false;
        }

        if ($ctx->getUserAgent() === '') {
            return false;
        }

        $knownBots  = Csv::knownBots($this->settings->string('botdetect_known_bots', ''));
        $matchedBot = BotMatcher::detectBot($ctx->getUserAgent(), $knownBots);

        if ($matchedBot === null) {
            return false; // не робот — пропускаем
        }

        // DNS-проверка отключена — считаем бота легитимным.
        if (!$this->settings->bool('botdetect_dns_verify', true)) {
            return false;
        }

        if ($ctx->getIp() === '') {
            return false;
        }

        if ($this->verifyBotIp($ctx, $matchedBot, BotMatcher::domainsOf($matchedBot, $knownBots), BotMatcher::ownersOf($matchedBot, $knownBots), BotMatcher::rangesOf($matchedBot, $knownBots))) {
            return false;
        }

        // Страны-исключения: блокировка фейк-ботов для них не действует.
        $bypassCountries = RequestContext::countries($this->settings->string('botdetect_country_bypass', ''));
        if ($bypassCountries !== [] && in_array(strtoupper($ctx->getCountry()), $bypassCountries, true)) {
            $this->logger->event(
                'FAKEBOT_BYPASS_COUNTRY',
                'Fake bot ' . $matchedBot . ' from ' . $ctx->getCountry() . ' — allowed by country bypass'
            );

            return false;
        }

        $this->blockOrCaptcha('FAKEBOT_' . strtoupper($matchedBot));

        return false;
    }

    /**
     * Двухэтапная проверка IP бота с кэшированием результата.
     *
     * @param RequestContext $ctx
     * @param string         $botName
     * @param string[]       $allowedDomains
     * @param string[]       $allowedOwners Слова-владельцы для WHOIS-этапа
     * @param string[]       $allowedRanges IP/CIDR-диапазоны бота
     * @return bool true — бот легитимен
     */
    protected function verifyBotIp(RequestContext $ctx, $botName, array $allowedDomains, array $allowedOwners = [], array $allowedRanges = [])
    {
        $state = $this->cache->get($ctx->getIp(), $botName);

        if ($state !== null) {
            // STATE_FAKE — подтверждённый фейк в рамках TTL, остальные — пропуск.
            return $state !== BotCache::STATE_FAKE;
        }

        // Этап 0: IP/CIDR из белого списка (для роботов без обратной зоны).
        if (BotMatcher::ipInRanges($ctx->getIp(), $allowedRanges)) {
            $this->logger->event(
                'BOT_RANGE_OK',
                'Bot ' . $botName . ' matched configured IP range: ' . $ctx->getIp()
            );
            $this->cache->set($ctx->getIp(), $botName, BotCache::STATE_VALID);

            return true;
        }

        // Этап 1: Reverse DNS + Forward DNS.
        if ($this->verifier->dnsVerify($ctx->getIp(), $allowedDomains)) {
            $this->cache->set($ctx->getIp(), $botName, BotCache::STATE_VALID);

            return true;
        }

        // Причина отказа DNS видна только в журнале: без этой записи
        // обратные зоны не попадали в лог вообще, и «робот заблокирован»
        // выглядело как беспричинное событие.
        $this->logger->event(
            'BOT_DNS_FAIL',
            'DNS check failed for ' . $botName . ' IP: ' . $ctx->getIp()
            . ' (PTR/forward mismatch or missing PTR)'
        );

        // Этап 2: WHOIS-фолбэк.
        if ($this->settings->bool('botdetect_whois_fallback', true)) {
            $result = $this->verifier->whoisVerify($ctx->getIp(), $allowedDomains, $allowedOwners);

            if ($result === true) {
                $this->logger->event('BOT_WHOIS_OK', 'Bot passed WHOIS fallback: ' . $botName);
                $this->cache->set($ctx->getIp(), $botName, BotCache::STATE_VALID);

                return true;
            }

            if ($result === null) {
                // Не подтверждён, но и не опровергнут: WHOIS недоступен
                // либо данных о владельце недостаточно. Пропускаем.
                $this->logger->event(
                    'BOT_WHOIS_EMPTY',
                    'WHOIS inconclusive for ' . $botName . ' IP: ' . $ctx->getIp() . ' — allowed (cached)'
                );
                $this->cache->set($ctx->getIp(), $botName, BotCache::STATE_UNKNOWN);

                return true;
            }

            // $result === false — сеть принадлежит другому оператору.
            $this->logger->event(
                'BOT_WHOIS_FOREIGN',
                'Fake bot ' . $botName . ': IP ' . $ctx->getIp() . ' belongs to another operator — blocked'
            );
        }

        // Обе проверки провалены — фейк.
        $this->cache->set($ctx->getIp(), $botName, BotCache::STATE_FAKE);

        return false;
    }
}
