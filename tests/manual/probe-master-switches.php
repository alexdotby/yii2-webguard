<?php
/**
 * Проверка: учитывает ли генератор nginx ГЛАВНЫЕ выключатели разделов.
 *
 * Запуск: php tests/manual/probe-master-switches.php
 *
 * В PHP-конвейере три главных выключателя:
 *   geoblock_enabled   — весь раздел гео-блокировки
 *   whitelist_enabled  — весь белый список (UTM/IP/Referrer/URL)
 *   blacklist_enabled  — весь чёрный список (IP/URL)
 *
 * Гипотеза: генератор nginx их не читает, поэтому nginx и PHP расходятся.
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

    class SwitchSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    function generate(array $override)
    {
        $settings = new SwitchSettings(array_merge($GLOBALS['defaults'], [
            'geoblock_sync_server'     => 1,
            'geoblock_sync_log_blocks' => 0,
        ], $override));

        $builder = new NginxConfigBuilder($settings);

        return [$builder->options(), $builder->mapsConfig(), $builder->locationConfig()];
    }

    $fails = 0;

    // ---------------------------------------------------------------
    // 1. geoblock_enabled — управляет гео-блокировкой.
    // ---------------------------------------------------------------
    echo "### 1. geoblock_enabled (гео-блокировка)\n\n";

    $on  = generate(['geoblock_enabled' => 1, 'geoblock_mode' => 'whitelist', 'geoblock_countries' => 'RU']);
    $off = generate(['geoblock_enabled' => 0, 'geoblock_mode' => 'whitelist', 'geoblock_countries' => 'RU']);

    $onBlocks  = strpos($on[2],  'if ($webguard_geo_block = 1)') !== false
              && strpos($on[1],  'default 1;') !== false;
    $offBlocks = strpos($off[2], 'if ($webguard_geo_block = 1)') !== false
              && strpos($off[1], 'default 1;') !== false;

    echo "  geoblock_enabled=1 → nginx блокирует по гео : " . ($onBlocks ? 'ДА' : 'нет') . "\n";
    echo "  geoblock_enabled=0 → nginx блокирует по гео : " . ($offBlocks ? 'ДА' : 'нет') . "\n";

    if (!$onBlocks) { $fails++; echo "FAIL: при включённой гео-блокировке nginx её не применяет\n"; }
    if ($offBlocks) { $fails++; echo "FAIL: при geoblock_enabled = 0 nginx ВСЁ РАВНО блокирует по гео\n"; }
    echo "\n";

    // ---------------------------------------------------------------
    // 2. whitelist_enabled — управляет белым списком.
    // ---------------------------------------------------------------
    echo "### 2. whitelist_enabled (белый список)\n\n";

    $on  = generate(['whitelist_enabled' => 1, 'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.5']);
    $off = generate(['whitelist_enabled' => 0, 'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.5']);

    $onWl  = strpos($on[2],  '$webguard_ip_whitelist') !== false;
    $offWl = strpos($off[2], '$webguard_ip_whitelist') !== false;

    echo "  whitelist_enabled=1 → nginx пропускает по IP : " . ($onWl ? 'ДА' : 'нет') . "\n";
    echo "  whitelist_enabled=0 → nginx пропускает по IP : " . ($offWl ? 'ДА' : 'нет') . "\n";

    if (!$onWl)  { $fails++; echo "FAIL: при включённом белом списке nginx его не применяет\n"; }
    if ($offWl)  { $fails++; echo "FAIL: при whitelist_enabled = 0 nginx ВСЁ РАВНО пропускает по белому списку\n"; }
    echo "\n";

    // ---------------------------------------------------------------
    // 3. blacklist_enabled — управляет чёрным списком.
    // ---------------------------------------------------------------
    echo "### 3. blacklist_enabled (чёрный список)\n\n";

    $on  = generate(['blacklist_enabled' => 1, 'bl_ip_enabled' => 1, 'bl_ip_list' => '198.51.100.0/24']);
    $off = generate(['blacklist_enabled' => 0, 'bl_ip_enabled' => 1, 'bl_ip_list' => '198.51.100.0/24']);

    $onBl  = strpos($on[2],  '$webguard_ip_blacklist') !== false;
    $offBl = strpos($off[2], '$webguard_ip_blacklist') !== false;

    echo "  blacklist_enabled=1 → nginx блокирует по IP : " . ($onBl ? 'ДА' : 'нет') . "\n";
    echo "  blacklist_enabled=0 → nginx блокирует по IP : " . ($offBl ? 'ДА' : 'нет') . "\n";

    if (!$onBl)  { $fails++; echo "FAIL: при включённом чёрном списке nginx его не применяет\n"; }
    if ($offBl)  { $fails++; echo "FAIL: при blacklist_enabled = 0 nginx ВСЁ РАВНО блокирует по чёрному списку\n"; }
    echo "\n";

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
