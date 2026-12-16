<?php

/**
 * Анализ журналов WebGuard: агрегация, аномалии, сверка источников.
 *
 * Класс НЕ читает файлы и не ходит в БД: он принимает уже разобранные
 * LogEntry и возвращает отчёт в виде массива. Чтение — забота
 * LogReader и консольной команды, поэтому анализатор тестируется без
 * приложения и без файловой системы.
 *
 * Что считается полезным на практике:
 *   - какие боты и события вообще есть в журнале и как часто;
 *   - какие IP у ботов, в какие подсети они складываются (подсказка для
 *     range= в knownBots);
 *   - какие боты падают на проверке DNS и WHOIS (то есть кандидаты на
 *     донастройку owner=/range=);
 *   - сколько раз один и тот же IP блокировался повторно (признак либо
 *     атаки, либо неверно настроенного бота);
 *   - расхождение времени между PHP-логом и access-логом nginx (разные
 *     часовые пояса процессов — реальная проблема, замеченная на проде).
 *
 * @package alexdotby\webguard\Service\Log
 */

namespace alexdotby\webguard\Service\Log;

class LogAnalyzer
{
    /**
     * События, означающие успешную проверку бота.
     *
     * @var string[]
     */
    protected $okEvents = [
        'BOT_RANGE_OK', 'BOT_DNS_OK', 'BOT_WHOIS_OK', 'BOT_OK',
        'CAPTCHA_OK', 'SYNC_OK',
    ];

    /**
     * События, означающие провал проверки.
     *
     * @var string[]
     */
    protected $failEvents = [
        'BOT_DNS_FAIL', 'BOT_WHOIS_FOREIGN', 'CAPTCHA_FAIL', 'SYNC_ERROR',
    ];

    /**
     * События, которые не являются решением «пустить или нет».
     *
     * Их много по объёму (WHOIS_EMPTY пишется на каждый запрос при пустом
     * ответе whois), и они не должны попадать в статистику вердиктов.
     *
     * @var string[]
     */
    protected $neutralEvents = [
        'BOT_WHOIS_EMPTY', 'GEOBLOCK_MISSING', 'DRYRUN_BLOCK',
    ];

    /**
     * Ширина маски по умолчанию при подборе подсетей для range=.
     *
     * @var int
     */
    protected $suggestMask = 24;

    /**
     * @param int $mask
     * @return $this
     */
    public function setSuggestMask($mask)
    {
        $mask = (int) $mask;

        if ($mask >= 8 && $mask <= 32) {
            $this->suggestMask = $mask;
        }

        return $this;
    }

    /**
     * Строит отчёт по набору записей.
     *
     * @param LogEntry[] $entries
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function analyze(array $entries, array $options = [])
    {
        $topIpLimit = isset($options['topIpLimit']) ? (int) $options['topIpLimit'] : 20;
        $topLimit = isset($options['topLimit']) ? (int) $options['topLimit'] : 20;

        $report = [
            'total' => 0,
            'bySource' => [],
            'byEvent' => [],
            'byLevel' => [],
            'byBot' => [],
            'byIp' => [],
            'byCountry' => [],
            'byStatus' => [],
            'byHour' => [],
            'byDay' => [],
            'verdicts' => ['ok' => 0, 'fail' => 0, 'neutral' => 0, 'blocked' => 0],
            'uniqueIp' => [],
            'uniqueBot' => [],
            'uniqueUa' => [],
            'uaByBot' => [],
            'ipByBot' => [],
            'subnets' => [],
            'rangeMismatch' => [],
            'timeRange' => ['from' => null, 'to' => null],
            'timezoneSuspects' => [],
            'repeatedBlocks' => [],
            'blockedClients' => [],
            'unknownEvents' => [],
            'whitelistOutsiders' => [],
            'errors' => 0,
        ];

        // IP, хоть раз опознанные как бот: нужны, чтобы отличить настоящего
        // бота от произвольного клиента с подделанным реферером.
        $botIps = [];
        $whitelist = [];

        foreach ($entries as $entry) {
            if (!$entry instanceof LogEntry) {
                continue;
            }

            if ($entry->bot !== '' && $entry->ip !== '') {
                $botIps[$entry->ip] = true;
            }

            if (strncmp($entry->event, 'WHITELIST_', 10) === 0 && $entry->ip !== '') {
                $key = $entry->event . '|' . $entry->ip;

                if (!isset($whitelist[$key])) {
                    $whitelist[$key] = [
                        'ip' => $entry->ip,
                        'event' => $entry->event,
                        'count' => 0,
                        'ref' => $entry->refFromMessage,
                        'bot' => $entry->bot,
                    ];
                }

                $whitelist[$key]['count']++;

                if ($whitelist[$key]['ref'] === '' && $entry->refFromMessage !== '') {
                    $whitelist[$key]['ref'] = $entry->refFromMessage;
                }
            }
        }

        foreach ($entries as $entry) {
            if (!$entry instanceof LogEntry) {
                continue;
            }

            $report['total']++;
            $this->bump($report['bySource'], $entry->source);
            $this->bump($report['byEvent'], $entry->event !== '' ? $entry->event : 'UNKNOWN');

            if ($entry->level !== '') {
                $this->bump($report['byLevel'], $entry->level);
            }

            if ($entry->bot !== '') {
                $this->bump($report['byBot'], $entry->bot);
                $report['uniqueBot'][$entry->bot] = true;
                $this->bumpNested($report['ipByBot'], $entry->bot, $entry->ip);
                $this->bumpSet($report['uaByBot'], $entry->bot, $entry->userAgent);
            }

            if ($entry->ip !== '') {
                $this->bump($report['byIp'], $entry->ip);
                $report['uniqueIp'][$entry->ip] = true;
                $subnet = $this->subnetOf($entry->ip);
                if ($subnet !== null) {
                    $this->bump($report['subnets'], $subnet);
                }
            }

            if ($entry->userAgent !== '') {
                $report['uniqueUa'][$entry->userAgent] = true;
            }

            if ($entry->country !== '') {
                $this->bump($report['byCountry'], $entry->country);
            }

            if ($entry->status > 0) {
                $this->bump($report['byStatus'], (string) $entry->status);
            }

            if ($entry->time !== null) {
                $this->bump($report['byHour'], date('Y-m-d H:00', $entry->time));
                $this->bump($report['byDay'], date('Y-m-d', $entry->time));

                if ($report['timeRange']['from'] === null || $entry->time < $report['timeRange']['from']) {
                    $report['timeRange']['from'] = $entry->time;
                }

                if ($report['timeRange']['to'] === null || $entry->time > $report['timeRange']['to']) {
                    $report['timeRange']['to'] = $entry->time;
                }
            }

            // Вердикты
            if (in_array($entry->event, $this->okEvents, true)) {
                $report['verdicts']['ok']++;
            } elseif (in_array($entry->event, $this->failEvents, true)) {
                $report['verdicts']['fail']++;
            } elseif (in_array($entry->event, $this->neutralEvents, true)) {
                $report['verdicts']['neutral']++;
            }

            if ($this->isBlocked($entry)) {
                $report['verdicts']['blocked']++;
                $this->bump($report['repeatedBlocks'], $entry->ip);
                $this->collectBlocked($report['blockedClients'], $entry);
            }

            if ($entry->level === 'error') {
                $report['errors']++;
            }

            // BOT_RANGE_OK: сверяем IP из сообщения с адресом клиента.
            // Расхождение означает, что range= настроен на чужой диапазон —
            // бот «прошёл» по диапазону, к которому сам не принадлежит.
            if ($entry->rangeFromMessage !== '' && $entry->ip !== ''
                && strpos($entry->rangeFromMessage, '/') === false
                && $entry->rangeFromMessage !== $entry->ip) {
                $report['rangeMismatch'][] = [
                    'ip' => $entry->ip,
                    'message' => $entry->rangeFromMessage,
                    'bot' => $entry->bot,
                    'time' => $entry->timeText(),
                ];
            }

            if ($this->isUnknownEvent($entry->event)) {
                $this->bump($report['unknownEvents'], $entry->event);
            }
        }

        // Сортировки «от частого к редкому».
        arsort($report['byEvent']);
        arsort($report['byBot']);
        arsort($report['byIp']);
        arsort($report['byCountry']);
        arsort($report['byHour']);
        arsort($report['subnets']);
        arsort($report['unknownEvents']);

        // Причины провалов проверки бота — отдельно, это главный рабочий
        // материал: именно они показывают, каких ботов надо донастроить.
        $report['botFailures'] = $this->botFailures($entries);

        // Сверка поясов требует записей из обоих журналов, поэтому зависит
        // от набора источников; считается здесь, чтобы отчёт был цельным.
        $report['timezoneSuspects'] = $this->timezoneSuspects($entries);

        // Белые списки от клиентов, которые ни разу не были опознаны как бот.
        foreach ($whitelist as $row) {
            if (isset($botIps[$row['ip']]) || $row['bot'] !== '') {
                continue;
            }

            $report['whitelistOutsiders'][] = $row;
        }

        usort($report['whitelistOutsiders'], function ($a, $b) {
            if ($a['count'] === $b['count']) {
                return strcmp($a['ip'], $b['ip']);
            }

            return $b['count'] - $a['count'];
        });

        ksort($report['byDay']);
        $report['repeatedBlocks'] = array_filter(
            $report['repeatedBlocks'],
            function ($count) {
                return $count > 1;
            }
        );
        arsort($report['repeatedBlocks']);

        // Сводная таблица блокировок: сперва чаще блокируемые, при равенстве —
        // по IP, чтобы порядок не «прыгал» между запусками.
        usort($report['blockedClients'], function ($a, $b) {
            if ($a['count'] === $b['count']) {
                return strcmp($a['ip'], $b['ip']);
            }

            return $b['count'] - $a['count'];
        });

        $report['uniqueIp'] = array_keys($report['uniqueIp']);
        $report['uniqueBot'] = array_keys($report['uniqueBot']);
        $report['countUniqueIp'] = count($report['uniqueIp']);
        $report['countUniqueBot'] = count($report['uniqueBot']);
        $report['countUniqueUa'] = count($report['uniqueUa']);

        $report['byIp'] = array_slice($report['byIp'], 0, $topIpLimit, true);
        $report['byBot'] = array_slice($report['byBot'], 0, $topLimit, true);
        $report['byEvent'] = array_slice($report['byEvent'], 0, $topLimit, true);
        $report['subnets'] = array_slice($report['subnets'], 0, $topLimit, true);
        $report['rangeMismatch'] = array_slice($report['rangeMismatch'], 0, $topLimit);
        $report['repeatedBlocks'] = array_slice($report['repeatedBlocks'], 0, $topLimit, true);

        return $report;
    }

    /**
     * Провалы DNS/WHOIS в разрезе ботов.
     *
     * @param LogEntry[] $entries
     * @return array<string, array<string, int>>
     */
    public function botFailures(array $entries)
    {
        $result = [];

        foreach ($entries as $entry) {
            if (!$entry instanceof LogEntry || $entry->bot === '') {
                continue;
            }

            if (!in_array($entry->event, $this->failEvents, true)
                && !in_array($entry->event, $this->neutralEvents, true)) {
                continue;
            }

            if (!isset($result[$entry->bot])) {
                $result[$entry->bot] = [];
            }

            $this->bump($result[$entry->bot], $entry->event);
        }

        foreach ($result as $bot => $events) {
            arsort($result[$bot]);
        }

        ksort($result);

        return $result;
    }

    /**
     * Заблокирован ли запрос по этой записи.
     *
     * У PHP-лога признак — код события: BLOCK, FAKEBOT_*, BLACKLIST*,
     * GEOBLOCK_* (кроме GEOBLOCK_MISSING — это лишь отсутствие заголовка
     * страны, а не блокировка).
     * У nginx — статус 403.
     *
     * @param LogEntry $entry
     * @return bool
     */
    protected function isBlocked(LogEntry $entry)
    {
        if ($entry->status === 403) {
            return true;
        }

        $event = $entry->event;

        if ($event === '' || $event === 'GEOBLOCK_MISSING') {
            return false;
        }

        if (strncmp($event, 'BLACKLIST', 9) === 0) {
            return true;
        }

        if (strncmp($event, 'FAKEBOT', 7) === 0) {
            return true;
        }

        // Кастомные правила из конфига: действие block даёт CUSTOM_<ИМЯ>.
        // Правила с action=log тоже пишут CUSTOM_*, но блокировкой не
        // являются — их видно по сообщению «log only».
        if (strncmp($event, 'CUSTOM_', 7) === 0) {
            return strpos($entry->message, 'log only') === false;
        }

        if (strncmp($event, 'GEOBLOCK_', 9) === 0) {
            return true;
        }

        return $event === 'BLOCK' || $event === 'DRYRUN_BLOCK';
    }

    /**
     * Копит блокировки по IP для сводной таблицы.
     *
     * Ключ — IP, поэтому один клиент даёт одну строку независимо от числа
     * запросов. Причины собираются множеством: один и тот же IP может быть
     * заблокирован и по чёрному списку, и как фейк-бот.
     *
     * @param array<string, array<string, mixed>> $target
     * @param LogEntry                            $entry
     * @return void
     */
    protected function collectBlocked(array &$target, LogEntry $entry)
    {
        $ip = $entry->ip !== '' ? $entry->ip : '--';

        if (!isset($target[$ip])) {
            $target[$ip] = [
                'ip' => $ip,
                'bot' => '',
                'country' => '',
                'count' => 0,
                'reasons' => [],
                'first' => null,
                'last' => null,
                'status' => 0,
            ];
        }

        $row = &$target[$ip];

        $row['count']++;

        if ($reason = $this->blockReason($entry->event)) {
            $this->bump($row['reasons'], $reason);
        }

        // Клиент — имя из User-Agent; у скриптов это curl/wget, и путать их
        // с ботами не надо, поэтому колонка так и названа.
        if ($row['bot'] === '' && $entry->bot !== '') {
            $row['bot'] = $entry->bot;
        }

        if ($row['country'] === '' && $entry->country !== '') {
            $row['country'] = $entry->country;
        }

        if ($entry->status > 0) {
            $row['status'] = $entry->status;
        }

        if ($entry->time !== null) {
            if ($row['first'] === null || $entry->time < $row['first']) {
                $row['first'] = $entry->time;
            }

            if ($row['last'] === null || $entry->time > $row['last']) {
                $row['last'] = $entry->time;
            }
        }

        unset($row);
    }

    /**
     * Приводит код события к человекочитаемой причине блокировки.
     *
     * GEOBLOCK_BY означает «заблокирован по стране BY», а не «код BY»,
     * поэтому код страны из имени события выносится в отдельную причину.
     *
     * @param string $event
     * @return string
     */
    protected function blockReason($event)
    {
        if ($event === '') {
            return '';
        }

        // GEOBLOCK_MISSING — отсутствие страны, отдельный случай.
        if ($event === 'GEOBLOCK_MISSING') {
            return 'геоблок: страна не определена';
        }

        if (strncmp($event, 'GEOBLOCK_', 9) === 0) {
            return 'геоблок: страна ' . substr($event, 9);
        }

        if (strncmp($event, 'FAKEBOT_', 8) === 0) {
            return 'поддельный бот: ' . strtolower(substr($event, 8));
        }

        if (strncmp($event, 'CUSTOM_', 7) === 0) {
            return 'своё правило: ' . strtolower(substr($event, 7));
        }

        if (strncmp($event, 'BLACKLIST', 9) === 0) {
            return $event === 'BLACKLIST'
                ? 'чёрный список'
                : 'чёрный список (' . strtolower(substr($event, 10)) . ')';
        }

        if ($event === 'DRYRUN_BLOCK') {
            return 'dry-run: блокировка не выполнена';
        }

        // Из access-лога nginx: причина не детализируется, видно только
        // решение — 403 от nginx. Для точной причины нужен PHP-лог.
        if ($event === 'NGINX_BLOCK') {
            return 'nginx отдал 403 (причина в PHP-логе)';
        }

        if ($event === 'BLOCK') {
            return 'блокировка';
        }

        // Прочие коды, попавшие в блокировки (например, статус 403 без кода).
        return $event;
    }

    /**
     * @param string $event
     * @return bool
     */
    protected function isUnknownEvent($event)
    {
        static $known = null;

        if ($known === null) {
            $known = array_merge(
                $this->okEvents,
                $this->failEvents,
                $this->neutralEvents,
                [
                    'WHITELIST_COOKIE', 'WHITELIST_IP', 'WHITELIST_REF', 'WHITELIST_URL',
                    'WHITELIST_UTM', 'BLACKLIST', 'BLACKLIST_IP', 'BLACKLIST_URL',
                    'GEOBLOCK', 'CAPTCHA', 'UNKNOWN', 'BOT_RANGE_OK',
                ]
            );
        }

        if ($event === '') {
            return false;
        }

        if (in_array($event, $known, true)) {
            return false;
        }

        // Динамические префиксы: GEOBLOCK_<COUNTRY>, FAKEBOT_<BOT>,
        // WHITELIST_<RULE>, CUSTOM_<ИМЯ ПРАВИЛА> и NGINX_<STATUS> —
        // последний ставит сам LogParser при разборе access-лога.
        // Имена правил задаёт пользователь, поэтому перечислить их заранее
        // нельзя: код считается известным по префиксу.
        foreach (['GEOBLOCK_', 'FAKEBOT_', 'WHITELIST_', 'BLACKLIST_', 'BOT_', 'CUSTOM_', 'NGINX_'] as $prefix) {
            if (strncmp($event, $prefix, strlen($prefix)) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Подсеть /N для IPv4 в виде «a.b.c.0/24».
     *
     * @param string $ip
     * @return string|null
     */
    protected function subnetOf($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $long = ip2long($ip);

        if ($long === false) {
            return null;
        }

        $mask = $this->suggestMask;
        $network = $mask === 0 ? 0 : ($long & (-1 << (32 - $mask)));

        return long2ip($network) . '/' . $mask;
    }

    /**
     * @param array<string, int> $target
     * @param string             $key
     * @return void
     */
    protected function bump(array &$target, $key)
    {
        if ($key === '') {
            $key = '--';
        }

        if (!isset($target[$key])) {
            $target[$key] = 0;
        }

        $target[$key]++;
    }

    /**
     * @param array<string, array<string, int>> $target
     * @param string                            $group
     * @param string                            $key
     * @return void
     */
    protected function bumpNested(array &$target, $group, $key)
    {
        if ($group === '' || $key === '') {
            return;
        }

        if (!isset($target[$group])) {
            $target[$group] = [];
        }

        $this->bump($target[$group], $key);
    }

    /**
     * @param array<string, array<string, bool>> $target
     * @param string                             $group
     * @param string                             $value
     * @return void
     */
    protected function bumpSet(array &$target, $group, $value)
    {
        if ($group === '' || $value === '') {
            return;
        }

        if (!isset($target[$group])) {
            $target[$group] = [];
        }

        $target[$group][$value] = true;
    }

    /**
     * Ищет расхождение часовых поясов между источниками.
     *
     * Берём пары «PHP-событие и nginx-событие с тем же IP», у которых
     * разница времени кратна 30 минутам и лежит в пределах суток. Это
     * указывает на разные TZ у PHP-FPM и nginx — из-за этого один и тот же
     * запрос выглядит как два разных, и журнал невозможно сопоставить.
     *
     * ВАЖНО: сверка опирается на то, что время из PHP-лога не содержит
     * смещения и читается как «настенное» в date.timezone процесса, а время
     * из access-лога nginx содержит явное смещение, то есть является
     * абсолютным моментом. Поэтому корректность зависит от пояса, в котором
     * запущена команда: при неверном date.timezone расхождение исказится на
     * величину смещения. Вызывающий код должен задать пояс до разбора.
     *
     * @param LogEntry[] $entries
     * @return array<int, array<string, mixed>>
     */
    public function timezoneSuspects(array $entries)
    {
        $byIp = [];

        foreach ($entries as $entry) {
            if (!$entry instanceof LogEntry || $entry->ip === '' || $entry->time === null) {
                continue;
            }

            $byIp[$entry->ip][$entry->source][] = $entry->time;
        }

        $result = [];

        foreach ($byIp as $ip => $times) {
            if (!isset($times[LogEntry::SOURCE_PHP], $times[LogEntry::SOURCE_NGINX])) {
                continue;
            }

            // Сопоставляем не все комбинации, а ближайшие по времени пары:
            // у одного IP в обоих журналах бывает много разных запросов, и
            // перебор всех пар даёт случайные сдвиги, кратные получасу.
            $counts = [];

            foreach ($times[LogEntry::SOURCE_PHP] as $phpTime) {
                $closest = null;
                $closestDelta = null;

                foreach ($times[LogEntry::SOURCE_NGINX] as $nginxTime) {
                    $delta = $nginxTime - $phpTime;

                    if ($delta === 0) {
                        // Совпало до секунды — это одна и та же запись, а не
                        // расхождение поясов.
                        $closest = null;
                        $closestDelta = null;
                        break;
                    }

                    if ($closestDelta === null || abs($delta) < abs($closestDelta)) {
                        $closest = $delta;
                        $closestDelta = $delta;
                    }
                }

                if ($closestDelta === null) {
                    continue;
                }

                if (!isset($counts[$closest])) {
                    $counts[$closest] = 0;
                }

                $counts[$closest]++;
            }

            if ($counts === []) {
                continue;
            }

            arsort($counts);
            $delta = (int) key($counts);
            $absDelta = abs($delta);

            if ($absDelta === 0 || $absDelta > 24 * 3600 || $absDelta % 1800 !== 0) {
                continue;
            }

            $result[] = [
                'ip' => $ip,
                'delta' => $delta,
                'deltaText' => $this->humanDelta($delta),
                'hits' => $counts[$delta],
            ];
        }

        return $result;
    }

    /**
     * @param int $seconds
     * @return string
     */
    protected function humanDelta($seconds)
    {
        $sign = $seconds < 0 ? '-' : '+';
        $seconds = abs($seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return sprintf('%s%d ч %02d мин', $sign, $hours, $minutes);
    }

    /**
     * Готовые строки для вставки в knownBots — по подсетям ботов.
     *
     * Подсказка не заменяет официальные диапазоны владельца: она лишь
     * показывает, из каких сетей бот реально приходил в этом журнале.
     *
     * @param array<string, mixed> $report
     * @return string[]
     */
    public function suggestKnownBotsLines(array $report)
    {
        $lines = [];

        if (!isset($report['ipByBot']) || !is_array($report['ipByBot'])) {
            return $lines;
        }

        foreach ($report['ipByBot'] as $bot => $ips) {
            $subnets = [];

            foreach (array_keys($ips) as $ip) {
                $subnet = $this->subnetOf($ip);
                if ($subnet !== null) {
                    $subnets[$subnet] = true;
                }
            }

            if ($subnets === []) {
                continue;
            }

            $lines[] = sprintf(
                '%-24s range=%s',
                $bot . ':',
                implode(',', array_keys($subnets))
            );
        }

        sort($lines);

        return $lines;
    }
}
