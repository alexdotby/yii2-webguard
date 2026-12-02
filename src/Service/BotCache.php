<?php

declare(strict_types=1);

namespace acme\webguard\Service;

use Yii;
use yii\caching\TagDependency;

/**
 * Кэш результатов проверок ботов (DNS/WHOIS).
 *
 * Заменяет таблицу #__advanced_webguard_cache (Cache helper) на штатный
 * Yii::$app->cache. Семантика Joomla-плагина сохранена:
 *   - state=1 — бот подтверждён (TTL = cache_ttl);
 *   - state=0 — подтверждённый фейк (negative cache 300 c);
 *   - state=2 — WHOIS недоступен, пропускаем (короткий TTL 60 c).
 *
 * Все записи помечены тегом CACHE_TAG, поэтому смена списка ботов
 * инвалидирует их одним вызовом (аналог purgeNamespace('bot_')).
 *
 * @package acme\webguard\Service
 */
class BotCache extends \yii\base\Component
{
    public const CACHE_TAG = 'webguard.bots';

    /** @var string Префикс ключа — сохранён от Joomla-версии для читаемости */
    public string $prefix = 'webguard:bot:';

    /** @var int TTL успешной проверки в секундах */
    public int $ttl = 86400;

    /** @var int TTL отрицательного ответа */
    public int $negativeTtl = 300;

    /** @var int TTL ответа «WHOIS недоступен» */
    public int $unknownTtl = 60;

    /**
     * Состояния проверки.
     */
    public const STATE_VALID   = 1;
    public const STATE_FAKE    = 0;
    public const STATE_UNKNOWN = 2;

    /**
     * Читает состояние проверки бота.
     *
     * @return int|null Одна из констант STATE_* либо null, если в кэше нет
     */
    public function get(string $ip, string $botName): ?int
    {
        $cache = Yii::$app?->getCache();
        if ($cache === null) {
            return null; // без кэша проверка выполняется каждый раз
        }

        $value = $cache->get($this->key($ip, $botName));

        if ($value === false || $value === null) {
            return null;
        }

        // Значение может быть записано строкой (драйверы вроде DbCache) —
        // нормализуем к int.
        return (int) $value;
    }

    /**
     * Записывает состояние проверки бота с TTL, зависящим от состояния.
     */
    public function set(string $ip, string $botName, int $state): void
    {
        $cache = Yii::$app?->getCache();
        if ($cache === null) {
            return;
        }

        $cache->set(
            $this->key($ip, $botName),
            $state,
            $this->ttlFor($state),
            new TagDependency(['tags' => [self::CACHE_TAG]])
        );
    }

    /**
     * Удаляет запись о боте.
     */
    public function delete(string $ip, string $botName): void
    {
        Yii::$app?->getCache()?->delete($this->key($ip, $botName));
    }

    /**
     * Сбрасывает весь кэш проверок ботов.
     */
    public function flush(): void
    {
        $cache = Yii::$app?->getCache();
        if ($cache === null) {
            return;
        }

        TagDependency::invalidate($cache, [self::CACHE_TAG]);
    }

    /**
     * TTL по состоянию проверки.
     */
    public function ttlFor(int $state): int
    {
        return match ($state) {
            self::STATE_FAKE    => $this->negativeTtl,
            self::STATE_UNKNOWN => $this->unknownTtl,
            default             => $this->ttl,
        };
    }

    /**
     * Ключ кэша для пары IP + имя бота.
     */
    protected function key(string $ip, string $botName): string
    {
        return $this->prefix . md5($ip . '|' . $botName);
    }
}
