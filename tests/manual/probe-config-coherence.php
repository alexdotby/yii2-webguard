<?php
/**
 * Связность сгенерированных конфигов: каждая переменная $webguard_*,
 * используемая в location-конфиге, должна ОПРЕДЕЛЯТЬСЯ в maps-конфиге.
 *
 * Запуск: php tests/manual/probe-config-coherence.php
 *
 * Зачем: nginx падает на старте с «unknown "webguard_..." variable», если
 * location ссылается на переменную, которой не создал ни один map/geo/set.
 * Особенно важно теперь, когда map гео-блокировки не генерируется при
 * geoblock_enabled = 0 — ссылка на $webguard_geo_block обязана исчезнуть
 * вместе с ним.
 */

namespace yii\console {
    class Controller
    {
        public $color = false;
        public function __construct($id = null, $module = null, array $config = []) {}
        public function stdout($s) { echo $s; }
    }
}

namespace yii\helpers {
    class Console
    {
        const FG_YELLOW = ''; const FG_GREEN = ''; const FG_RED = ''; const FG_GREY = '';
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

    use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
    use alexdotby\webguard\Service\Settings;

    class CoherenceSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    /**
     * Переменные, которые nginx определяет сам или задаёт наш set.
     * Встроенные перечислены, чтобы не считать их «неизвестными».
     */
    $builtin = [
        'uri', 'request_uri', 'args', 'arg_', 'cookie_', 'remote_addr', 'http_',
        'host', 'scheme', 'server_name', 'request_method', 'document_uri',
    ];

    function generate(array $override)
    {
        $settings = new CoherenceSettings(array_merge($GLOBALS['defaults'], [
            'geoblock_sync_server'     => 1,
            'geoblock_sync_log_blocks' => 0,
        ], $override));

        $builder = new NginxConfigBuilder($settings);

        return [$builder->mapsConfig(), $builder->locationConfig()];
    }

    /**
     * Определена ли переменная в maps.
     *
     * Синтаксис различается:
     *   map <источник> $var { ... }
     *   geo $var { ... }
     */
    function definedInMaps($var, $maps)
    {
        $q = preg_quote($var, '/');

        if (preg_match('/^map\s+\S+\s+\$' . $q . '\s*\{/m', $maps)) {
            return true;
        }

        // У geo переменная идёт сразу после директивы.
        if (preg_match('/^geo\s+\$' . $q . '\s*\{/m', $maps)) {
            return true;
        }

        return false;
    }

    /** Переменные $webguard_*, на которые ссылается конфиг. */
    function referencedVars($conf)
    {
        preg_match_all('/\$webguard_[a-z0-9_]+/i', $conf, $m);

        return array_values(array_unique($m[0]));
    }

    $fails = 0;

    $cases = [
        'всё включено' => [
            'geoblock_enabled' => 1, 'whitelist_enabled' => 1, 'blacklist_enabled' => 1,
            'geoblock_mode' => 'whitelist', 'geoblock_countries' => 'RU',
            'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.5',
            'bl_ip_enabled' => 1, 'bl_ip_list' => '198.51.100.0/24',
            'wl_ref_enabled' => 1, 'wl_ref_domains' => 'yandex.ru',
            'wl_url_enabled' => 1, 'wl_url_list' => '/a',
            'bl_url_enabled' => 1, 'bl_url_list' => '/b',
            'captcha_enabled' => 1,
        ],
        'гео выключена' => [
            'geoblock_enabled' => 0, 'whitelist_enabled' => 1, 'blacklist_enabled' => 1,
            'geoblock_mode' => 'whitelist', 'geoblock_countries' => 'RU',
            'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.5',
        ],
        'белый выключен' => [
            'geoblock_enabled' => 1, 'whitelist_enabled' => 0, 'blacklist_enabled' => 1,
            'geoblock_countries' => 'RU', 'geoblock_mode' => 'blacklist',
            'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.5',
            'wl_ref_enabled' => 1, 'wl_ref_domains' => 'yandex.ru',
            'wl_url_enabled' => 1, 'wl_url_list' => '/a',
        ],
        'чёрный выключен' => [
            'geoblock_enabled' => 1, 'whitelist_enabled' => 1, 'blacklist_enabled' => 0,
            'geoblock_countries' => 'RU', 'geoblock_mode' => 'blacklist',
            'bl_ip_enabled' => 1, 'bl_ip_list' => '198.51.100.0/24',
            'bl_url_enabled' => 1, 'bl_url_list' => '/b',
        ],
        'всё выключено' => [
            'geoblock_enabled' => 0, 'whitelist_enabled' => 0, 'blacklist_enabled' => 0,
            'geoblock_countries' => 'RU', 'geoblock_mode' => 'blacklist',
            'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.5',
            'bl_ip_enabled' => 1, 'bl_ip_list' => '198.51.100.0/24',
        ],
    ];

    foreach ($cases as $title => $override) {
        list($maps, $loc) = generate($override);

        $referenced = referencedVars($loc . "\n" . $maps);
        $undefined  = [];

        foreach ($referenced as $var) {
            $name = ltrim($var, '$');

            // Переменные, которые создаёт наш собственный set — они «определены».
            $setInConf = strpos($loc, 'set $' . $name . ' ') !== false;
            $setInMaps = strpos($maps, 'set $' . $name . ' ') !== false;

            if ($setInConf || $setInMaps || definedInMaps($name, $maps)) {
                continue;
            }

            $undefined[] = $var;
        }

        echo "=== $title ===\n";
        echo "  переменных упомянуто: " . count($referenced) . "\n";

        if ($undefined === []) {
            echo "  все определены: да\n\n";
            continue;
        }

        echo "  НЕ ОПРЕДЕЛЕНЫ (" . count($undefined) . "): " . implode(', ', $undefined) . "\n";
        echo "  → nginx не запустится: unknown variable\n\n";
        $fails++;
    }

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
