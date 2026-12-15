<?php

/**
 * Разбор строк журналов WebGuard в объекты LogEntry.
 *
 * Поддерживаются три формата:
 *
 *   1. PHP-лог Yii (категория webguard) — то, что пишет Logger::event():
 *      2026-12-15 15:04:47 [57.141.6.36][Mozilla/5.0 ... (compatible; ...)] [info][webguard] BOT_RANGE_OK: ...
 *   2. access-лог nginx формата webguard_block (см. NginxConfigBuilder::blockLogFormat()):
 *      57.141.6.36 - US [15/Dec/2026:15:04:47 +0300] "example.com" "GET / HTTP/1.1" 403 1234 "-" "Mozilla/5.0 ..."
 *   3. записи таблицы {{%webguard_log}} (разбираются не здесь, а в LogAnalyzer).
 *
 * ГЛАВНАЯ СЛОЖНОСТЬ — разбор PHP-строки. User-Agent в ней завёрнут в
 * квадратные скобки, но сам содержит и запятые, и точки с запятой, и КРУГЛЫЕ
 * скобки, например:
 *
 *   [Mozilla/5.0 (Macintosh; ...) ... (compatible; meta-externalagent/1.1 (+https://...))]
 *
 * Поэтому ни explode(']'), ни жадный preg_match('/^\[(.*)\]/') не годятся:
 * жадное выражение съест закрывающую скобку категории. Разбор ведётся
 * сканером по фиксированным позициям — от начала строки, где структура
 * известна заранее.
 *
 * @package alexdotby\webguard\Service\Log
 */

namespace alexdotby\webguard\Service\Log;

class LogParser
{
    /**
     * Разбирает одну строку PHP-лога.
     *
     * @param string $line
     * @param string $file
     * @param int    $lineNo
     * @return LogEntry|null null, если строка не похожа на запись WebGuard
     */
    public function parsePhpLine($line, $file = '', $lineNo = 0)
    {
        $line = rtrim($line, "\r\n");

        if (trim($line) === '') {
            return null;
        }

        // Дата строго фиксированной длины: 2026-12-15 15:04:47
        if (!preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\s/', $line, $m)) {
            return null;
        }

        // Смещаемся к первому '[' после даты: между ними пробел-разделитель,
        // а сам формат допускает больше одного пробела.
        $offset = strpos($line, '[', strlen($m[1]));

        if ($offset === false) {
            return null;
        }

        $entry = new LogEntry();
        $entry->source = LogEntry::SOURCE_PHP;
        $entry->file = $file;
        $entry->lineNo = $lineNo;
        $entry->timeRaw = $m[1];
        $entry->raw = $line;

        $parsed = strtotime($m[1]);
        $entry->time = $parsed !== false ? $parsed : null;

        // [IP] — квадратные скобки без вложенности.
        $ip = $this->readBracket($line, $offset);
        if ($ip === null) {
            return null;
        }

        $entry->ip = trim($ip[0]);

        // [User-Agent] — внутри КРУГЛЫЕ скобки, поэтому читаем до первого ']',
        // за которым сразу идёт пробел или конец строки. Эвристика надёжнее
        // жадного совпадения: UA не заканчивается на '] '.
        $ua = $this->readUserAgent($line, $ip[1]);
        if ($ua === null) {
            return null;
        }

        $entry->userAgent = $ua[0];
        $entry->bot = $this->detectBot($entry->userAgent);

        // Дальше идёт ' [level][category] сообщение' — либо без уровня.
        $rest = ltrim(substr($line, $ua[1]));

        $level = $this->readBracket($rest, 0);
        if ($level !== null) {
            $after = ltrim(substr($rest, $level[1]));

            $category = $this->readBracket($after, 0);
            if ($category !== null) {
                $entry->level = trim($level[0]);
                $entry->category = trim($category[0]);
                $rest = ltrim(substr($after, $category[1]));
            }
        }

        // Необязательный блок страны перед событием: 'country=RU BOT_WHOIS_EMPTY: …'.
        // Пишется Logger::prefixCountry().
        //
        // Приставка обязательна: по одним лишь двум буквам блок неотличим
        // от сообщения — '[NO] …' или '[IN] …' это и код страны, и слово.
        // Строки старого формата (без блока) разбираются как раньше.
        if (preg_match('/^country=([A-Za-z]{2})\s+/', $rest, $c)) {
            $entry->country = strtoupper($c[1]);
            $rest = substr($rest, strlen($c[0]));
        }

        $entry->message = $rest;
        $this->extractEvent($entry);
        $entry->seal();

        return $entry;
    }

    /**
     * Разбирает одну строку access-лога nginx формата webguard_block.
     *
     * @param string $line
     * @param string $file
     * @param int    $lineNo
     * @return LogEntry|null
     */
    public function parseNginxLine($line, $file = '', $lineNo = 0)
    {
        $line = rtrim($line, "\r\n");

        if (trim($line) === '') {
            return null;
        }

        // $remote_addr - <geo> [$time_local] "$host" "$request" $status $bytes "$referer" "$ua"
        $pattern = '/^(\S+)\s+-\s+(\S*)\s+\[([^\]]+)\]\s+"([^"]*)"\s+"([^"]*)"\s+(\d{3})\s+(\d+)\s+"([^"]*)"\s+"([^"]*)"\s*$/';

        if (!preg_match($pattern, $line, $m)) {
            return null;
        }

        $entry = new LogEntry();
        $entry->source = LogEntry::SOURCE_NGINX;
        $entry->file = $file;
        $entry->lineNo = $lineNo;
        $entry->raw = $line;
        $entry->ip = $m[1];
        $entry->country = $m[2] === '-' ? '' : $m[2];
        $entry->timeRaw = $m[3];
        $entry->url = $m[5];
        $entry->status = (int) $m[6];
        $entry->referrer = $m[8] === '-' ? '' : $m[8];
        $entry->userAgent = $m[9];
        $entry->bot = $this->detectBot($entry->userAgent);

        // 15/Dec/2026:15:04:47 +0300
        $time = \DateTime::createFromFormat('d/M/Y:H:i:s O', $m[3]);
        if ($time !== false) {
            $entry->time = $time->getTimestamp();
        } else {
            $parsed = strtotime($m[3]);
            $entry->time = $parsed !== false ? $parsed : null;
        }

        // События в access-логе нет, но по статусу видно блокировку.
        $entry->event = $entry->status === 403 ? 'NGINX_BLOCK' : 'NGINX_' . $entry->status;
        $entry->seal();

        return $entry;
    }

    /**
     * Читает содержимое квадратных скобок, начиная с позиции $offset.
     *
     * Вложенности нет: содержимое — до первого ']'.
     *
     * @param string $text
     * @param int    $offset
     * @return array{0: string, 1: int}|null [содержимое, позиция после ']']
     */
    protected function readBracket($text, $offset)
    {
        if (!isset($text[$offset]) || $text[$offset] !== '[') {
            return null;
        }

        $end = strpos($text, ']', $offset);

        if ($end === false) {
            return null;
        }

        return [substr($text, $offset + 1, $end - $offset - 1), $end + 1];
    }

    /**
     * Читает User-Agent в квадратных скобках, внутри которого есть круглые.
     *
     * Ищем последний ']' перед последовательностью ' [level][category] ' или
     * перед концом строки. Так надёжнее, чем «первый ] подряд»: UA сам
     * квадратных скобок не содержит, но содержит ']' только как терминатор.
     *
     * @param string $text
     * @param int    $offset
     * @return array{0: string, 1: int}|null
     */
    protected function readUserAgent($text, $offset)
    {
        if (!isset($text[$offset]) || $text[$offset] !== '[') {
            return null;
        }

        $start = $offset + 1;

        // Ищем '] [' — границу между UA и блоком уровня. Это точный признак:
        // пробел между двумя квадратными скобками встречается только здесь.
        $marker = strpos($text, '] [', $start);

        if ($marker !== false) {
            return [substr($text, $start, $marker - $start), $marker + 1];
        }

        // Запасной вариант: блок уровня отсутствует, UA идёт до последнего ']'.
        $end = strrpos($text, ']');

        if ($end === false || $end < $start) {
            return null;
        }

        return [substr($text, $start, $end - $start), $end + 1];
    }

    /**
     * Выделяет имя бота из User-Agent.
     *
     * Разбор намеренно консервативный: берём токен в круглых скобках вида
     * "(compatible; meta-externalagent/1.1 ...)" либо первое слово продукта.
     * Полный список известных ботов живёт в config/webguard.php и в
     * BotMatcher — здесь нужен только ярлык для группировки в отчёте.
     *
     * @param string $userAgent
     * @return string
     */
    protected function detectBot($userAgent)
    {
        if ($userAgent === '') {
            return '';
        }

        // googlebot/2.1, bingbot/2.0, meta-externalagent/1.1, GPTBot/1.2 ...
        if (preg_match_all('#([A-Za-z][A-Za-z0-9_.-]{2,})/(\d+(?:\.\d+)*)#', $userAgent, $m)) {
            foreach ($m[1] as $index => $token) {
                $lower = strtolower($token);

                if (in_array($lower, $this->uaNoiseTokens(), true)) {
                    continue;
                }

                return $lower;
            }

            // Все токены оказались служебными (Safari/Chrome/AppleWebKit) —
            // значит это обычный браузер, а не бот.
            return '';
        }

        return '';
    }

    /**
     * Токены User-Agent, которые встречаются у обычных браузеров.
     *
     * Появление любого из них само по себе не делает клиента ботом —
     * иначе весь трафик попал бы в отчёт как «Chrome».
     *
     * @return string[]
     */
    protected function uaNoiseTokens()
    {
        return [
            'mozilla', 'applewebkit', 'chrome', 'chromium', 'safari', 'firefox',
            'edg', 'edgios', 'edga', 'opr', 'opera', 'version', 'gecko',
            'khtml', 'trident', 'msie', 'crios', 'fxios', 'wv', 'mobile',
            'samsungbrowser', 'yabrowser', 'vivaldi', 'seamonkey',
        ];
    }

    /**
     * Разбирает сообщение на код события и смысловые части.
     *
     * Формат сообщения — 'КОД: текст' либо просто 'КОД'.
     *
     * @param LogEntry $entry
     * @return void
     */
    protected function extractEvent(LogEntry $entry)
    {
        $message = $entry->message;

        if ($message === '') {
            $entry->event = 'UNKNOWN';
            return;
        }

        if (preg_match('/^([A-Z][A-Z0-9_]*)\s*:?\s*(.*)$/s', $message, $m)) {
            $entry->event = $m[1];
            $entry->message = $m[2] !== '' ? $m[2] : $message;
            $detail = $m[2];
        } else {
            $entry->event = 'UNKNOWN';
            $detail = $message;
        }

        // WHITELIST_REF: Whitelisted by REF: https://www.google.com/
        if (preg_match('#https?://\S+#', $detail, $u)) {
            $entry->refFromMessage = rtrim($u[0], '.,;)');
        }

        // BOT_RANGE_OK: Bot meta-externalagent matched configured IP range: 57.141.6.36
        if (preg_match('/range:\s*(\d{1,3}(?:\.\d{1,3}){3}(?:\/\d{1,2})?)/i', $detail, $r)) {
            $entry->rangeFromMessage = $r[1];
        }

        // Имя бота из сообщения надёжнее, чем из UA: в BOT_* оно уже выделено
        // сопоставителем и совпадает с ключом списка knownBots.
        if (preg_match('/\bBot\s+([A-Za-z][A-Za-z0-9_-]+)/', $detail, $b)) {
            $entry->bot = strtolower($b[1]);
        }
    }
}
