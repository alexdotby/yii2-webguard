<?php
/**
 * Проверка: не переезжает ли файл страницы блокировки при разных webroot.
 *
 * Запуск: php tests/manual/probe-live-case.php
 *
 * Разбор боевого случая (Plesk, new.4mma.ru):
 *   confPath = <site>/frontend/config/webguard/webguard-blocked.auto.conf
 *   файл     = <site>/frontend/config/webguard/webguard-blocked.html
 *   URI      = /webguard-blocked.html      ← ПЛОСКИЙ
 *
 * Плоский URI означает, что в прежнем коде сработала ветка isInside с
 * relative === '/', то есть webroot указывает РОВНО на каталог conf-файла.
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

    class LiveSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';
    $site     = '/var/www/vhosts/test.room/www/new.4mma.ru';

    $confPath = $site . '/frontend/config/webguard/webguard-blocked.auto.conf';
    // Каким был файл ДО правок (подтверждено логом владельца):
    $expected = $site . '/frontend/config/webguard/webguard-blocked.html';

    $webroots = [
        'как в бою: webroot = каталог conf-файла' => dirname($confPath),
        'webroot = frontend/config'             => $site . '/frontend/config',
        'webroot = frontend/web (document root)' => $site . '/frontend/web',
        'webroot пуст'                          => '',
    ];

    $fails = 0;

    foreach ($webroots as $title => $webroot) {
        unset(\Yii::$aliases['@webroot']); // CLI

        $settings = new LiveSettings(array_merge($defaults, [
            'webroot'                 => $webroot,
            'geoblock_sync_conf_path' => $confPath,
            'geoblock_sync_server'    => 1,
            'geoblock_enabled'        => 1,
        ]));
        $builder = new NginxConfigBuilder($settings);
        $opts    = $builder->options();

        $ok = $opts['blockHtmlPath'] === $opts['blockHtmlRoot'] . $opts['blockHtmlUri'];

        echo "=== $title ===\n";
        echo "  файл : " . $opts['blockHtmlPath'] . "\n";
        echo "  root : " . $opts['blockHtmlRoot'] . "\n";
        echo "  URI  : " . $opts['blockHtmlUri'] . "\n";
        echo "  инвариант path = root + uri : " . ($ok ? 'да' : 'НЕТ') . "\n";

        if (!$ok) {
            $fails++;
        }

        // Для боевого случая файл не должен переезжать.
        if ($webroot === dirname($confPath)) {
            $same = $opts['blockHtmlPath'] === $expected;
            echo "  файл остался на месте        : " . ($same ? 'да' : 'НЕТ — ПЕРЕЕХАЛ!') . "\n";
            if (!$same) {
                $fails++;
            }
        }

        echo "\n";
    }

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
