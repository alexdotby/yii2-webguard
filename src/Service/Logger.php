<?php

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
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Model\WebguardLog;
use alexdotby\webguard\Support\Csv;
use Yii;
use yii\base\Component;
use yii\helpers\Json;

class Logger extends Component
{
    /** @var string Канал штатного лога Yii */
    const LOG_CATEGORY = 'webguard';

    /** @var RequestContext|null Контекст текущего запроса */
    public $context;

    /** @var bool Включено ли логирование в БД */
    public $enabled = true;

    /** @var int Срок хранения записей в днях (0 — не удалять) */
    public $dbTtl = 30;

    /** @var bool Пропускать запросы к статическим файлам */
    public $skipStatic = true;

    /** @var string[] Расширения, считающиеся статикой */
    public $staticExtensions = [
        'css', 'js', 'map', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico',
        'woff', 'woff2', 'ttf', 'eot', 'mp4', 'webm', 'avi', 'mov', 'mp3', 'wav',
        'pdf', 'txt', 'xml', 'zip', 'rar', '7z',
    ];

    /** @var array<string, bool> Префикс события => логировать ли */
    public $categoryFlags = [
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
     * @param Settings            $settings
     * @param RequestContext|null $ctx Контекст текущего запроса. null — логгер
     *                                 используется вне запроса (консоль):
     *                                 события пишутся без IP/URL.
     * @return void
     */
    public function configureFrom(Settings $settings, RequestContext $ctx = null)
    {
        $this->context          = $ctx;
        $this->enabled          = $settings->bool('logger_enabled', true);
        $this->dbTtl            = $settings->int('logger_db_ttl', 30);
        $this->skipStatic       = $settings->bool('logger_skip_static', true);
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
     * @param string               $event
     * @param string               $message
     * @param array<string, mixed> $data  Дополнительные данные (уйдут в JSON)
     * @param bool                 $force Записать даже при фильтре статики
     * @return void
     */
    public function event($event, $message, array $data = [], $force = false)
    {
        // Информационные события не пишутся в БД (в Joomla-версии так же) —
        // но всегда попадают в штатный лог Yii.
        //
        // Страна идёт отдельным блоком перед событием: в access-логе nginx
        // она есть всегда, а в PHP-строке её не было вовсе, и сопоставить
        // одну и ту же блокировку в двух журналах было нечем. Формат блока
        // читает LogParser::parsePhpLine().
        Yii::info($this->prefixCountry() . $event . ': ' . $message, self::LOG_CATEGORY);

        if (!$this->enabled || !$this->isLoggable($event)) {
            return;
        }

        if (!$force && $this->isStaticRequest()) {
            return;
        }

        $ctx = $this->context;

        // ВАЖНО: и заполнение атрибутов, и сохранение обёрнуты в try/catch.
        // setAttributes() обращается к схеме таблицы (ActiveRecord::attributes()
        // -> getTableSchema()), поэтому при невыполненной миграции он бросает
        // InvalidConfigException «The table does not exist: {{%webguard_log}}».
        // Раньше это стояло ВНЕ try/catch — и первое же событие (например,
        // блокировка по чёрному списку) отдавало посетителю 500 вместо
        // страницы блокировки.
        try {
            $log = new WebguardLog();
            $log->setAttributes([
                'event' => mb_strtoupper(mb_substr($event, 0, 30)),
                'message' => mb_substr($message, 0, 255),
                'ip' => $ctx !== null ? $ctx->getIp() : '',
                'country' => $ctx !== null ? $ctx->countryCode() : '--',
                'user_agent' => mb_substr($ctx !== null ? $ctx->getUserAgent() : '', 0, 255),
                'url' => mb_substr($ctx !== null ? $ctx->getRequestUri() : '', 0, 1024),
                'referrer' => mb_substr($ctx !== null ? $ctx->getReferrer() : '', 0, 1024),
                'data' => $data !== [] ? Json::encode($data) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ], false);

            // save(false) — журнал не должен блокировать запрос из-за валидации,
            // но ошибка записи не должна валить сайт.
            $log->save(false);
        } catch (\Exception $e) {
            Yii::error('WebGuard: не удалось записать событие в журнал: ' . $e->getMessage(), self::LOG_CATEGORY);
        }
    }

    /**
     * Готовит блок страны для PHP-строки журнала.
     *
     * Формат: 'country=RU ' либо пустая строка, если страна неизвестна.
     *
     * Приставка 'country=' нужна, чтобы блок нельзя было спутать с
     * сообщением: двух букв в квадратных скобках недостаточно, так как
     * '[NO] …', '[IN] …', '[IT] …' одновременно и коды стран, и обычные
     * слова. С префиксом формат самоопознаваем и не зависит от контекста.
     *
     * Заглушку для неизвестной страны не пишем: парсер и так вернёт
     * пустое значение, а лишний текст засорял бы каждую строку.
     *
     * @return string
     */
    protected function prefixCountry()
    {
        if ($this->context === null) {
            return '';
        }

        $country = strtoupper($this->context->countryCode());

        if (strlen($country) !== 2 || !ctype_alpha($country)) {
            return '';
        }

        return 'country=' . $country . ' ';
    }

    /**
     * Нужно ли логировать событие с таким кодом.
     *
     * @param string $event
     * @return bool
     */
    public function isLoggable($event)
    {
        $prefix = strtoupper(substr($event, 0, 3));

        return isset($this->categoryFlags[$prefix]) ? $this->categoryFlags[$prefix] : true;
    }

    /**
     * Удаляет записи старше $dbTtl дней.
     *
     * @return int Число удалённых записей
     */
    public function purge()
    {
        if ($this->dbTtl <= 0) {
            return 0;
        }

        $cutoff = date('Y-m-d H:i:s', strtotime('-' . $this->dbTtl . ' days'));

        return (int) WebguardLog::deleteAll(['<', 'created_at', $cutoff]);
    }

    /**
     * Очищает содержимое файлов журналов.
     *
     * Файл НЕ удаляется: nginx и Yii держат его открытым, а после удаления
     * запись продолжилась бы в новый inode — старый остался бы висеть
     * занятым до перезапуска процессов. Поэтому содержимое обнуляется
     * (ftruncate), а сам файл остаётся на месте.
     *
     * Несуществующие и недоступные для записи пути пропускаются: команда
     * обслуживания не должна падать из-за одного лишнего пути в конфиге.
     *
     * @param string[] $files Пути (алиасы Yii разрешаются в контроллере)
     * @return array<int, array<string, mixed>> Отчёт по каждому пути
     */
    public function purgeFiles(array $files)
    {
        $result = [];

        foreach ($files as $file) {
            $file = (string) $file;

            if ($file === '') {
                continue;
            }

            // Алиасы разрешаем здесь же: список приходит из конфига, где
            // удобнее писать '@frontend/runtime/logs/...'.
            if (strpos($file, '@') === 0 && class_exists('Yii', false)) {
                try {
                    $file = \Yii::getAlias($file);
                } catch (\Exception $e) {
                    // Неизвестный алиас — оставляем строку как есть,
                    // ниже она попадёт в отчёт как ненайденная.
                }
            }

            if (!is_file($file)) {
                $result[] = ['path' => $file, 'before' => 0, 'after' => 0, 'status' => 'нет файла'];

                continue;
            }

            if (!is_writable($file)) {
                $result[] = ['path' => $file, 'before' => (int) filesize($file), 'after' => 0, 'status' => 'нет прав на запись'];

                continue;
            }

            $before = (int) filesize($file);

            $handle = @fopen($file, 'r+');

            if ($handle === false) {
                $result[] = ['path' => $file, 'before' => $before, 'after' => 0, 'status' => 'не удалось открыть'];

                continue;
            }

            $ok = ftruncate($handle, 0);

            if ($ok) {
                // Сбрасываем буферы, иначе размер на диске обновится позже.
                fflush($handle);
            }

            fclose($handle);

            $result[] = [
                'path' => $file,
                'before' => $before,
                'after' => (int) filesize($file),
                'status' => $ok ? 'очищен' : 'ошибка очистки',
            ];
        }

        return $result;
    }

    /**
     * Является ли запрос запросом к статическому файлу.
     *
     * @return bool
     */
    public function isStaticRequest()
    {
        if (!$this->skipStatic || $this->staticExtensions === []) {
            return false;
        }

        $ext = $this->context !== null ? $this->context->extension() : '';

        return $ext !== '' && in_array($ext, $this->staticExtensions, true);
    }
}
