<?php

/**
 * Одна разобранная запись журнала WebGuard.
 *
 * Общий тип для всех источников: строки PHP-лога (Yii::info с категорией
 * webguard), строки access-лога nginx в формате webguard_block и записи
 * таблицы {{%webguard_log}} приводятся к одному виду, чтобы анализатор
 * работал с ними одинаково.
 *
 * @package alexdotby\webguard\Service\Log
 */

namespace alexdotby\webguard\Service\Log;

class LogEntry
{
    /** Источник: штатный PHP-лог Yii. */
    const SOURCE_PHP = 'php';

    /** Источник: access-лог nginx (формат webguard_block). */
    const SOURCE_NGINX = 'nginx';

    /** Источник: таблица {{%webguard_log}}. */
    const SOURCE_DB = 'db';

    /**
     * Строка, из которой собрана запись (SHA1) — для дедупликации, когда
     * один и тот же запрос виден сразу в PHP-логе и в access-логе nginx.
     *
     * @var string
     */
    public $fingerprint = '';

    /**
     * @var string Одно из SOURCE_*.
     */
    public $source = self::SOURCE_PHP;

    /**
     * @var string Исходный файл (для БД — 'db').
     */
    public $file = '';

    /**
     * @var int Номер строки в файле (0 для БД).
     */
    public $lineNo = 0;

    /**
     * @var int|null Метка времени Unix. null, если дату разобрать не удалось.
     */
    public $time = null;

    /**
     * @var string Исходный текст даты, как он был в логе.
     */
    public $timeRaw = '';

    /**
     * @var string IP-адрес.
     */
    public $ip = '';

    /**
     * @var string Код события (BOT_RANGE_OK, WHITELIST_REF, ...).
     */
    public $event = '';

    /**
     * @var string Уровень из лога (info, error, warn). У nginx всегда ''.
     */
    public $level = '';

    /**
     * @var string Категория из лога (webguard, webguard-nginx). У nginx ''.
     */
    public $category = '';

    /**
     * @var string Текст сообщения.
     */
    public $message = '';

    /**
     * @var string User-Agent. В PHP-логе — второй блок в скобках.
     */
    public $userAgent = '';

    /**
     * @var string Имя бота, если его удалось выделить.
     */
    public $bot = '';

    /**
     * @var string Код страны (geoip) — только nginx и БД.
     */
    public $country = '';

    /**
     * @var string Запрошенный URI — только nginx и БД.
     */
    public $url = '';

    /**
     * @var string Referrer — только nginx и БД.
     */
    public $referrer = '';

    /**
     * @var int HTTP-статус — только nginx и БД.
     */
    public $status = 0;

    /**
     * @var string Реферер из текста сообщения (WHITELIST_REF: ...).
     */
    public $refFromMessage = '';

    /**
     * @var string IP или CIDR из текста сообщения (BOT_RANGE_OK: ...).
     */
    public $rangeFromMessage = '';

    /**
     * @var string Исходная строка целиком.
     */
    public $raw = '';

    /**
     * Вычисляет отпечаток для дедупликации.
     *
     * @return void
     */
    public function seal()
    {
        $this->fingerprint = sha1(implode('|', [
            $this->time !== null ? (string) $this->time : $this->timeRaw,
            $this->ip,
            $this->event,
            $this->userAgent,
        ]));
    }

    /**
     * Время в формате Y-m-d H:i:s либо исходная строка.
     *
     * @return string
     */
    public function timeText()
    {
        if ($this->time === null) {
            return $this->timeRaw;
        }

        return date('Y-m-d H:i:s', $this->time);
    }
}
