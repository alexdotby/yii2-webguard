<?php
/**
 * Генерирует конфиги nginx по БОЕВЫМ настройкам владельца (для стенда).
 *
 * Запуск:
 *   php tests/manual/_gen-user-conf.php <outDir> <geoipVar> <htmlRoot> <logPath>
 *
 * geoipVar подменяет $geoip2_data_country_code: модуля GeoIP2 на стенде нет,
 * поэтому страна приходит заголовком X-Geo-Country. Это ровно та настройка
 * geoip_var, которая есть в пакете, — структура конфига не меняется.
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

    class GenSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    $outDir  = isset($argv[1]) ? $argv[1] : __DIR__ . '/out/nginx-real';
    $geoip   = isset($argv[2]) ? $argv[2] : '$geoip2_data_country_code';
    $html    = isset($argv[3]) ? $argv[3] : '';
    $logPath = isset($argv[4]) ? $argv[4] : '';
    $blockPage = isset($argv[5]) ? (bool) (int) $argv[5] : true;

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    // Боевые настройки владельца из params-local.php.
    $overrides = [
        'geoblock_enabled'        => 1,
        'geoblock_mode'           => 'whitelist',
        'geoblock_preset'         => 'cis_border',
        'geoblock_countries'      => '',
        'geoblock_header_key'     => 'HTTP_X_GEO_COUNTRY',
        'geoblock_missing_action' => 'allow',

        'whitelist_enabled' => 1,
        'wl_utm_enabled'    => 1,
        'wl_ip_enabled'     => 0,
        'wl_ip_list'        => '48.102.3.40',
        'wl_ref_enabled'    => 1,
        'wl_ref_domains'    => "ya.ru\nyandex\ngoogle\nbing\nmail.ru\nvk.com",

        'captcha_enabled'    => 1,
        'captcha_server_key' => 'ysc2_test_server_key_value',
        'captcha_client_key' => 'ysc1_test_client_key_value',

        'botdetect_enabled' => 0,

        'logger_enabled'  => 1,
        'logger_log_info' => 1,

        'geoblock_sync_server'          => 1,
        'geoblock_sync_log_blocks'      => 1,
        'geoblock_sync_log_skip_static' => 1,
        'geoip_var'                     => $geoip,
    ];

    if ($html !== '') {
        $overrides['webroot'] = $html;
    }
    if ($logPath !== '') {
        $overrides['geoblock_sync_log_path'] = $logPath;
    }

    $settings = new GenSettings(array_merge($defaults, $overrides));
    $builder  = new NginxConfigBuilder($settings);

    // geoipVar — публичное свойство генератора (не настройка): на стенде
    // модуля GeoIP2 нет, поэтому переменную подменяем на заголовок.
    $builder->geoipVar = $geoip;

    if (!is_dir($outDir)) {
        @mkdir($outDir, 0777, true);
    }

    file_put_contents($outDir . '/maps.conf', $builder->mapsConfig());
    file_put_contents($outDir . '/location.conf', $builder->locationConfig());

    fwrite(STDERR, "maps: $outDir/maps.conf\n");
    fwrite(STDERR, "location: $outDir/location.conf\n");
    fwrite(STDERR, "logPath: " . $settings->string('geoblock_sync_log_path', '') . "\n");
    fwrite(STDERR, "webroot: " . $settings->string('webroot', '') . "\n");
}
