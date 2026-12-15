<?php

/**
 * DNS/WHOIS-проверка принадлежности IP поисковому роботу.
 *
 * Перенос dnsVerify()/whoisVerify()/extractDomainLines() из
 * AdvancedWebGuardBotdetect. Отличия от Joomla-версии:
 *   - WHOIS выполняется напрямую по TCP/43, без внешнего бинаря whois:
 *     в Joomla-версии был shell_exec('timeout 10 whois ...'), затем
 *     запуск процесса — оба варианта требуют установленного whois, и в
 *     проде он отсутствовал, из-за чего проверка молча не работала;
 *   - «не удалось определить владельца» отделено от «владелец другой»:
 *     первое возвращает null (пропуск), второе — false (блокировка).
 *     Раньше любое несовпадение означало блокировку, что давало ложные
 *     срабатывания на роботах, чьи домены в whois не встречаются.
 *
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use yii\base\Component;

class BotVerifier extends Component
{
    /** @var int Таймаут DNS-операции в секундах */
    public $dnsTimeout = 5;

    /** @var int Таймаут WHOIS-запроса в секундах */
    public $whoisTimeout = 10;

    /**
     * @var string[] Поля whois-вывода, описывающие владельца сети.
     *
     * Сравнение идёт по началу строки (регистр не важен). Перечислены все
     * три формы, которые встречаются в реальных RIR-выгрузках:
     * 'orgname:' (ARIN), 'org-name:' (RIPE) и 'organization:' (ARIN-связка).
     * Без 'orgname:' владелец сети из ARIN не попадает в выборку вовсе,
     * а именно там лежат Google и Microsoft.
     *
     * Комментарии, abuse-контакты и ссылки сюда НЕ входят: домен сервиса
     * (google.com, fb.com) в этом выводе не встречается ни разу, поэтому
     * поиск по произвольным строкам давал совпадения только случайно —
     * по URL вида https://www.google.com/contact/ в тексте комментария.
     */
    public $whoisDomainFields = [
        'orgname:', 'org-name:', 'organization:', 'netname:', 'descr:',
        'owner:', 'netrange:', 'domain:', 'custname:', 'responsible:',
    ];

    /**
     * Этап 1: Reverse DNS + Forward DNS.
     *
     * Хост считается подтверждённым, если обратное разрешение дало имя,
     * прямое разрешение вернуло исходный IP, и имя содержит один из
     * разрешённых доменов поисковика.
     *
     * @param string   $ip
     * @param string[] $allowedDomains
     * @return bool
     */
    public function dnsVerify($ip, array $allowedDomains)
    {
        if ($ip === '' || $allowedDomains === []) {
            return false;
        }

        $hostname = $this->reverseLookup($ip);

        if ($hostname === null || $hostname === $ip) {
            return false;
        }

        $resolved = $this->forwardLookup($hostname);
        if ($resolved === null || $resolved !== $ip) {
            return false;
        }

        foreach ($allowedDomains as $domain) {
            if (stripos($hostname, (string) $domain) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Этап 2: WHOIS-фолбэк.
     *
     * Семантика возврата сохранена, но меняется трактовка «не нашли»:
     *
     *   true  — в полях владельца сети найден ожидаемый оператор;
     *   null  — WHOIS недоступен ЛИБО данных недостаточно для вердикта;
     *   false  — ТОЛЬКО явное противоречие: сеть принадлежит известному
     *            оператору, но другому, чем заявленный бот.
     *
     * Раньше любой промах давал false, то есть блокировку. Из-за этого
     * bingbot, perplexitybot и oai-searchbot гарантированно уходили в
     * FAKEBOT_*: их сервисные домены не встречаются в whois-выводе
     * вообще, поэтому «не нашли» означало не «подделка», а «не искали».
     * Теперь неопределённость трактуется как null (пропуск с записью в
     * журнал), а блокировка — только по доказанному несоответствию.
     *
     * @param string   $ip
     * @param string[] $allowedDomains
     * @param string[] $allowedOrgs Дополнительные «слова-владельцы» бота
     * @return bool|null
     */
    public function whoisVerify($ip, array $allowedDomains, array $allowedOrgs = [])
    {
        $output = $this->whois($ip);

        if ($output === null || trim($output) === '') {
            return null;
        }

        return $this->matchWhoisOperator($output, $allowedDomains, $allowedOrgs);
    }

    /**
     * Сопоставляет владельца сети в whois с ожидаемым оператором бота.
     *
     * @param string   $output
     * @param string[] $allowedDomains
     * @param string[] $allowedOrgs
     * @return bool|null
     */
    protected function matchWhoisOperator($output, array $allowedDomains, array $allowedOrgs = [])
    {
        $values = $this->extractDomainLines($output);

        if ($values === []) {
            // Вывод есть, но полей владельца нет — судить не о чем.
            return null;
        }

        $tokens = $this->operatorTokens($allowedDomains, $allowedOrgs);

        if ($tokens === []) {
            return null;
        }

        $haystack = implode("\n", $values);

        foreach ($tokens as $token) {
            if ($this->containsDomain($haystack, $token)) {
                return true;
            }
        }

        // Ни один оператор бота не найден. Блокируем, только если в полях
        // владельца уверенно распознан ДРУГОЙ крупный оператор.
        //
        // Проверяем по «значимым» строкам: у адресов, делегированных RIPE,
        // в выводе ARIN владельцем числится сам RIPE («ripe network
        // coordination centre»), и такой строке доверять нельзя — иначе
        // владелец сети под чужим RIR не опознаётся вовсе. Реальный
        // владелец приходит из ответа нижестоящего whois-сервера.
        $foreign = $this->detectForeignOperator($this->significantOwnerText($values));

        if ($foreign !== null) {
            return false;
        }

        return null;
    }

    /**
     * Убирает из полей владельца упоминания самих регистратур.
     *
     * RIPE/ARIN/APNIC/LACNIC/AFRINIC встречаются в выводе как владелец
     * делегированной сети, как abuse-контакт и как ссылка на отчёт о
     * распределении адресов. Это не владелец, а посредник, поэтому для
     * вывода «это чужой оператор» такие строки непригодны.
     *
     * @param string[] $values
     * @return string
     */
    protected function significantOwnerText(array $values)
    {
        $boilerplate = [
            'ripe network coordination centre',
            'reserved by the ripe ncc',
            'arin',
            'apnic',
            'lacnic',
            'afrinic',
            'iana',
            'network coordination centre',
        ];

        $kept = [];

        foreach ($values as $value) {
            $replace = false;

            foreach ($boilerplate as $needle) {
                if (strpos($value, $needle) !== false) {
                    $replace = true;
                    break;
                }
            }

            if (!$replace) {
                $kept[] = $value;
            }
        }

        return implode("\n", $kept);
    }

    /**
     * Слова-владельцы, по которым узнаётся оператор бота.
     *
     * Из домена 'googlebot.com' получается 'googlebot' и 'google';
     * для Meta дополнительно задаются 'meta', 'facebook', 'fb-block'.
     *
     * @param string[] $allowedDomains
     * @param string[] $allowedOrgs
     * @return string[]
     */
    protected function operatorTokens(array $allowedDomains, array $allowedOrgs)
    {
        $tokens = [];

        foreach ($allowedOrgs as $org) {
            $org = strtolower(trim((string) $org));

            if ($org !== '') {
                $tokens[] = $org;
            }
        }

        foreach ($allowedDomains as $domain) {
            $domain = strtolower(trim((string) $domain));

            if ($domain === '') {
                continue;
            }

            $label = explode('.', $domain);
            $label = $label[0];

            if ($label !== '' && $label !== 'www') {
                $tokens[] = $label;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Распознаёт в полях владельца постороннего крупного оператора.
     *
     * Нужен, чтобы отличить «не смогли подтвердить» (null) от «подтверждён
     * чужой» (false). Список намеренно короткий и однозначный: только те
     * операторы, чьи имена в whois не пересекаются с именами роботов.
     *
     * @param string $haystack
     * @return string|null
     */
    protected function detectForeignOperator($haystack)
    {
        $known = [
            'google'    => ['google', 'gogl'],
            'microsoft' => ['microsoft', 'msft', 'bing'],
            'amazon'    => ['amazon', 'aws', 'amazonaws', 'at-88-z'],
            'meta'      => ['meta platforms', 'facebook', 'fb-block'],
            'openai'    => ['openai', 'open ai'],
            'perplexity' => ['perplexity'],
            'yandex'    => ['yandex'],
            'cloudflare' => ['cloudflare'],
            'hetzner'   => ['hetzner'],
            'ovh'       => ['ovh'],
            'digitalocean' => ['digitalocean'],
        ];

        foreach ($known as $operator => $aliases) {
            foreach ($aliases as $alias) {
                if ($this->containsDomain($haystack, $alias)) {
                    return $operator;
                }
            }
        }

        return null;
    }

    /**
     * Входит ли домен в строку как отдельный домен (или поддомен).
     *
     * 'fb.com' находится в "domain@fb.com" и "abuse.fb.com", но не в
     * "notfb.com" — граница слева не буквенно-цифровая и не дефис.
     *
     * @param string $haystack
     * @param string $domain
     * @return bool
     */
    protected function containsDomain($haystack, $domain)
    {
        $offset = 0;
        $length = strlen($domain);

        while (($pos = strpos($haystack, $domain, $offset)) !== false) {
            $before = $pos > 0 ? $haystack[$pos - 1] : '';
            $after  = substr($haystack, $pos + $length, 1);

            $leftOk  = $before === '' || !preg_match('/[a-z0-9-]/', $before);
            // Справа домен не должен продолжаться буквой/дефисом,
            // но точка (поддомен) и конец строки — допустимы.
            $rightOk = $after === '' || !preg_match('/[a-z0-9-]/', $after);

            if ($leftOk && $rightOk) {
                return true;
            }

            $offset = $pos + 1;
        }

        return false;
    }

    /**
     * Обратное DNS-разрешение (gethostbyaddr с ограничением по времени).
     *
     * @param string $ip
     * @return string|null
     */
    public function reverseLookup($ip)
    {
        return $this->withTimeout(
            $this->dnsTimeout,
            function () use ($ip) {
                $hostname = @gethostbyaddr($ip);

                return is_string($hostname) && $hostname !== '' ? $hostname : null;
            }
        );
    }

    /**
     * Прямое DNS-разрешение имени (gethostbyname с ограничением по времени).
     *
     * @param string $hostname
     * @return string|null
     */
    public function forwardLookup($hostname)
    {
        return $this->withTimeout(
            $this->dnsTimeout,
            function () use ($hostname) {
                $resolved = @gethostbyname($hostname);

                return is_string($resolved) && $resolved !== '' && $resolved !== $hostname ? $resolved : null;
            }
        );
    }

    /**
     * Возвращает вывод whois по IP (null — недоступен/ошибка/таймаут).
     *
     * Запрос идёт напрямую по протоколу WHOIS (TCP/43) без внешнего
     * бинаря. Это принципиально: раньше использовался `whois` из PATH, и
     * в проде он отсутствовал — метод молча возвращал null, что давало
     * бесконечные BOT_WHOIS_EMPTY и полностью отключало второй этап
     * проверки. Наличие бинаря, его PATH, disable_functions и обёртки
     * хостинга больше не влияют на результат: нужен только исходящий
     * TCP/43, а он нужен и бинарю тоже.
     *
     * @param string $ip
     * @return string|null
     */
    public function whois($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }

        $server = $this->whoisServerFor($ip);
        $output = $this->queryWhois($server, $ip);

        if ($output === null) {
            return null;
        }

        // RIR отдаёт ссылку на нижестоящий registrar/ISP — идём по ней,
        // но только один раз: у владельца сети сведения точнее.
        $referral = $this->findWhoisReferral($output);

        if ($referral !== null && strcasecmp($referral, $server) !== 0) {
            $referred = $this->queryWhois($referral, $ip);

            if ($referred !== null && trim($referred) !== '') {
                return $output . "\n" . $referred;
            }
        }

        return $output;
    }

    /**
     * Определяет RIR, обслуживающий адрес.
     *
     * Достаточно указать ARIN: она отдаёт ссылку ReferralServer на
     * нужный RIR для адресов RIPE/APNIC/LACNIC/AFRINIC, а whois()
     * следует по этой ссылке. Промах на этом шаге не критичен — он лишь
     * добавляет один лишний запрос.
     *
     * @param string $ip
     * @return string
     */
    protected function whoisServerFor($ip)
    {
        return 'whois.arin.net';
    }

    /**
     * Один запрос по WHOIS-протоколу.
     *
     * @param string $server
     * @param string $query
     * @return string|null
     */
    protected function queryWhois($server, $query)
    {
        $errno  = 0;
        $errstr = '';
        $socket = @fsockopen($server, 43, $errno, $errstr, (float) $this->whoisTimeout);

        if (!is_resource($socket)) {
            return null;
        }

        stream_set_timeout($socket, $this->whoisTimeout);
        fwrite($socket, $query . "\r\n");

        $output = '';

        while (!feof($socket)) {
            $chunk = fread($socket, 8192);

            if ($chunk === false) {
                break;
            }

            $output .= $chunk;

            $info = stream_get_meta_data($socket);

            if (!empty($info['timed_out'])) {
                break;
            }
        }

        fclose($socket);

        return $output === '' ? null : $output;
    }

    /**
     * Ищет в ответе RIR ссылку на нижестоящий whois-сервер.
     *
     * @param string $output
     * @return string|null
     */
    protected function findWhoisReferral($output)
    {
        if (preg_match('/^(?:ReferralServer|whois):\s*whois:\/\/([a-z0-9.\-]+)/im', $output, $m)) {
            return strtolower($m[1]);
        }

        // RIPE/APNIC сообщают о переходе отдельной строкой.
        if (preg_match('/^(?:ReferralServer|refer):\s*([a-z0-9.\-]+)/im', $output, $m)) {
            return strtolower($m[1]);
        }

        return null;
    }

    /**
     * Извлекает из вывода whois значения полей с доменной информацией.
     *
     * Поле распознаётся по началу строки: так «organization:» в
     * комментарии не выдаст себя за поле. Комментарии whois (% ... , # ...)
     * пропускаются.
     *
     * @param string $output
     * @return string[] Значения полей в нижнем регистре
     */
    public function extractDomainLines($output)
    {
        $values = [];

        $split = preg_split('/\r\n|\r|\n/', $output);
        if ($split === false) {
            return [];
        }

        foreach ($split as $line) {
            $low = strtolower(trim($line));

            if ($low === '' || $low[0] === '%' || $low[0] === '#') {
                continue;
            }

            foreach ($this->whoisDomainFields as $field) {
                $length = strlen($field);

                if (strncmp($low, $field, $length) !== 0) {
                    continue;
                }

                $value = trim(substr($low, $length));

                if ($value !== '') {
                    $values[] = $value;
                }

                break;
            }
        }

        return $values;
    }

    /**
     * Выполняет callback с ограничением по времени.
     *
     * set_time_limit() не прерывает блокирующие DNS-вызовы, но исключает
     * ситуацию, когда guard исчерпает лимит всего запроса. Если PHP в
     * безопасном режиме и лимит не сбрасывается, вызов просто продолжается.
     *
     * @param int      $seconds
     * @param callable $callback
     * @return mixed
     */
    protected function withTimeout($seconds, callable $callback)
    {
        $previous = (int) ini_get('max_execution_time');
        @set_time_limit($seconds);

        try {
            return $callback();
        } finally {
            @set_time_limit($previous);
        }
    }
}
