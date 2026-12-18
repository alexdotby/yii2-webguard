<?php

/**
 * Разбор и анализ журналов WebGuard.
 *
 * Примеры:
 *
 *   yii webguard/log --from-config              # файлы из logger_files
 *   yii webguard/log @runtime/logs/app.log
 *   yii webguard/log @runtime/logs/app.log --nginx=/var/log/nginx/webguard.log
 *   yii webguard/log --db --from="2026-12-15 00:00:00" --top=10
 *   yii webguard/log @runtime/logs/app.log --event=BOT_ --ip=57.141.6.36 --show
 *   yii webguard/log @runtime/logs/app.log --suggest
 *
 * Источники (можно указывать несколько одновременно — записи объединяются):
 *   <file>        файл PHP-лога Yii (позиционный аргумент);
 *   --nginx=PATH  access-лог nginx формата webguard_block;
 *   --db          таблица {{%webguard_log}};
 *   logger_files  настройка в params['webguard'] — подставляется сама,
 *                 когда пути не заданы, либо явно по --from-config.
 *
 * Формат файлов из logger_files определяется автоматически: PHP-лог и
 * access-лог nginx различаются по первой содержательной строке, поэтому
 * указывать тип в настройке не нужно.
 *
 * @package alexdotby\webguard\Console
 */

namespace alexdotby\webguard\Console;

use alexdotby\webguard\Service\Log\LogAnalyzer;
use alexdotby\webguard\Service\Log\LogEntry;
use alexdotby\webguard\Service\Log\LogReader;
use alexdotby\webguard\Service\Settings;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

class LogController extends Controller
{
    /**
     * @var string Путь к файлу PHP-лога (позиционный аргумент).
     */
    public $file = '';

    /**
     * @var string Путь к access-логу nginx.
     */
    public $nginx = '';

    /**
     * @var bool Использовать таблицу {{%webguard_log}} как источник.
     */
    public $db = false;

    /**
     * @var bool Читать файлы из настройки logger_files.
     *
     * Подставляется автоматически, если не заданы ни файл, ни --nginx:
     * пути к журналам уже перечислены в params['webguard'], и повторять
     * их в командной строке не нужно.
     *
     * Явный флаг позволяет запросить «только конфиг» при заданном
     * аргументе либо добавить переданные файлы к конфигу.
     */
    public $fromConfig = false;

    /**
     * @var string Фильтр по коду события (подстрока, без учёта регистра).
     */
    public $event = '';

    /**
     * @var string Фильтр по IP (точное совпадение или CIDR).
     */
    public $ip = '';

    /**
     * @var string Фильтр по User-Agent (подстрока, без учёта регистра).
     */
    public $ua = '';

    /**
     * @var string Начало периода (любой формат strtotime).
     */
    public $from = '';

    /**
     * @var string Конец периода (любой формат strtotime).
     */
    public $to = '';

    /**
     * @var int Сколько строк показывать в топах.
     */
    public $top = 15;

    /**
     * @var bool Показать отфильтрованные записи как есть.
     */
    public $show = false;

    /**
     * @var int Сколько записей печатать в режиме --show.
     */
    public $limit = 200;

    /**
     * @var bool Напечатать готовые строки для knownBots (range= по подсетям).
     */
    public $suggest = false;

    /**
     * @var bool Подробный вывод: почасовой разрез, аномалии, сверка TZ.
     */
    public $verbose = false;

    /**
     * @var bool Игнорировать записи, не относящиеся к WebGuard (в PHP-логе).
     */
    public $strict = true;

    /**
     * @var int Размер маски при подборе подсетей для range=.
     */
    public $mask = 24;

    /**
     * @var int Предохранитель на число строк в файле.
     */
    public $maxLines = 2000000;

    /**
     * @var int Сколько записей максимум вычитать из БД.
     */
    public $dbLimit = 50000;

    /**
     * {@inheritdoc}
     */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), [
            'nginx', 'db', 'fromConfig', 'event', 'ip', 'ua', 'from', 'to', 'top',
            'show', 'limit', 'suggest', 'verbose', 'strict', 'mask',
            'maxLines', 'dbLimit',
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function optionAliases()
    {
        return array_merge(parent::optionAliases(), [
            'n' => 'nginx',
            'e' => 'event',
            't' => 'top',
        ]);
    }

    /**
     * Разбирает журнал и печатает отчёт.
     *
     * @param string $file Путь к файлу PHP-лога (необязателен, если задан --db).
     * @return int
     */
    public function actionIndex($file = '')
    {
        if ($file !== '') {
            $this->file = $file;
        }

        try {
            $entries = $this->collect();
        } catch (\RuntimeException $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($entries === []) {
            $this->stdout("Записи не найдены.\n", Console::FG_YELLOW);
            $this->hintAboutSources();
            return ExitCode::OK;
        }

        $entries = $this->applyFilters($entries);

        if ($entries === []) {
            $this->stdout("Все записи отфильтрованы.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        $analyzer = new LogAnalyzer();
        $analyzer->setSuggestMask($this->mask);

        $report = $analyzer->analyze($entries, [
            'topIpLimit' => $this->top,
            'topLimit' => $this->top,
        ]);

        $this->printHeader(count($entries));
        $this->printSummary($report);
        $this->printEvents($report);
        $this->printBots($report);
        $this->printIps($report);
        $this->printBlocked($report);
        $this->printSubnets($report);

        if ($this->verbose) {
            $this->printHours($report);
            $this->printCountries($report);
            $this->printAnomalies($report);
        }

        if ($this->show) {
            $this->printEntries($entries);
        }

        if ($this->suggest) {
            $this->printSuggest($analyzer, $report);
        }

        return ExitCode::OK;
    }

    /**
     * Собирает записи из всех указанных источников.
     *
     * @return LogEntry[]
     */
    protected function collect()
    {
        $reader = new LogReader();
        $reader->setOnlyWebguard($this->strict)->setMaxLines($this->maxLines);

        $entries = [];
        $sources = 0;

        if ($this->file !== '') {
            $entries = array_merge($entries, $reader->readFileAuto($this->file));
            $sources++;
        }

        if ($this->nginx !== '') {
            $entries = array_merge($entries, $reader->readNginxFile($this->nginx));
            $sources++;
        }

        // Файлы из logger_files. Подставляются, когда пути не заданы вовсе
        // (иначе команда без аргументов падала бы с «не указан источник»),
        // либо по явному --from-config — тогда конфиг читается всегда.
        if ($this->fromConfig || ($this->file === '' && $this->nginx === '')) {
            $sources += $this->collectConfiguredFiles($reader, $entries);
        }

        if ($this->db) {
            $entries = array_merge($entries, $reader->readDatabase([
                'from' => $this->from,
                'to' => $this->to,
                'ip' => $this->ip,
                'event' => $this->event,
                'limit' => $this->dbLimit,
            ]));
            $sources++;
        }

        if ($sources === 0) {
            $this->stdout(
                "Не указан ни один источник данных.\n",
                Console::FG_YELLOW
            );
            $this->hintAboutSources();
            return [];
        }

        $this->readerStats = $reader->getStats();

        return $entries;
    }

    /**
     * Читает файлы, перечисленные в настройке logger_files.
     *
     * Формат каждого файла определяется автоматически (readFileAuto):
     * PHP-лог Yii и access-лог nginx различаются по первой содержательной
     * строке, поэтому указывать тип в настройке не нужно.
     *
     * Несуществующие файлы не считаются ошибкой: команда разбора журналов
     * должна работать и когда один из журналов ещё не создан.
     *
     * @param LogReader    $reader
     * @param LogEntry[]   $entries Пополняется найденными записями
     * @return int Число ФАКТИЧЕСКИ прочитанных файлов
     */
    protected function collectConfiguredFiles(LogReader $reader, array &$entries)
    {
        $files = $this->configuredFiles();

        if ($files === []) {
            // Конфиг пуст, а других источников нет — подскажем, что делать.
            if (!$this->fromConfig && $this->file === '' && $this->nginx === '') {
                $this->stdout(
                    "В настройке logger_files нет файлов, а других источников не задано.\n"
                    . "Перечислите пути в params['webguard'] → logger_files либо укажите файл.\n",
                    Console::FG_YELLOW
                );
            }

            return 0;
        }

        $read = 0;

        foreach ($files as $file) {
            // Алиасы Yii разрешает LogReader; здесь проверяем только
            // существование, чтобы не считать отсутствующий файл источником.
            $path = LogReader::resolvePath($file);

            if (!is_file($path)) {
                $this->stdout(
                    'Пропущен файл из logger_files (не найден): ' . $file . "\n",
                    Console::FG_GREY
                );

                continue;
            }

            $entries = array_merge($entries, $reader->readFileAuto($file));
            $read++;
        }

        return $read;
    }

    /**
     * Файлы из настройки logger_files.
     *
     * Значение может быть массивом или строкой с переводами строк —
     * в конфиге удобно и так, и так.
     *
     * @return string[]
     */
    protected function configuredFiles()
    {
        $settings = Yii::$container->get(Settings::class);
        $value = $settings->get('logger_files', []);

        if (is_string($value)) {
            $value = preg_split('/\r\n|\r|\n/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }

        if (!is_array($value)) {
            return [];
        }

        $files = [];

        foreach ($value as $file) {
            $file = trim((string) $file);

            if ($file !== '') {
                $files[] = $file;
            }
        }

        return $files;
    }


    /**
     * @var array<string, mixed>
     */
    protected $readerStats = [];

    /**
     * Применяет фильтры командной строки.
     *
     * @param LogEntry[] $entries
     * @return LogEntry[]
     */
    protected function applyFilters(array $entries)
    {
        $from = $this->from !== '' ? strtotime($this->from) : null;
        $to = $this->to !== '' ? strtotime($this->to) : null;
        $event = $this->event !== '' ? strtoupper($this->event) : '';
        $ua = $this->ua !== '' ? strtolower($this->ua) : '';
        $ipFilter = $this->ip;

        $result = [];

        foreach ($entries as $entry) {
            if (!$entry instanceof LogEntry) {
                continue;
            }

            if ($from !== false && $from !== null && $entry->time !== null && $entry->time < $from) {
                continue;
            }

            if ($to !== false && $to !== null && $entry->time !== null && $entry->time > $to) {
                continue;
            }

            if ($event !== '' && strpos(strtoupper($entry->event), $event) === false) {
                continue;
            }

            if ($ua !== '' && strpos(strtolower($entry->userAgent), $ua) === false) {
                continue;
            }

            if ($ipFilter !== '' && !$this->ipMatches($entry->ip, $ipFilter)) {
                continue;
            }

            $result[] = $entry;
        }

        return $result;
    }

    /**
     * Совпадение IP с фильтром: точный адрес или CIDR.
     *
     * @param string $ip
     * @param string $filter
     * @return bool
     */
    protected function ipMatches($ip, $filter)
    {
        if ($ip === $filter) {
            return true;
        }

        if (strpos($filter, '/') === false) {
            return false;
        }

        list($subnet, $bits) = explode('/', $filter, 2);

        if (!ctype_digit($bits)) {
            return false;
        }

        $ipLong = ip2long($ip);
        $netLong = ip2long($subnet);

        if ($ipLong === false || $netLong === false) {
            return false;
        }

        $bits = (int) $bits;

        if ($bits < 0 || $bits > 32) {
            return false;
        }

        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));

        return ($ipLong & $mask) === ($netLong & $mask);
    }

    /**
     * Подсказка о доступных источниках.
     *
     * @return void
     */
    protected function hintAboutSources()
    {
        $this->stdout("\nУкажите источник данных:\n", Console::FG_YELLOW);
        $this->stdout("  yii webguard/log @runtime/logs/app.log\n");
        $this->stdout("  yii webguard/log @runtime/logs/app.log --nginx=/var/log/nginx/webguard.log\n");
        $this->stdout("  yii webguard/log --db --from=\"-1 day\"\n");
        $this->stdout("  yii webguard/log --from-config          # файлы из logger_files\n\n");
    }

    // -----------------------------------------------------------------
    //  Печать отчёта
    // -----------------------------------------------------------------

    /**
     * @param int $count
     * @return void
     */
    protected function printHeader($count)
    {
        $this->stdout("\nWebGuard: анализ журнала\n", Console::FG_YELLOW);

        if (isset($this->readerStats['linesRead'])) {
            $this->stdout(sprintf(
                "  прочитано строк: %d, распознано записей WebGuard: %d, пропущено: %d\n",
                $this->readerStats['linesRead'],
                $this->readerStats['linesMatched'],
                $this->readerStats['linesSkipped']
            ), Console::FG_GREY);

            if (!empty($this->readerStats['truncated'])) {
                $this->stdout(
                    "  достигнут предел --max-lines, прочитана только часть файла\n",
                    Console::FG_YELLOW
                );
            }
        }

        $this->stdout(sprintf("  записей после фильтров: %d\n", $count), Console::FG_GREY);
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printSummary(array $report)
    {
        $this->section('1. Сводка');

        $from = $report['timeRange']['from'];
        $to = $report['timeRange']['to'];

        if ($from !== null && $to !== null) {
            $this->kv('Период', date('Y-m-d H:i:s', $from) . ' … ' . date('Y-m-d H:i:s', $to));
            $this->kv('Длительность', $this->humanDuration($to - $from));
        }

        $this->kv('Уникальных IP', (string) $report['countUniqueIp']);
        $this->kv('Уникальных ботов', (string) $report['countUniqueBot']);
        $this->kv('Уникальных User-Agent', (string) $report['countUniqueUa']);

        $v = $report['verdicts'];
        $this->kv('Вердикты', sprintf(
            'успешных проверок: %d, провалов: %d, нейтральных: %d, блокировок: %d',
            $v['ok'],
            $v['fail'],
            $v['neutral'],
            $v['blocked']
        ));

        if ($report['errors'] > 0) {
            $this->stdout(
                sprintf("  записей уровня error: %d\n", $report['errors']),
                Console::FG_RED
            );
        }

        $this->kv('Источники', $this->formatCounts($report['bySource']));
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printEvents(array $report)
    {
        $this->section('2. События');

        $rows = [];

        foreach ($report['byEvent'] as $event => $count) {
            $rows[] = [$event, (string) $count, $this->percent($count, $report['total'])];
        }

        $this->table(['Событие', 'Кол-во', 'Доля'], $rows);

        if ($report['unknownEvents'] !== []) {
            $this->stdout("\n  Неизвестные коды событий (нет в известных префиксах):\n", Console::FG_YELLOW);

            foreach ($report['unknownEvents'] as $event => $count) {
                $this->stdout(sprintf("    %s — %d\n", $event, $count));
            }
        }
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printBots(array $report)
    {
        $this->section('3. Клиенты из User-Agent');

        if ($report['byBot'] === []) {
            $this->stdout("  клиенты в журнале не опознаны\n", Console::FG_GREY);
            return;
        }

        // Колонка называется «Клиент», а не «Бот», потому что значение — это
        // первый нешумовой токен вида Имя/версия из User-Agent. Для настоящих
        // поисковиков он совпадает с именем бота, но так же выглядит и обычный
        // инструмент (curl/8.4.0, python-requests/2.31, wget/1.21): парсер не
        // может отличить их по строке UA. Поэтому «curl» ниже — не бот, а
        // признак скриптового клиента, который стоит проверить глазами.
        $this->stdout(
            "  имя = первый значимый токен Имя/версия из User-Agent,\n"
            . "  а не обязательно поисковый бот (curl, python-requests, wget и т.п.)\n",
            Console::FG_GREY
        );

        $rows = [];

        foreach ($report['byBot'] as $bot => $count) {
            $uaCount = isset($report['uaByBot'][$bot]) ? count($report['uaByBot'][$bot]) : 0;
            $ipCount = isset($report['ipByBot'][$bot]) ? count($report['ipByBot'][$bot]) : 0;
            $rows[] = [$bot, (string) $count, (string) $ipCount, (string) $uaCount];
        }

        $this->table(['Клиент (UA)', 'Записей', 'IP', 'UA'], $rows);

        // Провалы проверок — главный практический результат: они показывают,
        // каких ботов надо донастроить (owner= или range= в knownBots).
        $withFailures = [];

        foreach ($report['botFailures'] as $bot => $events) {
            $withFailures[$bot] = $events;
        }

        if ($withFailures !== []) {
            $this->stdout(
                "\n  Проверки ботов, требующие внимания эксперта:\n",
                Console::FG_YELLOW
            );

            foreach ($withFailures as $bot => $events) {
                $parts = [];

                foreach ($events as $event => $count) {
                    $parts[] = $event . '×' . $count;
                }

                $this->stdout(sprintf("    %-24s %s\n", $bot, implode(', ', $parts)));
            }

            // BOT_DNS_FAIL и BOT_WHOIS_EMPTY называют ПРИЧИНУ, но не являются
            // приговором: запись DNS_FAIL идёт всегда перед WHOIS, а EMPTY
            // завершает проверку пропуском. Блокирует только FOREIGN.
            $this->stdout(
                "\n  Это причины, а не приговоры. Блокирует только\n"
                . "  BOT_WHOIS_FOREIGN (владелец сети — другой оператор).\n"
                . "\n"
                . "  BOT_DNS_FAIL   — PTR не подтвердил имя бота. Пишется\n"
                . "                   ВСЕГДА перед WHOIS и сам по себе ничего\n"
                . "                   не решает: у него есть продолжение.\n"
                . "  BOT_WHOIS_EMPTY — WHOIS не дал данных: «решить нельзя»,\n"
                . "                   запрос ПРОПУЩЕН (в сообщении allowed).\n"
                . "\n"
                . "  Пара BOT_DNS_FAIL -> BOT_WHOIS_EMPTY — это одна проверка\n"
                . "  (PTR не сошёлся, WHOIS промолчал), а не две блокировки.\n"
                . "  Обратный порядок невозможен: после EMPTY проверка выходит.\n",
                Console::FG_GREY
            );
        }
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printIps(array $report)
    {
        $this->section('4. Топ IP по числу записей');

        if ($report['byIp'] === []) {
            $this->stdout("  нет данных\n", Console::FG_GREY);
            return;
        }

        $rows = [];

        foreach ($report['byIp'] as $ip => $count) {
            $bot = '';

            foreach ($report['ipByBot'] as $botName => $ips) {
                if (isset($ips[$ip])) {
                    $bot = $botName;
                    break;
                }
            }

            $blocked = isset($report['repeatedBlocks'][$ip]) ? (string) $report['repeatedBlocks'][$ip] : '';

            $rows[] = [$ip, (string) $count, $bot !== '' ? $bot : '—', $blocked !== '' ? $blocked : '—'];
        }

        $this->table(['IP', 'Записей', 'Бот', 'Блокировок'], $rows);
    }

    /**
     * Печатает сводную таблицу блокировок: IP, клиент, причина.
     *
     * Строка на IP, а не на событие: один клиент может быть заблокирован
     * несколько раз и по разным причинам — так виднее, кого блокируем чаще.
     *
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printBlocked(array $report)
    {
        $this->section('5. Заблокированные клиенты');

        $rows = $report['blockedClients'];

        if ($rows === []) {
            $this->stdout("  блокировок нет\n", Console::FG_GREY);

            return;
        }

        $table = [];
        $shown = 0;

        foreach ($rows as $row) {
            if ($shown >= $this->top) {
                break;
            }

            $reasons = [];

            foreach ($row['reasons'] as $reason => $count) {
                $reasons[] = $count > 1 ? $reason . ' ×' . $count : $reason;
            }

            $table[] = [
                $row['ip'],
                $row['bot'] !== '' ? $row['bot'] : '—',
                $row['country'] !== '' ? $row['country'] : '—',
                (string) $row['count'],
                implode('; ', $reasons),
            ];

            $shown++;
        }

        $this->table(['IP', 'Клиент (UA)', 'Страна', 'Блокировок', 'Причина'], $table);

        $total = count($rows);

        if ($total > $shown) {
            $this->stdout(sprintf(
                "  … ещё %d IP (показано %d из %d, увеличьте --top)\n",
                $total - $shown,
                $shown,
                $total
            ), Console::FG_GREY);
        }

        $this->stdout(
            "\n  Причина — код события, объяснённый словами. Клиент — имя из\n"
            . "  User-Agent: curl и wget здесь означают скрипт, а не бота.\n",
            Console::FG_GREY
        );
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printSubnets(array $report)
    {
        $this->section('6. Подсети (кандидаты для range=)');

        if ($report['subnets'] === []) {
            $this->stdout("  нет IPv4-адресов\n", Console::FG_GREY);
            return;
        }

        $rows = [];

        foreach ($report['subnets'] as $subnet => $count) {
            $rows[] = [$subnet, (string) $count];
        }

        $this->table(['Подсеть', 'Записей'], $rows);
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printHours(array $report)
    {
        $this->section('7. Распределение по часам');

        if ($report['byHour'] === []) {
            $this->stdout("  нет данных о времени\n", Console::FG_GREY);
            return;
        }

        $hours = $report['byHour'];
        ksort($hours);
        $max = max($hours);

        foreach ($hours as $hour => $count) {
            $bar = str_repeat('#', $max > 0 ? (int) round($count / $max * 40) : 0);
            $this->stdout(sprintf("  %s  %6d  %s\n", $hour, $count, $bar));
        }
    }

    /**
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printCountries(array $report)
    {
        if ($report['byCountry'] === []) {
            return;
        }

        $this->section('8. Страны (geoip, только nginx/БД)');

        $rows = [];

        foreach ($report['byCountry'] as $country => $count) {
            $rows[] = [$country, (string) $count];
        }

        $this->table(['Страна', 'Записей'], $rows);
    }

    /**
     * @param array<string, mixed> $report
     * @param LogAnalyzer          $analyzer
     * @param LogEntry[]           $entries
     * @return void
     */
    protected function printAnomalies(array $report)
    {
        $this->section('9. Аномалии');

        $found = false;

        // 1. IP в сообщении BOT_RANGE_OK не совпал с адресом клиента.
        if ($report['rangeMismatch'] !== []) {
            $found = true;
            $this->stdout(
                "  !! Диапазон в сообщении не совпадает с IP клиента:\n",
                Console::FG_RED
            );

            foreach ($report['rangeMismatch'] as $row) {
                $this->stdout(sprintf(
                    "     %s  клиент %s, в сообщении %s (%s)\n",
                    $row['time'],
                    $row['ip'],
                    $row['message'],
                    $row['bot'] !== '' ? $row['bot'] : 'бот не опознан'
                ));
            }

            $this->stdout(
                "     Проверьте range= для этих ботов в knownBots.\n",
                Console::FG_GREY
            );
        }

        // 2. Многократные блокировки одного IP.
        if ($report['repeatedBlocks'] !== []) {
            $found = true;
            $this->stdout("\n  Повторные блокировки одного IP:\n", Console::FG_YELLOW);

            foreach ($report['repeatedBlocks'] as $ip => $count) {
                $this->stdout(sprintf("     %-16s %d раз\n", $ip, $count));
            }
        }

        // 3. Расхождение часовых поясов между PHP и nginx.
        $tz = $report['timezoneSuspects'];

        if ($tz !== []) {
            $found = true;
            $this->stdout(
                "\n  !! Похоже на расхождение часовых поясов PHP-FPM и nginx:\n",
                Console::FG_RED
            );
            $this->stdout(sprintf(
                "     (сравнение шло в поясе %s)\n",
                date_default_timezone_get()
            ), Console::FG_GREY);

            foreach ($tz as $row) {
                $this->stdout(sprintf(
                    "     %-16s сдвиг %s (%d совпадений)\n",
                    $row['ip'],
                    $row['deltaText'],
                    $row['hits']
                ));
            }

            $this->stdout(
                "     Один и тот же запрос попадает в оба журнала с разным временем.\n"
                . "     Приведите date.timezone в php.ini и TZ у nginx к одному поясу.\n",
                Console::FG_GREY
            );
        }

        // 4. WHITELIST_* от IP, не связанных ни с одним известным ботом.
        $this->printWhitelistOutsiders($report);

        if (!$found) {
            $this->stdout("  аномалий не обнаружено\n", Console::FG_GREEN);
        }
    }

    /**
     * Белые списки, выданные клиентам, не похожим на ботов.
     *
     * WHITELIST_REF/UTM/COOKIE/URL/IP выдаётся по признаку запроса, а не по
     * личности клиента. Если такой запрос пришёл с IP, который не относится
     * ни к одному известному боту, — это либо подделка реферера, либо
     * слишком широкое правило. Такие случаи надо видеть.
     *
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printWhitelistOutsiders(array $report)
    {
        if (!isset($report['whitelistOutsiders']) || $report['whitelistOutsiders'] === []) {
            return;
        }

        $this->stdout(
            "\n  !! Белый список выдан клиентам, не похожим ни на одного бота:\n",
            Console::FG_RED
        );

        foreach ($report['whitelistOutsiders'] as $row) {
            $this->stdout(sprintf(
                "     %-16s %-14s %s%s\n",
                $row['ip'],
                $row['event'],
                $row['count'] . ' раз',
                $row['ref'] !== '' ? ', REF: ' . $row['ref'] : ''
            ));
        }

        $this->stdout(
            "     WHITELIST_* выдаётся по признаку запроса (REF/UTM/COOKIE/URL),\n"
            . "     а не по личности клиента. Подделанный реферер даёт свободный\n"
            . "     обход блокировок — проверьте правило и его условия.\n",
            Console::FG_GREY
        );
    }

    /**
     * @param LogEntry[] $entries
     * @return void
     */
    protected function printEntries(array $entries)
    {
        $this->section('Записи (--show)');

        $shown = 0;

        foreach ($entries as $entry) {
            if ($shown >= $this->limit) {
                $this->stdout(sprintf(
                    "\n  … показано %d из %d, увеличьте --limit\n",
                    $this->limit,
                    count($entries)
                ), Console::FG_GREY);
                break;
            }

            $shown++;

            $this->stdout(sprintf(
                "  %s  %-16s %-22s %s\n",
                $entry->timeText(),
                $entry->ip,
                $entry->event,
                $this->truncate($entry->message, 70)
            ), $entry->event === 'BOT_RANGE_OK' ? Console::FG_GREY : null);

            if ($entry->bot !== '' || $entry->refFromMessage !== '') {
                $this->stdout(sprintf(
                    "        бот: %s%s\n",
                    $entry->bot !== '' ? $entry->bot : '—',
                    $entry->refFromMessage !== '' ? ', REF: ' . $entry->refFromMessage : ''
                ), Console::FG_GREY);
            }
        }
    }

    /**
     * @param LogAnalyzer          $analyzer
     * @param array<string, mixed> $report
     * @return void
     */
    protected function printSuggest(LogAnalyzer $analyzer, array $report)
    {
        $this->section('Готовые строки для knownBots');

        $lines = $analyzer->suggestKnownBotsLines($report);

        if ($lines === []) {
            $this->stdout("  недостаточно данных для подсказки\n", Console::FG_GREY);
            return;
        }

        $this->stdout(
            "  Подсети подобраны по /" . $this->mask . " из этого журнала.\n"
            . "  Это НЕ официальные диапазоны владельца — сверяйтесь с документацией\n"
            . "  поисковика. Вставлять в настройку «Список известных ботов»:\n\n",
            Console::FG_YELLOW
        );

        foreach ($lines as $line) {
            $this->stdout('  ' . $line . "\n");
        }

        $this->stdout(
            "\n  Если в списке выше есть скриптовые клиенты (curl, wget,\n"
            . "  python-requests и подобные) — эти строки добавлять НЕ надо:\n"
            . "  whitelist строится по имени бота из UA, и любой запрос с той же\n"
            . "  строкой UA получит статус доверенного. Для мусорных клиентов\n"
            . "  range= не настраивают, их место в чёрном списке.\n",
            Console::FG_GREY
        );

        $this->stdout(
            "\n  Напоминание: config/webguard.php пакета — только значение по умолчанию.\n"
            . "  Действующий список задаётся в params['webguard'] → botdetect_known_bots\n"
            . "  (params-local.php приложения). После правки сбросьте кэш:\n"
            . "    php yii webguard/clean --cache-only\n",
            Console::FG_GREY
        );
    }

    // -----------------------------------------------------------------
    //  Утилиты вывода
    // -----------------------------------------------------------------

    /**
     * @param string $title
     * @return void
     */
    protected function section($title)
    {
        $this->stdout("\n" . $title . "\n", Console::FG_YELLOW);
        $this->stdout(str_repeat('-', mb_strlen($title)) . "\n", Console::FG_GREY);
    }

    /**
     * @param string $key
     * @param string $value
     * @return void
     */
    protected function kv($key, $value)
    {
        $this->stdout(sprintf("  %-22s %s\n", $key . ':', $value));
    }

    /**
     * Печатает простую таблицу с выравниванием по ширине колонок.
     *
     * @param string[]  $headers
     * @param string[][] $rows
     * @return void
     */
    protected function table(array $headers, array $rows)
    {
        if ($rows === []) {
            $this->stdout("  нет данных\n", Console::FG_GREY);
            return;
        }

        $widths = [];

        foreach ($headers as $i => $header) {
            $widths[$i] = mb_strlen($header);
        }

        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $width = mb_strlen($cell);
                if ($width > $widths[$i]) {
                    $widths[$i] = $width;
                }
            }
        }

        $line = '  ';
        foreach ($headers as $i => $header) {
            $line .= $this->pad($header, $widths[$i]) . '  ';
        }
        $this->stdout(rtrim($line) . "\n", Console::FG_GREY);

        foreach ($rows as $row) {
            $line = '  ';
            foreach ($row as $i => $cell) {
                $line .= $this->pad($cell, $widths[$i]) . '  ';
            }
            $this->stdout(rtrim($line) . "\n");
        }
    }

    /**
     * @param string $text
     * @param int    $width
     * @return string
     */
    protected function pad($text, $width)
    {
        $len = mb_strlen($text);
        // Числовые колонки выравниваем вправо.
        $right = $len > 0 && ctype_digit($text);

        return $right
            ? str_repeat(' ', max(0, $width - $len)) . $text
            : $text . str_repeat(' ', max(0, $width - $len));
    }

    /**
     * @param string $text
     * @param int    $limit
     * @return string
     */
    protected function truncate($text, $limit)
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, $limit - 1) . '…';
    }

    /**
     * @param array<string, int> $counts
     * @return string
     */
    protected function formatCounts(array $counts)
    {
        $parts = [];

        foreach ($counts as $key => $count) {
            $parts[] = $key . '=' . $count;
        }

        return $parts === [] ? '—' : implode(', ', $parts);
    }

    /**
     * @param int $count
     * @param int $total
     * @return string
     */
    protected function percent($count, $total)
    {
        if ($total <= 0) {
            return '—';
        }

        return sprintf('%.1f%%', $count / $total * 100);
    }

    /**
     * @param int $seconds
     * @return string
     */
    protected function humanDuration($seconds)
    {
        $seconds = (int) $seconds;

        if ($seconds < 60) {
            return $seconds . ' с';
        }

        if ($seconds < 3600) {
            return sprintf('%d мин %d с', intdiv($seconds, 60), $seconds % 60);
        }

        if ($seconds < 86400) {
            return sprintf('%d ч %d мин', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
        }

        return sprintf('%d д %d ч', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600));
    }
}
