<?php
/**
 * Проверка: читает ли PHP код страны из $_SERVER так же, как Joomla-оригинал.
 *
 * Запуск: php tests/manual/probe-context-country.php
 *
 * Боевой сценарий: GeoIP-заголовок выставлен вручную, в $_SERVER он ЕСТЬ,
 * ключ в настройках прописан, но dryRun-журнал пуст — значит страна в контекст
 * не попала.
 *
 * Joomla-оригинал читал $_SERVER[$countryHeaderKey] НАПРЯМУЮ
 * (advanced_webguard.php:226), поэтому там работал и `GEOIP_COUNTRY_CODE`
 * (fastcgi_param без префикса HTTP_). Проверяем, сохранилось ли это в порте.
 */

namespace yii\web {

    /**
     * Заглушка HeaderCollection, повторяющая поведение Yii2:
     * ключи приводятся к нижнему регистру, get() регистронезависим.
     */
    class HeaderCollectionStub
    {
        private $headers = [];

        public function add($name, $value)
        {
            $this->headers[strtolower($name)][] = $value;
        }

        public function get($name, $default = null)
        {
            $key = strtolower($name);

            return isset($this->headers[$key]) ? $this->headers[$key][0] : $default;
        }

        public function has($name)
        {
            return isset($this->headers[strtolower($name)]);
        }

        public function count()
        {
            return count($this->headers);
        }
    }

    /**
     * Заглушка yii\web\Request: заголовки строятся ТОЛЬКО из HTTP_*-переменных
     * $_SERVER — как это делает настоящий Yii2 (getallheaders() + HTTP_*).
     */
    class Request
    {
        public $headers;

        public function __construct()
        {
            $this->headers = new HeaderCollectionStub();

            foreach ($_SERVER as $name => $value) {
                if (strncmp($name, 'HTTP_', 5) === 0) {
                    $headerName = str_replace(
                        ' ',
                        '-',
                        ucwords(strtolower(str_replace('_', ' ', substr($name, 5))))
                    );
                    $this->headers->add($headerName, $value);
                }
            }
        }

        public function getUserIP() { return '203.0.113.10'; }
        public function getUserAgent() { return 'Mozilla/5.0'; }
        public function getReferrer() { return ''; }
        public function getUrl() { return '/catalog/item'; }
        public function getPathInfo() { return '/catalog/item'; }
        public function get($name, $default = null) { return $default; }
        public function getIsConsoleRequest() { return false; }
        public function getCookies() { return new CookieCollectionStub(); }
    }

    class CookieCollectionStub
    {
        public function getValue($name, $default = null) { return $default; }
    }
}

namespace {

    require __DIR__ . '/yii-stubs.php';

    spl_autoload_register(function ($class) {
        $prefix = 'alexdotby\\webguard\\';
        if (strpos($class, $prefix) !== 0) {
            return;
        }
        $rel  = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = dirname(__DIR__, 2) . '/src/' . $rel . '.php';
        if (is_file($file)) {
            require $file;
        }
    });

    use alexdotby\webguard\Factory\ContextFactory;
    use alexdotby\webguard\Service\Settings;

    class CtxSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    $fails = 0;

    /**
     * Прогон с заданными $_SERVER-переменными и ключом настройки.
     *
     * @return array{country: string, headerSeen: string}
     */
    function probe($serverVars, $headerKey)
    {
        // Чистим прошлые HTTP_*-переменные, чтобы прогоны не влияли друг на друга.
        foreach (array_keys($_SERVER) as $k) {
            if (strncmp($k, 'HTTP_', 5) === 0 || $k === 'GEOIP_COUNTRY_CODE'
                || $k === 'HTTP_GEOIP_COUNTRY_CODE') {
                unset($_SERVER[$k]);
            }
        }

        foreach ($serverVars as $k => $v) {
            $_SERVER[$k] = $v;
        }

        global $defaults;

        $settings = new CtxSettings(array_merge($defaults, ['geoblock_header_key' => $headerKey]));
        $request  = new \yii\web\Request();

        $ctx = ContextFactory::create($request, $settings);

        // Что вообще увидел бы Yii в заголовках.
        $seen = '';
        if ($request->headers->has('Geoip-Country-Code')) {
            $seen = 'Geoip-Country-Code=' . $request->headers->get('Geoip-Country-Code');
        } elseif ($request->headers->has('X-Geoip-Country-Code')) {
            $seen = 'X-Geoip-Country-Code=' . $request->headers->get('X-Geoip-Country-Code');
        } else {
            $seen = '(ничего)';
        }

        return ['country' => $ctx->getCountry(), 'headerSeen' => $seen];
    }

    echo "### 1. Ключ HTTP_GEOIP_COUNTRY_CODE, переменная с префиксом HTTP_\n\n";
    $r = probe(['HTTP_GEOIP_COUNTRY_CODE' => 'RU'], 'HTTP_GEOIP_COUNTRY_CODE');
    echo "  \$_SERVER['HTTP_GEOIP_COUNTRY_CODE'] = RU\n";
    echo "  заголовки, которые увидел Yii : " . $r['headerSeen'] . "\n";
    echo "  страна в контексте            : '" . $r['country'] . "'\n";
    if ($r['country'] !== 'RU') {
        $fails++;
        echo "  FAIL: страна не определена\n";
    }
    echo "\n";

    echo "### 2. Ключ GEOIP_COUNTRY_CODE, переменная БЕЗ префикса (fastcgi_param)\n\n";
    $r = probe(['GEOIP_COUNTRY_CODE' => 'RU'], 'GEOIP_COUNTRY_CODE');
    echo "  \$_SERVER['GEOIP_COUNTRY_CODE'] = RU\n";
    echo "  заголовки, которые увидел Yii : " . $r['headerSeen'] . "\n";
    echo "  страна в контексте            : '" . $r['country'] . "'\n";
    if ($r['country'] !== 'RU') {
        $fails++;
        echo "  FAIL: Joomla-оригинал читал \$_SERVER напрямую и нашёл бы 'RU',\n";
        echo "        а порт смотрит только HTTP-заголовки → страна пустая\n";
    }
    echo "\n";

    echo "### 3. Ключ X-Geoip-Country-Code, переменная без HTTP_ (nginx geoip2)\n\n";
    $r = probe(['GEOIP_COUNTRY_CODE' => 'CN'], 'X-Geoip-Country-Code');
    echo "  \$_SERVER['GEOIP_COUNTRY_CODE'] = CN, ключ настройки X-Geoip-Country-Code\n";
    echo "  страна в контексте            : '" . $r['country'] . "'\n";
    echo "  (тут совпадения и не ждём: имена разные)\n\n";

    echo "### 4. Реальный HTTP-заголовок X-Geoip-Country-Code\n\n";
    $r = probe(['HTTP_X_GEOIP_COUNTRY_CODE' => 'CN'], 'X-Geoip-Country-Code');
    echo "  \$_SERVER['HTTP_X_GEOIP_COUNTRY_CODE'] = CN\n";
    echo "  страна в контексте            : '" . $r['country'] . "'\n";
    if ($r['country'] !== 'CN') {
        $fails++;
        echo "  FAIL: настоящий HTTP-заголовок не распознан\n";
    }
    echo "\n";

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
