<?php
/**
 * Проверка DoctorController::printBlockPageBinding() — раздела 7a.
 *
 * Запуск: php tests/manual/probe-doctor-binding.php
 *
 * Раздел обязан читать РЕАЛЬНЫЙ файл конфига (а не то, что сгенерировал бы
 * текущий код), иначе он не поймал бы устаревший конфиг, записанный прежней
 * версией пакета, — а именно это и есть причина 404 на странице блокировки.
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

    class ProbeController extends DoctorController
    {
        public $captured = [];
        public function line($ok, $text) { $this->captured[] = ($ok ? 'OK  ' : 'BAD ') . $text; }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    /**
     * @param array $opts    Полный набор параметров генератора
     * @param bool  $verbose Печатать вывод метода
     * @return string[] Проблемы
     */
    function runCase($title, array $opts, $verbose = false)
    {
        $c = new ProbeController('doctor', \Yii::$app);
        $problems = [];

        $m = new ReflectionMethod($c, 'printBlockPageBinding');
        $m->setAccessible(true);

        ob_start();
        $m->invokeArgs($c, [$opts, &$problems]);
        $out = ob_get_clean();

        echo "--- $title ---\n";
        if ($verbose) {
            foreach ($c->captured as $l) { echo "    $l\n"; }
        }
        foreach ($problems as $p) { echo "    PROBLEM: $p\n"; }
        if ($problems === []) { echo "    (проблем нет)\n"; }
        echo "\n";

        return $problems;
    }

    /**
     * Полный набор opts, как его отдаёт генератор.
     *
     * Значения по умолчанию идут ПЕРВЫМИ, переопределения — последними, иначе
     * переданный blockPage = false затирался бы дефолтом.
     */
    function opts(array $override = [])
    {
        global $defaults;

        $tmpDir = $GLOBALS['tmpDir'];

        return array_merge([
            'blockPage'     => true,
            'blockHtmlUri'  => '/webguard-blocked.html',
            'blockHtmlRoot' => $tmpDir,
            'blockHtmlPath' => $tmpDir . '/webguard-blocked.html',
        ], $defaults, $override);
    }

    $tmpDir = sys_get_temp_dir() . '/wg-binding-' . substr(md5((string) mt_rand()), 0, 6);
    @mkdir($tmpDir, 0777, true);

    $confPath = $tmpDir . '/webguard-blocked.auto.conf';
    $htmlPath = $tmpDir . '/webguard-blocked.html';
    $uri      = '/webguard-blocked.html';

    // Устаревший конфиг из ЛЮБОЙ прежней версии пакета: с rewrite, но без
    // location, либо с запрещённым alias.
    $legacyNoLocation = "if (\$webguard_block) {\n    rewrite ^ " . $uri . " break;\n}\n";
    $legacyAlias      = "location = " . $uri . " {\n    alias \"" . $htmlPath . "\";\n}\n";

    // Конфиг текущего формата: location с собственным root.
    $currentConfig = "location = " . $uri . " {\n    root \"" . $tmpDir . "\";\n}\n";

    $fails = 0;

    // 1. Файла конфига нет — синхронизация не выполнялась.
    @unlink($confPath);
    $p = runCase('файла конфига нет', opts(['confPath' => $confPath]), true);
    if (count($p) !== 1) { $fails++; echo "FAIL: ожидалась 1 проблема\n\n"; }

    // 2. Устаревший конфиг без location — именно он давал 404.
    file_put_contents($confPath, $legacyNoLocation);
    $p = runCase('устаревший конфиг без location', opts(['confPath' => $confPath]), true);
    if (count($p) !== 1) { $fails++; echo "FAIL: старый конфиг должен давать проблему\n\n"; }

    // 3. Промежуточная версия с alias — nginx запрещает его после rewrite
    //    (alert в логе + 404). Это тот самый случай из эксплуатации.
    file_put_contents($confPath, $legacyAlias);
    $p = runCase('конфиг с запрещённым alias', opts(['confPath' => $confPath]), true);
    if (count($p) !== 1) { $fails++; echo "FAIL: alias должен распознаваться как проблема\n\n"; }

    // 4. Конфиг текущего формата — проблем нет.
    file_put_contents($confPath, $currentConfig);
    $p = runCase('корректный конфиг (root)', opts(['confPath' => $confPath]), true);
    if ($p !== []) { $fails++; echo "FAIL: корректный конфиг не должен давать проблем\n\n"; }

    // 5. Конфиг есть, но root указывает на ДРУГОЙ каталог (сменили webroot) —
    //    страница отдаст 404, хотя location на месте.
    file_put_contents(
        $confPath,
        "location = " . $uri . " {\n    root \"/другой/путь\";\n}\n"
    );
    $p = runCase('root на другой каталог', opts(['confPath' => $confPath]), true);
    if (count($p) !== 1) { $fails++; echo "FAIL: чужой root должен давать проблему\n\n"; }

    // 6. Страница блокировки выключена — файла нет, проблем нет.
    $p = runCase('страница выключена', opts(['confPath' => $confPath, 'blockPage' => false]));
    if ($p !== []) { $fails++; echo "FAIL: при выключенной странице проблем быть не должно\n\n"; }

    foreach ([$confPath, $htmlPath] as $f) { @unlink($f); }
    @rmdir($tmpDir);

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
