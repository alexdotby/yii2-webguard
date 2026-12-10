<?php
/**
 * Проверка DoctorController::printDryRunSyncWarning().
 *
 * Запуск: php tests/manual/probe-doctor-dryrun.php
 *
 * Раздел 7 у doctor должен предупреждать, когда dryRun включён ВМЕСТЕ с
 * синхронизацией с nginx: это разные механизмы, и вместе они дают
 * «страница блокировки есть, а в журнале пусто».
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
    use alexdotby\webguard\Service\Settings;

    class ProbeSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    /** Компонент Webguard с нужным значением dryRun. */
    class FakeWebguard
    {
        public $dryRun = false;
    }

    /** Приложение, отдающее компонент по имени. */
    class FakeApp
    {
        private $component;

        public function __construct($component)
        {
            $this->component = $component;
        }

        public function get($id, $throwException = true)
        {
            if ($id === 'webguard') {
                return $this->component;
            }

            return null;
        }

        public function has($id, $checkInstance = false)
        {
            return $id === 'webguard' && $this->component !== null;
        }

        public function getCache() { return null; }
        public function getDb() { throw new \RuntimeException('DB не нужна'); }
    }

    class CapturingController extends DoctorController
    {
        public $captured = [];

        public function stdout($s) { $this->captured[] = $s; }
        public function stderr($s) { $this->captured[] = $s; }
        public function line($ok, $text) { $this->captured[] = ($ok ? 'OK  ' : 'BAD ') . $text; }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    /**
     * @param bool   $dryRun      Значение компонента
     * @param bool   $syncEnabled geoblock_sync_server
     * @param bool   $withComponent Объявлен ли компонент вообще
     * @return array{problems: string[], output: string}
     */
    function runCase($dryRun, $syncEnabled, $withComponent = true)
    {
        global $defaults;

        $component = $withComponent ? new FakeWebguard() : null;
        if ($component !== null) {
            $component->dryRun = $dryRun;
        }

        \Yii::$app = new FakeApp($component);

        $settings = new ProbeSettings(array_merge($defaults, [
            'geoblock_sync_server'    => $syncEnabled ? 1 : 0,
            'geoblock_sync_log_path'  => '/var/log/nginx/webguard-block.log',
        ]));

        $c = new CapturingController('doctor', \Yii::$app);
        $problems = [];

        $m = new ReflectionMethod($c, 'printDryRunSyncWarning');
        $m->setAccessible(true);
        $m->invokeArgs($c, [$settings, $syncEnabled, &$problems]);

        return ['problems' => $problems, 'output' => implode('', $c->captured)];
    }

    $fails = 0;

    // 1. dryRun + синхронизация включены — предупреждение ОБЯЗАТЕЛЬНО.
    $r = runCase(true, true);
    echo "--- dryRun = true, sync = true ---\n";
    echo "  проблем: " . count($r['problems']) . "\n";
    echo "  в выводе упомянут DRYRUN_BLOCK : "
        . (strpos($r['output'], 'DRYRUN_BLOCK') !== false ? 'да' : 'нет') . "\n";
    echo "  предложено выключить sync      : "
        . (strpos($r['output'], 'geoblock_sync_server = 0') !== false ? 'да' : 'нет') . "\n";
    if (count($r['problems']) !== 1) {
        $fails++;
        echo "FAIL: ожидалась 1 проблема\n";
    }
    echo "\n";

    // 2. dryRun выключен — предупреждения быть не должно.
    $r = runCase(false, true);
    echo "--- dryRun = false, sync = true ---\n";
    echo "  проблем: " . count($r['problems']) . "\n";
    if ($r['problems'] !== []) {
        $fails++;
        echo "FAIL: ложное предупреждение при выключенном dryRun\n";
    }
    echo "\n";

    // 3. Синхронизация выключена — конфликта нет.
    $r = runCase(true, false);
    echo "--- dryRun = true, sync = false ---\n";
    echo "  проблем: " . count($r['problems']) . "\n";
    if ($r['problems'] !== []) {
        $fails++;
        echo "FAIL: ложное предупреждение при выключенной синхронизации\n";
    }
    echo "\n";

    // 4. Компонент не объявлен — судить нечем, должно молчать без падения.
    $r = runCase(true, true, false);
    echo "--- компонента webguard нет ---\n";
    echo "  проблем: " . count($r['problems']) . "\n";
    if ($r['problems'] !== []) {
        $fails++;
        echo "FAIL: при отсутствии компонента предупреждать нечем\n";
    }
    echo "\n";

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
