<?php
/**
 * Диагностика рассинхрона: путь HTML-файла блокировки vs URI в rewrite.
 *
 * Запуск: php tests/manual/probe-blockuri.php
 *
 * Проверяем 4 ситуации и печатаем, куда реально пишется файл и на какой URI
 * его отправляет сгенерированный rewrite. Если они не согласованы — получим
 * 404 на странице блокировки.
 */

namespace yii\console {
    class Controller
    {
        public $color = false;
        public function __construct($id = null, $module = null, array $config = []) {}
        public function stdout($s) { echo $s; }
        public function stderr($s) { echo $s; }
    }
    class ExitCode { const OK = 0; }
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

    class SmokeSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    function build(array $overrides, $webroot, $withAlias)
    {
        if ($withAlias) {
            \Yii::$aliases['@webroot'] = $webroot;
        } else {
            unset(\Yii::$aliases['@webroot']);
        }

        $settings = new SmokeSettings(array_merge($GLOBALS['defaults'], $overrides));
        $builder  = new NginxConfigBuilder($settings);
        $opts     = $builder->options();

        return [$opts, $builder];
    }

    function show($title, array $overrides, $webroot, $withAlias)
    {
        list($opts, $builder) = build($overrides, $webroot, $withAlias);

        $loc = $builder->locationConfig();

        preg_match('/rewrite \^ (\S+) break;/', $loc, $m);
        $uri = isset($m[1]) ? $m[1] : '(нет rewrite)';

        echo "=== $title ===\n";
        echo "  @webroot            : " . ($withAlias ? $webroot : '(НЕ УСТАНОВЛЕН)') . "\n";
        echo "  geoblock_sync_conf  : " . $opts['confPath'] . "\n";
        echo "  blockHtmlPath (куда пишем файл) : " . $opts['blockHtmlPath'] . "\n";
        echo "  blockHtmlUri  (что в rewrite)   : " . $opts['blockHtmlUri'] . "\n";
        echo "  rewrite в конфиге               : " . $uri . "\n";

        // Главное: URI привязан к файлу директивой alias, поэтому root сайта
        // на отдачу страницы не влияет.
        $aliasOk = strpos($loc, 'location = ' . $opts['blockHtmlUri'] . ' {') !== false
            && strpos($loc, 'alias "' . $opts['blockHtmlPath'] . '";') !== false;

        echo "  привязка URI->файл (alias)      : " . ($aliasOk ? 'ЕСТЬ' : 'ОТСУТСТВУЕТ') . "\n";

        // Задвоение каталога webguard/webguard — прежний дефект CLI-ветки.
        $doubled = strpos($opts['blockHtmlPath'], '/webguard/webguard/') !== false;
        echo "  задвоение webguard/webguard     : " . ($doubled ? 'ЕСТЬ (дефект!)' : 'нет') . "\n";
        echo "\n";

        return [$aliasOk, $doubled, $opts];
    }

    $site = '/var/www/vhosts/test.room/www/new.4mma.ru';
    $wr   = $site . '/frontend/web';

    $cases = [
        // 1. CLI (cron): @webroot не определён — как в console/config/main.php.
        ['CLI: @webroot не установлен', [], $wr, false],
        // 2. CLI, но webroot задан явно в params-local.php.
        ['CLI + webroot задан явно', ['webroot' => $wr], $wr, false],
        // 3. Web-запрос / админка: @webroot есть.
        ['WEB: синхронизация из админки', [], $wr, true],
        // 4. confPath внутри веб-корня (тот самый «webguard не в корне»).
        [
            'confPath внутри webroot',
            ['geoblock_sync_conf_path' => $wr . '/config/webguard-blocked.auto.conf'],
            $wr,
            true,
        ],
    ];

    $fails = 0;

    foreach ($cases as $case) {
        list($title, $overrides, $webroot, $withAlias) = $case;
        list($aliasOk, $doubled) = show($title, $overrides, $webroot, $withAlias);

        if (!$aliasOk) {
            $fails++;
            echo "FAIL: нет привязки URI->файл (alias)\n\n";
        }
        if ($doubled) {
            $fails++;
            echo "FAIL: путь содержит задвоенный каталог webguard/webguard\n\n";
        }
    }

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
