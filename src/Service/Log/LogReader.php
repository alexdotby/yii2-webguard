<?php

/**
 * Чтение записей WebGuard из трёх источников: PHP-лог, nginx-лог, БД.
 *
 * Файлы читаются ПОТОКОВО (fgets), а не file(): журналы на проде доходят до
 * сотен мегабайт, и file() на них — гарантированный отказ по памяти.
 *
 * @package alexdotby\webguard\Service\Log
 */

namespace alexdotby\webguard\Service\Log;

use alexdotby\webguard\Model\WebguardLog;

class LogReader
{
    /**
     * @var LogParser
     */
    protected $parser;

    /**
     * Признак «читать только строки WebGuard», а не все подряд.
     *
     * В штатный PHP-лог Yii попадает всё приложение, поэтому по умолчанию
     * посторонние строки отбрасываются.
     *
     * @var bool
     */
    protected $onlyWebguard = true;

    /**
     * @var string[] Диагностика: по каждому файлу сколько строк прочитано.
     */
    protected $stats = [
        'linesRead' => 0,
        'linesMatched' => 0,
        'linesSkipped' => 0,
        'truncated' => false,
    ];

    /**
     * @var int Предохранитель от чтения гигантских файлов целиком.
     */
    protected $maxLines = 2000000;

    public function __construct()
    {
        $this->parser = new LogParser();
    }

    /**
     * @return LogParser
     */
    public function getParser()
    {
        return $this->parser;
    }

    /**
     * @param bool $only
     * @return $this
     */
    public function setOnlyWebguard($only)
    {
        $this->onlyWebguard = (bool) $only;

        return $this;
    }

    /**
     * @param int $max
     * @return $this
     */
    public function setMaxLines($max)
    {
        $max = (int) $max;

        if ($max > 0) {
            $this->maxLines = $max;
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getStats()
    {
        return $this->stats;
    }

    /**
     * @return void
     */
    public function resetStats()
    {
        $this->stats = [
            'linesRead' => 0,
            'linesMatched' => 0,
            'linesSkipped' => 0,
            'truncated' => false,
        ];
    }

    /**
     * Разбирает файл PHP-лога Yii.
     *
     * @param string $file
     * @return LogEntry[]
     */
    public function readPhpFile($file)
    {
        return $this->readFile($file, 'php');
    }

    /**
     * Разбирает файл access-лога nginx.
     *
     * @param string $file
     * @return LogEntry[]
     */
    public function readNginxFile($file)
    {
        return $this->readFile($file, 'nginx');
    }

    /**
     * Разбирает файл как PHP-лог либо nginx-лог в зависимости от формата
     * первой непустой строки.
     *
     * @param string $file
     * @return LogEntry[]
     */
    public function readFileAuto($file)
    {
        return $this->readFile($file, 'auto');
    }

    /**
     * @param string $file
     * @param string $format php|nginx|auto
     * @return LogEntry[]
     */
    /**
     * Разрешает алиасы Yii в пути к файлу.
     *
     * '@runtime/logs/app.log' -> '/path/to/runtime/logs/app.log'.
     * Путь без алиаса возвращается как есть. Если алиас не определён,
     * Yii бросает InvalidArgumentException — перехватываем и возвращаем
     * исходную строку, чтобы сообщение об ошибке показывало то, что ввёл
     * пользователь, а не «неизвестный алиас».
     *
     * @param string $file
     * @return string
     */
    protected static function resolvePath($file)
    {
        $file = (string) $file;

        if ($file === '' || strpos($file, '@') === false) {
            return $file;
        }

        // Yii доступен не всегда (сервис тестируется отдельно от приложения),
        // поэтому проверяем и наличие класса, и то, что алиас существует.
        if (!class_exists('Yii', false)) {
            return $file;
        }

        try {
            return \Yii::getAlias($file);
        } catch (\Exception $e) {
            return $file;
        }
    }

    protected function readFile($file, $format)
    {
        $entries = [];

        // Алиасы Yii (@runtime, @frontend, свои) разрешаем здесь: is_file()
        // работает с сырой строкой, и '@runtime/logs/app.log' для неё не
        // путь, а набор символов. Без этого любая документированная команда
        // вида webguard/log @runtime/logs/app.log падала с «файл недоступен».
        $file = self::resolvePath($file);

        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException('Файл недоступен для чтения: ' . $file);
        }

        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Не удалось открыть файл: ' . $file);
        }

        $lineNo = 0;
        $detected = $format === 'auto' ? null : $format;

        while (($line = fgets($handle)) !== false) {
            $lineNo++;

            if ($lineNo > $this->maxLines) {
                $this->stats['truncated'] = true;
                break;
            }

            $this->stats['linesRead']++;

            $entry = null;

            if ($detected === 'nginx') {
                $entry = $this->parser->parseNginxLine($line, $file, $lineNo);
            } elseif ($detected === 'php') {
                $entry = $this->parsePhpFiltered($line, $file, $lineNo);
            } else {
                // Автоопределение по первой содержательной строке.
                $detected = strpos($line, ' - ') !== false && preg_match('#\[\d{2}/\w{3}/\d{4}:#', $line)
                    ? 'nginx'
                    : 'php';

                $entry = $detected === 'nginx'
                    ? $this->parser->parseNginxLine($line, $file, $lineNo)
                    : $this->parsePhpFiltered($line, $file, $lineNo);
            }

            if ($entry === null) {
                $this->stats['linesSkipped']++;
                continue;
            }

            $this->stats['linesMatched']++;
            $entries[] = $entry;
        }

        fclose($handle);

        return $entries;
    }

    /**
     * Разбирает строку PHP-лога, отбрасывая записи чужих категорий.
     *
     * @param string $line
     * @param string $file
     * @param int    $lineNo
     * @return LogEntry|null
     */
    protected function parsePhpFiltered($line, $file, $lineNo)
    {
        // Быстрый отсев до разбора: подавляющее большинство строк в общем
        // журнале приложения к WebGuard отношения не имеют.
        if ($this->onlyWebguard && stripos($line, 'webguard') === false) {
            return null;
        }

        $entry = $this->parser->parsePhpLine($line, $file, $lineNo);

        if ($entry === null) {
            return null;
        }

        if ($this->onlyWebguard
            && $entry->category !== ''
            && stripos($entry->category, 'webguard') === false) {
            return null;
        }

        return $entry;
    }

    /**
     * Читает записи из таблицы {{%webguard_log}}.
     *
     * @param array<string, mixed> $filter
     * @return LogEntry[]
     */
    public function readDatabase(array $filter = [])
    {
        $query = WebguardLog::find();

        if (!empty($filter['from'])) {
            $query->andWhere(['>=', 'created_at', $filter['from']]);
        }

        if (!empty($filter['to'])) {
            $query->andWhere(['<=', 'created_at', $filter['to']]);
        }

        if (!empty($filter['ip'])) {
            $query->andWhere(['ip' => $filter['ip']]);
        }

        if (!empty($filter['event'])) {
            $query->andWhere(['like', 'event', $filter['event']]);
        }

        $limit = isset($filter['limit']) ? (int) $filter['limit'] : 50000;
        if ($limit <= 0) {
            $limit = 50000;
        }

        $query->orderBy(['id' => SORT_ASC])->limit($limit);

        $entries = [];

        foreach ($query->all() as $row) {
            $entries[] = $this->fromRow($row);
        }

        return $entries;
    }

    /**
     * @param WebguardLog $row
     * @return LogEntry
     */
    protected function fromRow($row)
    {
        $entry = new LogEntry();
        $entry->source = LogEntry::SOURCE_DB;
        $entry->file = 'db';
        $entry->ip = (string) $row->ip;
        $entry->event = (string) $row->event;
        $entry->message = (string) $row->message;
        $entry->userAgent = (string) $row->user_agent;
        $entry->country = (string) $row->country;
        $entry->url = (string) $row->url;
        $entry->referrer = (string) $row->referrer;
        $entry->level = 'info';
        $entry->timeRaw = (string) $row->created_at;
        $entry->raw = $entry->timeRaw . ' [' . $entry->ip . '] [' . $entry->event . '] ' . $entry->message;

        $parsed = strtotime($entry->timeRaw);
        $entry->time = $parsed !== false ? $parsed : null;

        // Имя бота: у записей БД UA обрезан до 255 символов, но шаблона
        // хватает. Используем тот же разбор, что и для файлов.
        if ($entry->userAgent !== '') {
            $probe = $this->parser->parsePhpLine(
                '2000-01-01 00:00:00 [' . $entry->ip . '][' . $entry->userAgent . '] [info][webguard] PROBE: x'
            );

            if ($probe !== null) {
                $entry->bot = $probe->bot;
            }
        }

        if (preg_match('#https?://\S+#', $entry->message, $u)) {
            $entry->refFromMessage = rtrim($u[0], '.,;)');
        }

        $entry->seal();

        return $entry;
    }
}
