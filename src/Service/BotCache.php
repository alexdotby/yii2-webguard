<?php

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
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use Yii;
use yii\base\Component;
use yii\caching\TagDependency;

class BotCache extends Component
{
    const CACHE_TAG = 'webguard.bots';

    /** @var int Состояние: бот подтверждён */
    const STATE_VALID = 1;

    /** @var int Состояние: подтверждённый фейк */
    const STATE_FAKE = 0;

    /** @var int Состояние: WHOIS недоступен */
    const STATE_UNKNOWN = 2;

    /** @var string Префикс ключа — сохранён от Joomla-версии для читаемости */
    public $prefix = 'webguard:bot:';

    /** @var int TTL успешной проверки в секундах */
    public $ttl = 86400;

    /** @var int TTL отрицательного ответа */
    public $negativeTtl = 300;

    /**
     * @var int TTL ответа «WHOIS недоступен».
     *
     * 60 секунд здесь означало, что при недоступном whois проверка
     * повторяется практически на каждом запросе робота: обход сайта
     * роботом с одним и тем же IP давал новую пару DNS+WHOIS-попыток
     * каждую минуту. Час — компромисс: не держим неверный вердикт
     * слишком долго и не устраиваем шторм запросов.
     */
    public $unknownTtl = 3600;

    /**
     * Читает состояние проверки бота.
     *
     * @param string $ip
     * @param string $botName
     * @return int|null Одна из констант STATE_* либо null, если в кэше нет
     */
    public function get($ip, $botName)
    {
        $cache = Yii::$app !== null ? Yii::$app->getCache() : null;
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
     *
     * @param string $ip
     * @param string $botName
     * @param int    $state
     * @return void
     */
    public function set($ip, $botName, $state)
    {
        $cache = Yii::$app !== null ? Yii::$app->getCache() : null;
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
     *
     * @param string $ip
     * @param string $botName
     * @return void
     */
    public function delete($ip, $botName)
    {
        $cache = Yii::$app !== null ? Yii::$app->getCache() : null;
        if ($cache !== null) {
            $cache->delete($this->key($ip, $botName));
        }
    }

    /**
     * Сбрасывает весь кэш проверок ботов.
     *
     * @return void
     */
    public function flush()
    {
        $cache = Yii::$app !== null ? Yii::$app->getCache() : null;
        if ($cache === null) {
            return;
        }

        TagDependency::invalidate($cache, [self::CACHE_TAG]);
    }

    /**
     * TTL по состоянию проверки.
     *
     * @param int $state
     * @return int
     */
    public function ttlFor($state)
    {
        if ($state === self::STATE_FAKE) {
            return $this->negativeTtl;
        }

        if ($state === self::STATE_UNKNOWN) {
            return $this->unknownTtl;
        }

        return $this->ttl;
    }

    /**
     * Ключ кэша по паре IP + имя бота.
     *
     * Имя бота обязано входить в ключ: вердикт «этот IP не принадлежит
     * этому боту» описывает ПАРУ, а не IP. При ключе только по IP запись,
     * полученная для поддельного Googlebot, блокировала бы и настоящего
     * робота, пришедшего с того же IP под своим именем, — например,
     * Perplexity на том же хосте AWS.
     *
     * От шторма повторных проверок защищает не ключ, а unknownTtl: без
     * данных whois вердикт теперь держится час, поэтому обход сайта с
     * одного IP не порождает пару DNS+WHOIS на каждый запрос.
     *
     * @param string      $ip
     * @param string|null $botName
     * @return string
     */
    protected function key($ip, $botName = null)
    {
        return $this->prefix . md5($ip . '|' . ($botName === null ? '' : $botName));
    }
}
