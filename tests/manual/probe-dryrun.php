<?php
/**
 * Проверка режима dryRun: что он делает и чего НЕ делает.
 *
 * Запуск: php tests/manual/probe-dryrun.php
 *
 * Разбираются оба симптома из эксплуатации:
 *   1. при dryRun: true всё равно создаются конфиги nginx;
 *   2. в журнал ничего не пишется.
 *
 * Проба вызывает НАСТОЯЩИЕ методы (Webguard::dryRunPass, WhitelistGuard::check),
 * а не их копии: копия проверяла бы сама себя и не заметила бы исправлений.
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

    use alexdotby\webguard\Dto\RequestContext;
    use alexdotby\webguard\Guard\BlacklistGuard;
    use alexdotby\webguard\Guard\WhitelistGuard;
    use alexdotby\webguard\Service\Blocker;
    use alexdotby\webguard\Service\BypassCookie;
    use alexdotby\webguard\Service\Logger;
    use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
    use alexdotby\webguard\Service\Nginx\NginxSync;
    use alexdotby\webguard\Service\Settings;

    class DrySettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    /** Blocker, фиксирующий блокировку вместо завершения запроса. */
    class RecordingBlocker extends Blocker
    {
        public $blocked = [];

        public function __construct() {}

        public function block($event, $template = null)
        {
            $this->blocked[] = $event;

            throw new \RuntimeException('BLOCK:' . $event);
        }
    }

    class RecordingLogger extends Logger
    {
        public $events = [];

        public function event($event, $message, array $data = [], $force = false)
        {
            $this->events[] = $event;
        }
    }

    /** Кука-заглушка: фиксирует установку, не трогая Yii::$app->getResponse(). */
    class RecordingCookie extends BypassCookie
    {
        public $setCount = 0;

        public function set()
        {
            $this->setCount++;
        }
    }

    /**
     * Даёт доступ к protected Webguard::dryRunPass через рефлексию.
     *
     * Сам Webguard целиком не инстанцируем: его bootstrap тянет приложение.
     * Рефлексия по методу позволяет вызвать ровно ту логику, что в бою.
     */
    class DryRunProbe
    {
        private $webguard;

        public function __construct(Settings $settings, WhitelistGuard $whitelist, BlacklistGuard $blacklist)
        {
            // Webguard реализует BootstrapInterface и Component; чтобы создать
            // объект, нужен минимальный Yii. В стабах он уже есть.
            $this->webguard = new \alexdotby\webguard\Webguard();
            $this->webguard->dryRun = true;
        }

        /**
         * @param Logger $logger
         */
        public function run($ctx, Settings $settings, Logger $logger, WhitelistGuard $whitelist, BlacklistGuard $blacklist)
        {
            $m = new \ReflectionMethod($this->webguard, 'dryRunPass');
            $m->setAccessible(true);
            $m->invoke($this->webguard, $ctx, $settings, $logger, $whitelist, $blacklist);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    $fails = 0;

    function makeSettings(array $override)
    {
        global $defaults;

        return new DrySettings(array_merge($defaults, $override));
    }

    /**
     * Прогоняет НАСТОЯЩИЙ dryRunPass.
     *
     * @return array{events: string[], cookieSet: int}
     */
    function runDryRunPass(Settings $settings, RequestContext $ctx)
    {
        $blocker = new RecordingBlocker();
        $cookie  = new RecordingCookie();
        $cookie->configureFrom($settings);
        $logger  = new RecordingLogger();
        $logger->configureFrom($settings, $ctx);

        $whitelist = new WhitelistGuard($settings, $logger, $blocker, $cookie);
        $blacklist = new BlacklistGuard($settings, $logger, $blocker);

        $probe = new DryRunProbe($settings, $whitelist, $blacklist);
        $probe->run($ctx, $settings, $logger, $whitelist, $blacklist);

        return ['events' => $logger->events, 'cookieSet' => $cookie->setCount];
    }

    // ===============================================================
    // A. dryRun не управляет генерацией конфигов nginx.
    // ===============================================================
    echo "### A. Знает ли синхронизация про dryRun\n\n";

    foreach ([
        'Webguard.php' => '/src/Webguard.php',
        'NginxSync.php' => '/src/Service/Nginx/NginxSync.php',
        'NginxConfigBuilder.php' => '/src/Service/Nginx/NginxConfigBuilder.php',
        'SettingsController.php (админка)' => '/src/Module/Controller/SettingsController.php',
    ] as $label => $rel) {
        $src   = file_get_contents(dirname(__DIR__, 2) . $rel);
        $knows = strpos($src, 'dryRun') !== false;
        echo "  " . str_pad($label, 34) . ": " . ($knows ? 'знает' : 'НЕ знает') . "\n";
    }

    $syncSrc = file_get_contents(dirname(__DIR__, 2) . '/src/Service/Nginx/NginxSync.php');
    if (strpos($syncSrc, 'dryRun') === false) {
        echo "  → запись конфигов dryRun не проверяет: гейт только geoblock_sync_server\n";
    } else {
        $fails++;
        echo "FAIL: ожидалось, что синхронизация не знает про dryRun\n";
    }
    echo "\n";

    // ===============================================================
    // B. nginx обслуживает блокировку без PHP.
    // ===============================================================
    echo "### B. Обслуживает ли nginx страницу блокировки без PHP\n\n";

    $tmpDir = sys_get_temp_dir() . '/wg-dry-' . substr(md5((string) mt_rand()), 0, 6);
    @mkdir($tmpDir, 0777, true);

    $syncSettings = makeSettings([
        'geoblock_sync_server'     => 1,
        'geoblock_enabled'         => 1,
        'geoblock_mode'            => 'whitelist',
        'geoblock_countries'       => 'RU',
        'geoblock_sync_log_blocks' => 1,
        'geoblock_sync_maps_path'  => $tmpDir . '/maps.conf',
        'geoblock_sync_conf_path'  => $tmpDir . '/blocked.conf',
        'geoblock_sync_log_path'   => $tmpDir . '/block.log',
    ]);

    $syncLogger  = new RecordingLogger();
    $syncLogger->configureFrom($syncSettings);
    $syncBuilder = new NginxConfigBuilder($syncSettings);
    $sync        = new NginxSync($syncSettings, $syncLogger, $syncBuilder);

    $sync->syncFiles();

    $conf = @file_get_contents($tmpDir . '/blocked.conf');
    $maps = @file_get_contents($tmpDir . '/maps.conf');

    echo "  конфиги записаны                        : " . (($conf !== false && $maps !== false) ? 'да' : 'нет') . "\n";

    $hasRewrite = $conf !== false && strpos($conf, 'rewrite ^ ') !== false;
    $hasProxy   = $conf !== false
        && (strpos($conf, 'proxy_pass') !== false || strpos($conf, 'fastcgi_pass') !== false);

    echo "  блокировка через rewrite на статику      : " . ($hasRewrite ? 'да' : 'нет') . "\n";
    echo "  есть proxy_pass/fastcgi_pass (запуск PHP): " . ($hasProxy ? 'да' : 'НЕТ') . "\n";

    if (!$hasRewrite) {
        $fails++;
        echo "FAIL: ожидался rewrite на страницу блокировки\n";
    }
    if ($hasProxy) {
        $fails++;
        echo "FAIL: в конфиге не должно быть proxy_pass — статика отдаётся напрямую\n";
    }

    echo "  → nginx отдаёт HTML сам, PHP не запускается: Webguard::guard()\n";
    echo "    и журнал БД в таком запросе не участвуют вообще\n\n";

    // ===============================================================
    // C. dryRunPass НЕ теряет причину блокировки.
    // ===============================================================
    echo "### C. Теряет ли dryRunPass причину (URL-чёрный список + UTM)\n\n";

    $settingsC = makeSettings([
        'blacklist_enabled' => 1,
        'bl_url_enabled'    => 1,
        'bl_url_list'       => '/wp-login.php',
        'whitelist_enabled' => 1,
        'wl_utm_enabled'    => 1,
        'wl_utm_mode'       => 'any',
        'geoblock_enabled'  => 0,
    ]);

    // Запрос и в чёрном списке URL, и с UTM: реальный конвейер блокирует.
    $ctxC = new RequestContext(
        '203.0.113.10',
        'Mozilla/5.0',
        '',
        '/wp-login.php?utm_source=yandex',
        'RU',
        '',
        ['utm_source' => 'yandex']
    );

    // Проверяем, что реальный конвейер действительно заблокировал бы.
    $probeBlocker = new RecordingBlocker();
    $probeCookie  = new RecordingCookie();
    $probeLogger  = new RecordingLogger();
    $probeWl      = new WhitelistGuard($settingsC, $probeLogger, $probeBlocker, $probeCookie);
    $probeBl      = new BlacklistGuard($settingsC, $probeLogger, $probeBlocker);

    $realBlocked = null;
    try {
        if (!$probeWl->matchesUrl($ctxC)) {
            $probeBl->checkUrl($ctxC);
        }
    } catch (\RuntimeException $e) {
        $realBlocked = $e->getMessage();
    }

    echo "  реальный конвейер заблокировал бы        : "
        . ($realBlocked !== null ? $realBlocked : 'нет') . "\n";

    $resC = runDryRunPass($settingsC, $ctxC);
    echo "  события от настоящего dryRunPass         : "
        . ($resC['events'] === [] ? '(пусто)' : implode(', ', $resC['events'])) . "\n";

    if ($realBlocked !== null && $resC['events'] === []) {
        $fails++;
        echo "FAIL: dryRunPass не зафиксировал причину, хотя конвейер "
            . "заблокировал бы запрос ($realBlocked)\n";
    } elseif ($realBlocked !== null) {
        echo "  → причина зафиксирована, потери нет\n";
    }
    echo "\n";

    // ===============================================================
    // D. dry-run не оставляет побочных эффектов.
    // ===============================================================
    echo "### D. Есть ли у dry-run побочные эффекты (посетитель с UTM)\n\n";

    $settingsD = makeSettings([
        'whitelist_enabled' => 1,
        'wl_utm_enabled'    => 1,
        'wl_utm_mode'       => 'any',
        'whitelist_log'     => 1,
        'logger_enabled'    => 1,
        'blacklist_enabled' => 0,
        'geoblock_enabled'  => 0,
    ]);

    $ctxD = new RequestContext(
        '203.0.113.10',
        'Mozilla/5.0',
        '',
        '/catalog/item?utm_source=yandex',
        'RU',
        '',
        ['utm_source' => 'yandex']
    );

    $resD = runDryRunPass($settingsD, $ctxD);

    echo "  кука _bypass выставлена (шт.)            : " . $resD['cookieSet'] . "\n";
    echo "  событий в журнал                         : " . count($resD['events'])
        . ($resD['events'] !== [] ? ' (' . implode(', ', $resD['events']) . ')' : '') . "\n";

    if ($resD['cookieSet'] > 0) {
        $fails++;
        echo "FAIL: dry-run выставил куку _bypass — посетитель обойдёт блокировку\n";
    }
    if ($resD['events'] !== []) {
        $fails++;
        echo "FAIL: dry-run записал чужие события в журнал: "
            . implode(', ', $resD['events']) . "\n";
    }
    if ($resD['cookieSet'] === 0 && $resD['events'] === []) {
        echo "  → побочных эффектов нет\n";
    }
    echo "\n";

    // ===============================================================
    // E. Выключенные правила: событие не пишется — это ожидаемо.
    // ===============================================================
    echo "### E. Пишет ли dry-run событие, когда правил нет\n\n";

    $settingsE = makeSettings([
        'geoblock_enabled'  => 0,
        'whitelist_enabled' => 0,
        'blacklist_enabled' => 0,
    ]);

    $ctxE = new RequestContext('203.0.113.10', 'Mozilla/5.0', '', '/', 'RU', '', []);
    $resE = runDryRunPass($settingsE, $ctxE);

    echo "  событий при выключенных правилах         : " . count($resE['events']) . "\n";
    echo "  → пустой журнал здесь ожидаем: событие пишется только при\n";
    echo "    сработавшем правиле (см. docblock Webguard::\$dryRun)\n\n";

    // ===============================================================
    // F. Настоящий white-list пропуск без dryRun ставит куку (регресс-контроль).
    // ===============================================================
    echo "### F. Обычный (не dry) прогон по-прежнему ставит куку\n\n";

    $blockerF = new RecordingBlocker();
    $cookieF  = new RecordingCookie();
    $cookieF->configureFrom($settingsD);
    $loggerF  = new RecordingLogger();
    $loggerF->configureFrom($settingsD, $ctxD);

    $wlF = new WhitelistGuard($settingsD, $loggerF, $blockerF, $cookieF);
    $passedF = $wlF->check($ctxD);

    echo "  whitelist->check() пропустил             : " . ($passedF ? 'да' : 'нет') . "\n";
    echo "  кука _bypass выставлена (шт.)            : " . $cookieF->setCount . "\n";
    echo "  событий WHITELIST_*                      : " . count($loggerF->events) . "\n";

    if (!$passedF || $cookieF->setCount !== 1) {
        $fails++;
        echo "FAIL: обычный прогон должен пропустить запрос и поставить куку\n";
    } else {
        echo "  → поведение не изменилось: сухой режим не сломал обычный\n";
    }
    echo "\n";

    foreach (['maps.conf', 'blocked.conf', 'block.log'] as $f) {
        @unlink($tmpDir . '/' . $f);
    }
    @rmdir($tmpDir);

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
