<?php

declare(strict_types=1);

namespace acme\webguard\Service;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Model\WebguardLog;
use acme\webguard\Support\Csv;
use Yii;
use yii\base\Component;
use yii\helpers\Json;

/**
 * Журнал событий безопасности.
 *
 * Заменяет AdvancedWebGuardLogger: вместо прямого insertObject() — ActiveRecord,
 * плюс дублирование события в штатный лог Yii (канал 'webguard') для тех, кто
 * собирает логи FileTarget'ом.
 *
 * Карта флагов по префиксу события перенесена 1:1: GEO/FAK/BOT/WHI/BLA —
 * настраиваемые, CAP/SYN — всегда, INF — по флагу, всё прочее (ERROR) — всегда.
 *
 * @package acme\webguard\Service
 */
class Logger extends Component
{
    /** @var string Канал штатного лога Yii */
    public const LOG_CATEGORY = 'webguard';

    /** @var RequestContext|null Контекст текущего запроса */
    public ?RequestContext $context = null;

    /** @var bool Включено ли логирование в БД */
    public bool $enabled = true;

    /** @var int Срок хранения записей в днях (0 — не удалять) */
    public int $dbTtl = 30;

    /** @var bool Пропускать запросы к статическим файлам */
    public bool $skipStatic = true;

    /** @var string[] Расширения, считающиеся статикой */
    public array $staticExtensions = [
        'css', 'js', 'map', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico',
        'woff', 'woff2', 'ttf', 'eot', 'mp4', 'webm', 'avi', 'mov', 'mp3', 'wav',
        'pdf', 'txt', 'xml', 'zip', 'rar', '7z',
    ];

    /** @var array<string, bool> Префикс события => логировать ли */
    public array $categoryFlags = [
        'GEO' => true,
        'FAK' => true,
        'BOT' => true,
        'WHI' => true,
        'BLA' => true,
        'CAP' => true,
        'SYN' => true,
        'INF' => false,
    ];

    /**
     * Настраивает логгер из Settings и привязывает контекст запроса.
     *
     * @param RequestContext|null $ctx Контекст текущего запроса. null — логгер
     *                                 используется вне запроса (консоль):
     *                                 события пишутся без IP/URL.
     */
    public function configureFrom(Settings $settings, ?RequestContext $ctx = null): void
    {
        $this->context        = $ctx;
        $this->enabled        = $settings->bool('logger_enabled', true);
        $this->dbTtl          = $settings->int('logger_db_ttl', 30);
        $this->skipStatic     = $settings->bool('logger_skip_static', true);
        $this->staticExtensions = Csv::staticExtensions($settings->string('logger_static_ext', ''));

        $this->categoryFlags = [
            'GEO' => $settings->bool('logger_log_geoblock', true),
            'FAK' => $settings->bool('logger_log_fakebot', true),
            'BOT' => $settings->bool('logger_log_fakebot', true),
            'WHI' => $settings->bool('logger_log_whitelist', true),
            'BLA' => $settings->bool('logger_log_blacklist', true),
            'CAP' => true,
            'SYN' => true,
            'INF' => $settings->bool('logger_log_info', false),
        ];
    }

    /**
     * Записывает событие в журнал.
     *
     * @param array<string, mixed> $data Дополнительные данные (уйдут в JSON)
     * @param bool                 $force Записать даже при фильтре статики
     */
    public function event(string $event, string $message, array $data = [], bool $force = false): void
    {
        // Информационные события не пишутся в БД (в Joomla-версии так же) —
        // но всегда попадают в штатный лог Yii.
        Yii::info($event . ': ' . $message, self::LOG_CATEGORY);

        if (!$this->enabled || !$this->isLoggable($event)) {
            return;
        }

        if (!$force && $this->isStaticRequest()) {
            return;
        }

        $ctx = $this->context;

        $log = new WebguardLog();
        $log->setAttributes([
            'event' => mb_strtoupper(mb_substr($event, 0, 30)),
            'message' => mb_substr($message, 0, 255),
            'ip' => $ctx?->ip ?? '',
            'country' => $ctx?->countryCode() ?? '--',
            'user_agent' => mb_substr($ctx?->userAgent ?? '', 0, 255),
            'url' => mb_substr($ctx?->requestUri ?? '', 0, 1024),
            'referrer' => mb_substr($ctx?->referrer ?? '', 0, 1024),
            'data' => $data !== [] ? Json::encode($data) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ], false);

        // save(false) — журнал не должен блокировать запрос из-за валидации,
        // но ошибка записи не должна валить сайт.
        try {
            $log->save(false);
        } catch (\Throwable $e) {
            Yii::error('WebGuard: не удалось записать событие в журнал: ' . $e->getMessage(), self::LOG_CATEGORY);
        }
    }

    /**
     * Нужно ли логировать событие с таким кодом.
     */
    public function isLoggable(string $event): bool
    {
        $prefix = strtoupper(substr($event, 0, 3));

        return $this->categoryFlags[$prefix] ?? true; // ERROR и прочее — всегда
    }

    /**
     * Удаляет записи старше $dbTtl дней.
     *
     * @return int Число удалённых записей
     */
    public function purge(): int
    {
        if ($this->dbTtl <= 0) {
            return 0;
        }

        $cutoff = date('Y-m-d H:i:s', strtotime('-' . $this->dbTtl . ' days'));

        return (int) WebguardLog::deleteAll(['<', 'created_at', $cutoff]);
    }

    /**
     * Является ли запрос запросом к статическому файлу.
     */
    public function isStaticRequest(): bool
    {
        if (!$this->skipStatic || $this->staticExtensions === []) {
            return false;
        }

        $ext = $this->context?->extension() ?? '';

        return $ext !== '' && in_array($ext, $this->staticExtensions, true);
    }
}
