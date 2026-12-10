<?php
/**
 * Проверка DoctorController::printLogTargets() и targetHandlesCategory().
 *
 * Запуск: php tests/manual/probe-doctor-log.php
 *
 * doctor должен показать владельцу, ПОЧЕМУ в логе рядом со строкой блокировки
 * оказывается дамп $_GET/$_COOKIE и строки трассировки. Обе настройки —
 * в ведении приложения (компонент log), поэтому проверяем:
 *
 *   - target с категорией 'webguard' находится и показывается;
 *   - logVars непустой → предупреждение и совет 'logVars' => [];
 *   - traceLevel > 0 → предупреждение и совет 'traceLevel' => 0;
 *   - совпадение по префиксу ('webguard*') и через except работает как в Yii;
 *   - при отсутствии подходящих таргетов выводится пояснение, а не тишина.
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

namespace yii\log {

    /** Минимальный таргет: doctor читает только его свойства. */
    class FileTarget
    {
        public $categories = [];
        public $except = [];
        public $logVars = [];
        public $logFile = '';
    }

    class Dispatcher
    {
        public $targets = [];
        public $traceLevel = 0;
    }
}

namespace {

    require __DIR__ . '/yii-stubs.php';
    require dirname(__DIR__, 2) . '/src/Console/DoctorController.php';

    use alexdotby\webguard\Console\DoctorController;
    use yii\log\Dispatcher;
    use yii\log\FileTarget;

    class LogApp
    {
        private $log;

        public function __construct($log)
        {
            $this->log = $log;
        }

        public function has($id, $checkInstance = false)
        {
            return $id === 'log' && $this->log !== null;
        }

        public function get($id, $throwException = true)
        {
            return $id === 'log' ? $this->log : null;
        }

        public function getCache() { return null; }
        public function getDb() { throw new \RuntimeException('DB не нужна'); }
    }

    class LogController extends DoctorController
    {
        public $captured = [];

        public function stdout($s) { $this->captured[] = $s; }
        public function stderr($s) { $this->captured[] = $s; }
        public function line($ok, $text) { $this->captured[] = ($ok ? 'OK  ' : 'BAD ') . $text; }
    }

    /**
     * @param Dispatcher|null $log
     * @return string
     */
    function runLogTargets($log)
    {
        Yii::$app = new LogApp($log);

        $c = new LogController('doctor', Yii::$app);

        $m = new ReflectionMethod($c, 'printLogTargets');
        $m->setAccessible(true);
        $m->invoke($c);

        return implode('', $c->captured);
    }

    $fails = 0;

    // 1. Шумные настройки: logVars по умолчанию + traceLevel = 3.
    echo "### 1. Шумный лог (logVars по умолчанию, traceLevel = 3)\n\n";

    $target = new FileTarget();
    $target->categories = ['webguard'];
    $target->logVars    = ['_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_SERVER'];
    $target->logFile    = '@runtime/logs/app.log';

    $log = new Dispatcher();
    $log->targets    = ['file' => $target];
    $log->traceLevel = 3;

    $out = runLogTargets($log);
    echo $out . "\n";

    $seesTarget  = strpos($out, '@runtime/logs/app.log') !== false;
    $warnsVars   = strpos($out, 'logVars') !== false && strpos($out, "'logVars' => []") !== false;
    $warnsTrace  = strpos($out, 'traceLevel = 3') !== false;
    $advisesZero = strpos($out, "ВНУТРИ КОМПОНЕНТА log") !== false;
    $saysNotTarget = strpos($out, "а НЕ target'а") !== false;

    echo "  находит target           : " . ($seesTarget ? 'да' : 'НЕТ') . "\n";
    echo "  предупреждает о logVars  : " . ($warnsVars ? 'да' : 'НЕТ') . "\n";
    echo "  предупреждает о traceLevel: " . ($warnsTrace ? 'да' : 'НЕТ') . "\n";
    echo "  советует traceLevel = 0  : " . ($advisesZero ? 'да' : 'НЕТ') . "\n";
    echo "  уточняет, что это НЕ target: " . ($saysNotTarget ? 'да' : 'НЕТ') . "\n\n";

    if (!$seesTarget)    { $fails++; echo "FAIL: target не найден\n\n"; }
    if (!$warnsVars)     { $fails++; echo "FAIL: нет предупреждения о logVars\n\n"; }
    if (!$warnsTrace)    { $fails++; echo "FAIL: нет предупреждения о traceLevel\n\n"; }
    if (!$advisesZero)   { $fails++; echo "FAIL: нет совета про traceLevel = 0\n\n"; }
    if (!$saysNotTarget) { $fails++; echo "FAIL: не сказано, где именно задавать traceLevel\n\n"; }

    // 2. Чистые настройки: молчать о шуме, но показать target.
    echo "### 2. Чистый лог (logVars = [], traceLevel = 0)\n\n";

    $target = new FileTarget();
    $target->categories = ['webguard'];
    $target->logVars    = [];
    $target->logFile    = '@runtime/logs/webguard.log';

    $log = new Dispatcher();
    $log->targets    = ['wg' => $target];
    $log->traceLevel = 0;

    $out = runLogTargets($log);
    echo $out . "\n";

    $seesTarget = strpos($out, '@runtime/logs/webguard.log') !== false;
    $quietVars  = strpos($out, 'ДАМП') === false;
    $quietTrace = strpos($out, 'traceLevel') === false;

    echo "  находит target            : " . ($seesTarget ? 'да' : 'НЕТ') . "\n";
    echo "  молчит про дамп           : " . ($quietVars ? 'да' : 'НЕТ') . "\n";
    echo "  молчит про traceLevel     : " . ($quietTrace ? 'да' : 'НЕТ') . "\n\n";

    if (!$seesTarget) { $fails++; echo "FAIL: target не найден\n\n"; }
    if (!$quietVars)  { $fails++; echo "FAIL: лишнее предупреждение про logVars\n\n"; }
    if (!$quietTrace) { $fails++; echo "FAIL: лишнее предупреждение про traceLevel\n\n"; }

    // 3. Категория с префиксом и except — как в yii\log\Target.
    echo "### 3. Совпадение по префиксу и except\n\n";

    $rows = [
        ["category='webguard'", ['webguard'], [], true],
        ["category='webguard*'", ['webguard*'], [], true],
        ["category='yii\\*'", ['yii\*'], [], false],
        ["except отсекает", ['webguard'], ['webguard'], false],
        ["пустой categories = любые", [], [], true],
    ];

    foreach ($rows as $row) {
        list($title, $cats, $except, $expected) = $row;

        $t = new FileTarget();
        $t->categories = $cats;
        $t->except     = $except;

        $log = new Dispatcher();
        $log->targets = ['file' => $t];

        $c = new LogController('doctor', new LogApp($log));
        $m = new ReflectionMethod($c, 'targetHandlesCategory');
        $m->setAccessible(true);
        $actual = $m->invoke($c, $t, 'webguard');

        $ok = $actual === $expected;
        echo "  " . str_pad($title, 26) . ": " . var_export($actual, true)
            . " (ожидалось " . var_export($expected, true) . ") " . ($ok ? 'ok' : 'FAIL') . "\n";

        if (!$ok) {
            $fails++;
        }
    }
    echo "\n";

    // 4. Компонент log не настроен — понятное сообщение, а не тишина.
    echo "### 4. Компонент log отсутствует\n\n";

    $out = runLogTargets(null);
    echo $out . "\n";

    $explains = strpos($out, 'компонент log не настроен') !== false;
    echo "  поясняет ситуацию        : " . ($explains ? 'да' : 'НЕТ') . "\n\n";

    if (!$explains) { $fails++; echo "FAIL: нет пояснения\n\n"; }

    // 5. Есть компонент log, но ни один target не берёт 'webguard'.
    echo "### 5. Нет target для категории 'webguard'\n\n";

    $target = new FileTarget();
    $target->categories = ['yii\db\*'];
    $target->logVars    = [];

    $log = new Dispatcher();
    $log->targets = ['db' => $target];

    $out = runLogTargets($log);
    echo $out . "\n";

    $explains = strpos($out, "ни один target не принимает категорию 'webguard'") !== false;
    echo "  поясняет ситуацию        : " . ($explains ? 'да' : 'НЕТ') . "\n\n";

    if (!$explains) { $fails++; echo "FAIL: нет пояснения\n\n"; }

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
