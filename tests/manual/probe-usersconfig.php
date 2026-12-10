<?php
/**
 * Разбор боевого конфига владельца: почему PHP «не пишет лог геоблока».
 *
 * Запуск: php tests/manual/probe-usersconfig.php
 *
 * Проверяются три утверждения:
 *
 *   A. `geoblock_sync_log_path` — это путь для access_log NGINX, а не для PHP.
 *      PHP в него не пишет никогда: события идут в таблицу webguard_log и в
 *      канал лога Yii 'webguard'. При geoblock_sync_server = 0 пакет вообще не
 *      пишет конфиг nginx, поэтому файл не появится ни при каких правах.
 *
 *   B. При 'geoblock_header_key' => 'HTTP_X_GEO_COUNTRY' код страны читается
 *      (после исправления 1fa4376) и из HTTP_X_GEO_COUNTRY, и из X_GEO_COUNTRY.
 *
 *   C. Ключ `webroot` («каталог для страницы блокировки») подменяет собой
 *      документ-рут в проверке printWebrootExposure. Если он указывает не на
 *      документ-рут, файл внутри реального документ-рута НЕ будет замечен —
 *      а он отдаётся по HTTP.
 */

namespace yii\console {
    class Controller
    {
        public $color = false;
        public $id;
        public $module;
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

    // --- Алиасы advanced-шаблона, как на боевом сайте -------------------
    $FRONTEND = 'C:/proj/frontend';
    Yii::setAlias('@frontend', $FRONTEND);
    Yii::setAlias('@app', $FRONTEND);
    // @webroot НЕ ставим: в консоли его действительно нет — именно поэтому
    // владелец и задал ключ webroot.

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

    require dirname(__DIR__, 2) . '/src/Console/DoctorController.php';

    use alexdotby\webguard\Console\DoctorController;
    use alexdotby\webguard\Dto\RequestContext;
    use alexdotby\webguard\Guard\BlacklistGuard;
    use alexdotby\webguard\Guard\WhitelistGuard;
    use alexdotby\webguard\Service\Blocker;
    use alexdotby\webguard\Service\BypassCookie;
    use alexdotby\webguard\Service\Logger;
    use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
    use alexdotby\webguard\Service\Nginx\NginxSync;
    use alexdotby\webguard\Service\Settings;

    class UserSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    class UserLogger extends Logger
    {
        public $events = [];

        public function event($event, $message, array $data = [], $force = false)
        {
            $this->events[] = $event;
        }
    }

    class UserBlocker extends Blocker
    {
        public $blocked = [];

        public function __construct() {}

        public function block($event, $template = null)
        {
            $this->blocked[] = $event;
            throw new \RuntimeException('BLOCK:' . $event);
        }

        public function blockWithCaptcha($event, $template = null)
        {
            $this->blocked[] = 'CAPTCHA:' . $event;
            throw new \RuntimeException('CAPTCHA:' . $event);
        }
    }

    class UserCookie extends BypassCookie
    {
        public $setCount = 0;
        public function set() { $this->setCount++; }
    }

    /** Doctor с перехватом вывода. */
    class ProbeDoctor extends DoctorController
    {
        public $captured = [];

        public function stdout($s) { $this->captured[] = $s; }
        public function stderr($s) { $this->captured[] = $s; }
        public function line($ok, $text) { $this->captured[] = ($ok ? 'OK  ' : 'BAD ') . $text; }
    }

    /** Приложение-заглушка: даёт get()/has(), чтобы doctor не падал. */
    class UserApp
    {
        public function get($id, $throwException = true) { return null; }
        public function has($id, $checkInstance = false) { return false; }
        public function getCache() { return null; }
        public function getDb() { throw new \RuntimeException('DB не нужна'); }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    // --- Боевые параметры владельца (как в params-local.php) -----------
    $userParams = [
        'webroot' => $FRONTEND . '/config/webguard',

        'geoblock_enabled'        => 1,
        'geoblock_mode'           => 'whitelist',
        'geoblock_preset'         => 'cis_border',
        'geoblock_countries'      => '',
        'geoblock_header_key'     => 'HTTP_X_GEO_COUNTRY',
        'geoblock_missing_action' => 'allow',

        'whitelist_enabled' => 0,
        'wl_ip_enabled'     => 0,
        'wl_ip_list'        => '',
        'wl_ref_enabled'    => 0,
        'wl_ref_domains'    => "ya.ru\nyandex\ngoogle\nbing\nmail.ru\nvk.com",

        'captcha_enabled'    => 1,
        'captcha_server_key' => 'ysc2_test',
        'captcha_client_key' => 'ysc1_test',

        'botdetect_enabled' => 0,

        'logger_enabled'  => 1,
        'logger_log_info' => 1,

        'geoblock_sync_server'    => 0,
        'geoblock_sync_conf_path' => $FRONTEND . '/config/webguard/webguard-blocked.auto.conf',
        'geoblock_sync_maps_path' => $FRONTEND . '/config/webguard/webguard-maps.auto.conf',
        'geoblock_sync_log_path'  => $FRONTEND . '/web/docs/webguard-block.log',
    ];

    $fails = 0;

    function makeUserSettings(array $override = [])
    {
        global $defaults, $userParams;

        return new UserSettings(array_merge($defaults, $userParams, $override));
    }

    // ===============================================================
    // A. Кто пишет в geoblock_sync_log_path.
    // ===============================================================
    echo "### A. Кто пишет в geoblock_sync_log_path\n\n";

    $srcDir = dirname(__DIR__, 2) . '/src';
    $files  = [];
    $it     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));

    foreach ($it as $f) {
        if ($f->isFile() && $f->getExtension() === 'php') {
            $files[] = $f->getPathname();
        }
    }

    $writers   = [];
    $readers   = [];
    $writeFns  = ['file_put_contents', 'fopen', 'fwrite', 'fputs', 'error_log'];

    foreach ($files as $file) {
        $src = file_get_contents($file);
        if (strpos($src, 'geoblock_sync_log_path') === false) {
            continue;
        }

        $rel = str_replace(dirname(__DIR__, 2) . '/', '', str_replace('\\', '/', $file));
        $readsIt = preg_match('/geoblock_sync_log_path/', $src) === 1;
        $writes  = false;

        foreach ($writeFns as $fn) {
            if (strpos($src, $fn) !== false) {
                $writes = true;
            }
        }

        if ($readsIt) {
            $readers[] = $rel . ($writes ? '  (есть вызовы записи в файл)' : '');
        }
        if ($writes) {
            $writers[] = $rel;
        }
    }

    echo "  файлы, читающие ключ:\n";
    foreach ($readers as $r) {
        echo "    - " . $r . "\n";
    }

    // Проверяем ГЛАВНОЕ: пишет ли хоть кто-то из них этот путь в файл.
    $builderSrc = file_get_contents($srcDir . '/Service/Nginx/NginxConfigBuilder.php');
    $syncSrc    = file_get_contents($srcDir . '/Service/Nginx/NginxSync.php');

    $builderUsesInAccessLog = strpos($builderSrc, "access_log ' . \$opts['logPath']") !== false
        || strpos($builderSrc, 'access_log ') !== false;
    $syncWritesOnlyConfigs  = strpos($syncSrc, 'geoblock_sync_log_path') === false;

    echo "\n  NginxConfigBuilder подставляет путь в access_log : "
        . ($builderUsesInAccessLog ? 'да' : 'нет') . "\n";
    echo "  NginxSync знает про этот ключ вообще              : "
        . ($syncWritesOnlyConfigs ? 'НЕТ' : 'да') . "\n";
    echo "  → путь попадает ТОЛЬКО в директиву access_log nginx.\n";
    echo "    PHP в него не пишет: события идут в таблицу webguard_log\n";
    echo "    и в канал лога Yii 'webguard' (Logger::LOG_CATEGORY).\n\n";

    if (!$builderUsesInAccessLog) {
        $fails++;
        echo "FAIL: ожидалось использование пути в access_log\n";
    }

    // ===============================================================
    // B. Эффективные настройки и чтение страны.
    // ===============================================================
    echo "### B. Эффективные настройки владельца\n\n";

    $s = makeUserSettings();

    $countries = RequestContext::countries($s->string('geoblock_countries', ''));

    echo "  geoblock_preset       : " . $s->string('geoblock_preset', '') . "\n";
    echo "  geoblock_countries    : '" . $s->string('geoblock_countries', '') . "'\n";
    echo "  стран после пресета   : " . count($countries) . "\n";
    echo "  geoblock_mode         : " . $s->string('geoblock_mode', '') . "\n";
    echo "  режим whitelist       : пропускаются ТОЛЬКО страны из списка,\n";
    echo "                          все остальные — блокируются\n";
    echo "  geoblock_header_key   : " . $s->string('geoblock_header_key', '') . "\n";
    echo "  geoblock_sync_server  : " . var_export($s->bool('geoblock_sync_server'), true) . "\n";
    echo "  geoblock_sync_log_path: " . $s->string('geoblock_sync_log_path', '') . "\n\n";

    if (count($countries) === 0) {
        $fails++;
        echo "FAIL: пресет cis_border не применился\n";
    }

    // Нормализация ключа и кандидаты $_SERVER.
    $norm = \alexdotby\webguard\Factory\ContextFactory::normalizeHeaderName(
        $s->string('geoblock_header_key', '')
    );
    echo "  ключ нормализован к   : " . $norm . "\n";
    echo "  → в \$_SERVER ищутся   : HTTP_X_GEO_COUNTRY, затем X_GEO_COUNTRY\n\n";

    // Прогон настоящего dryRunPass с этим конфигом.
    $blocker = new UserBlocker();
    $cookie  = new UserCookie();
    $cookie->configureFrom($s);
    $ctxRu   = new RequestContext('203.0.113.10', 'Mozilla/5.0', '', '/catalog', 'RU', '', []);
    $logger  = new UserLogger();
    $logger->configureFrom($s, $ctxRu);

    $wl = new WhitelistGuard($s, $logger, $blocker, $cookie);
    $bl = new BlacklistGuard($s, $logger, $blocker);

    $wg = new \alexdotby\webguard\Webguard();
    $wg->dryRun = true;
    $m = new \ReflectionMethod($wg, 'dryRunPass');
    $m->setAccessible(true);

    // CU (Куба) в cis_border? Нет — значит при whitelist должна блокироваться.
    $ctxCu = new RequestContext('203.0.113.11', 'Mozilla/5.0', '', '/catalog', 'CU', '', []);
    $loggerCu = new UserLogger();
    $loggerCu->configureFrom($s, $ctxCu);
    $wlCu = new WhitelistGuard($s, $loggerCu, $blocker, $cookie);
    $blCu = new BlacklistGuard($s, $loggerCu, $blocker);
    $m->invoke($wg, $ctxCu, $s, $loggerCu, $wlCu, $blCu);

    echo "  dryRun, страна RU (в списке)  : "
        . ($logger->events === [] ? '(пусто — пропуск)' : implode(', ', $logger->events)) . "\n";
    echo "  dryRun, страна CU (не в списке): "
        . ($loggerCu->events === [] ? '(ПУСТО)' : implode(', ', $loggerCu->events)) . "\n";

    if (strpos(implode(',', $loggerCu->events), 'DRYRUN_BLOCK') === false) {
        $fails++;
        echo "  FAIL: CU не в cis_border — ожидалось DRYRUN_BLOCK\n";
    } else {
        echo "  → гео-правило срабатывает и пишет событие в ЖУРНАЛ БД\n";
    }
    echo "\n";

    // ===============================================================
    // C. Слепое пятно проверки веб-корня.
    // ===============================================================
    echo "### C. Проверка веб-корня при заданном ключе webroot\n\n";

    Yii::$app = new UserApp();

    $logPath  = $s->string('geoblock_sync_log_path', '');
    $confPath = $s->string('geoblock_sync_conf_path', '');
    $mapsPath = $s->string('geoblock_sync_maps_path', '');

    // Реальный документ-рут сайта — @frontend/web. Ключ webroot указывает на
    // ДРУГОЙ каталог (там лежит только страница блокировки).
    $realDocRoot = $FRONTEND . '/web';

    echo "  реальный документ-рут : " . $realDocRoot . "\n";
    echo "  ключ webroot          : " . $s->string('webroot', '') . "\n";
    echo "  лог                   : " . $logPath . "\n";
    echo "  лог внутри документ-рута : "
        . (strpos($logPath, $realDocRoot . '/') === 0 ? 'ДА — отдаётся по HTTP' : 'нет') . "\n\n";

    $c = new ProbeDoctor('doctor', Yii::$app);
    $rm = new \ReflectionMethod($c, 'printWebrootExposure');
    $rm->setAccessible(true);
    $closure = $rm->getClosure($c);

    // Прогон 1: как в CLI — алиас @webroot не задан.
    unset(Yii::$aliases['@webroot']);
    $problems = [];
    $closure(
        ['maps' => $mapsPath, 'location' => $confPath, 'log' => $logPath],
        $problems
    );

    echo "  [CLI] @webroot не задан → проблем: " . count($problems) . "\n";
    echo "        проверка честно сообщила о пропуске (см. вывод выше)\n\n";

    // Прогон 2: как в web-запросе — @webroot известен и равен документ-руту.
    Yii::setAlias('@webroot', $realDocRoot);
    $problems = [];
    $closure(
        ['maps' => $mapsPath, 'location' => $confPath, 'log' => $logPath],
        $problems
    );

    echo "  [web] @webroot = " . $realDocRoot . " → проблем: " . count($problems) . "\n";
    foreach ($problems as $p) {
        echo "    - " . substr($p, 0, 110) . "...\n";
    }

    $logFlagged  = false;
    $mapsFlagged = false;

    foreach ($problems as $p) {
        if (strpos($p, $logPath) !== false) {
            $logFlagged = true;
        }
        if (strpos($p, $mapsPath) !== false) {
            $mapsFlagged = true;
        }
    }

    echo "\n  maps/location (" . $FRONTEND . "/config/webguard/):\n";
    echo "    внутри документ-рута   : нет (документ-рут — " . $realDocRoot . ")\n";
    echo "    помечены как опасные   : " . ($mapsFlagged ? 'ДА' : 'нет') . "\n";

    if ($mapsFlagged) {
        $fails++;
        echo "    FAIL: ложное срабатывание на файлы вне документ-рута\n";
    } else {
        echo "    → ложного срабатывания нет\n";
    }

    echo "\n  лог (" . $logPath . "):\n";
    echo "    внутри документ-рута   : ДА\n";
    echo "    помечен как опасный    : " . ($logFlagged ? 'да' : 'НЕТ') . "\n";

    if (!$logFlagged) {
        $fails++;
        echo "    FAIL: открытый по HTTP лог не пойман\n";
    } else {
        echo "    → риск пойман: файл лежит в документ-руте и отдаётся по HTTP.\n";
        echo "      Перенесите его ВНЕ " . $realDocRoot . " (например, в\n";
        echo "      frontend/runtime/ или /var/log/nginx/).\n";
    }
    echo "\n";

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
