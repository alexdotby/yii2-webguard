<?php

/**
 * Проверка DoctorController::printBlockLogDiagnostics() — раздел 7b.
 *
 * Запуск: php tests/manual/probe-doctor-blocklog.php
 *
 * Раздел отвечает на жалобу «файл журнала блокировок создан, но пуст».
 * Метод обращается к реальной файловой системе, поэтому проба работает на
 * временном каталоге и на настоящем методе через рефлексию — то есть
 * проверяет тот самый код, который увидит владелец в `yii webguard/doctor`.
 *
 * Проверяется:
 *   - логирование выключено → раздел честно об этом говорит, проблем нет;
 *   - файла ещё нет → пояснение, что nginx создаст его сам, проблем нет;
 *   - файл существует и пуст → объясняется, что это НЕ признак поломки
 *     (nginx открывает access_log при старте), плюс перечень причин;
 *   - путь пуст при включённом логировании → это настоящая проблема;
 *   - каталога нет → помечается как недоступный;
 *   - конфиг новее журнала → подсказка про неприменившийся reload.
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
    require dirname(__DIR__, 2) . '/src/Console/DoctorController.php';

    use alexdotby\webguard\Console\DoctorController;

    /**
     * Контроллер, который запоминает вывод вместо печати.
     */
    class ProbeController extends DoctorController
    {
        public $captured = [];

        public function stdout($string)
        {
            $this->captured[] = rtrim($string, "\n");
        }

        public function stderr($string)
        {
            $this->captured[] = rtrim($string, "\n");
        }

        public function line($ok, $text)
        {
            $this->captured[] = ($ok ? '  ok   ' : '  FAIL ') . $text;
        }
    }

    $fails = 0;

    function fail(&$fails, $msg)
    {
        $fails++;
        echo "  FAIL: $msg\n";
    }

    /**
     * @param array<string, mixed> $opts
     * @return array{0: string[], 1: string[]} [вывод, проблемы]
     */
    function runCase($title, array $opts)
    {
        $c = new ProbeController('doctor', \Yii::$app);
        $problems = [];

        $m = new ReflectionMethod($c, 'printBlockLogDiagnostics');
        $m->setAccessible(true);

        ob_start();
        $m->invokeArgs($c, [$opts, &$problems]);
        ob_end_clean();

        echo "--- $title ---\n";
        foreach ($c->captured as $l) {
            echo "    $l\n";
        }
        foreach ($problems as $p) {
            echo "    PROBLEM: $p\n";
        }
        if ($problems === []) {
            echo "    (проблем нет)\n";
        }
        echo "\n";

        return [$c->captured, $problems];
    }

    function text(array $lines)
    {
        return implode("\n", $lines);
    }

    $tmp = sys_get_temp_dir() . '/wg-blocklog-' . substr(md5((string) mt_rand()), 0, 6);
    @mkdir($tmp, 0777, true);

    $logPath  = $tmp . '/webguard-block.log';
    $confPath = $tmp . '/webguard-blocked.auto.conf';

    // ===============================================================
    echo "### 1. Логирование выключено\n\n";

    list($out, $problems) = runCase('geoblock_sync_log_blocks = 0', [
        'logBlocks' => false,
        'logPath'   => $logPath,
        'confPath'  => $confPath,
    ]);

    $t = text($out);
    if (strpos($t, 'выключено') === false) {
        fail($fails, 'нет пояснения, что логирование выключено');
    } elseif ($problems !== []) {
        fail($fails, 'при выключенном логировании проблем быть не должно');
    } else {
        echo "  → выключенное логирование не считается проблемой\n\n";
    }

    // ===============================================================
    echo "### 2. Файла ещё нет\n\n";

    list($out, $problems) = runCase('файл отсутствует', [
        'logBlocks' => true,
        'logPath'   => $logPath,
        'confPath'  => $confPath,
    ]);

    $t = text($out);
    if (strpos($t, 'Файла журнала ещё нет') === false) {
        fail($fails, 'нет пояснения про отсутствующий файл');
    } elseif ($problems !== []) {
        fail($fails, 'отсутствие файла — не проблема: nginx создаст его сам');
    } else {
        echo "  → отсутствие файла не считается проблемой\n\n";
    }

    // ===============================================================
    echo "### 3. Файл существует и пуст (главный случай)\n\n";

    file_put_contents($logPath, '');
    touch($logPath, time() - 3600);
    file_put_contents($confPath, "location = /webguard-blocked.html {\n    root \"$tmp\";\n}\n");
    touch($confPath, time() - 3700);

    list($out, $problems) = runCase('пустой файл', [
        'logBlocks' => true,
        'logPath'   => $logPath,
        'confPath'  => $confPath,
    ]);

    $t = text($out);

    if (strpos($t, 'ПУСТОЙ ФАЙЛ — САМ ПО СЕБЕ НЕ ПРИЗНАК ПОЛОМКИ') === false) {
        fail($fails, 'нет ключевого предупреждения: пустой файл ничего не доказывает');
    }

    if (strpos($t, 'nginx открывает access_log при старте рабочего процесса') === false) {
        fail($fails, 'не объяснено, что nginx сам открывает access_log при старте');
    }

    // Перечень причин: без него владельцу нечего проверять.
    foreach (['reload не применён', 'не подключён', 'по правам'] as $needle) {
        if (strpos($t, $needle) === false) {
            fail($fails, 'в перечне причин нет пункта: ' . $needle);
        }
    }

    if ($problems !== []) {
        fail($fails, 'пустой файл сам по себе не должен давать проблем');
    }

    if ($fails === 0) {
        echo "  → предупреждение, объяснение и перечень причин на месте\n\n";
    }

    // ===============================================================
    echo "### 4. Пустой путь при включённом логировании\n\n";

    list($out, $problems) = runCase('geoblock_sync_log_path = ""', [
        'logBlocks' => true,
        'logPath'   => '',
        'confPath'  => $confPath,
    ]);

    if ($problems === []) {
        fail($fails, 'пустой путь к журналу не помечен как проблема');
    } else {
        echo "  → пустой путь помечен проблемой\n\n";
    }

    // ===============================================================
    echo "### 5. Каталога для журнала нет\n\n";

    list($out, $problems) = runCase('каталога нет', [
        'logBlocks' => true,
        'logPath'   => $tmp . '/no-such-subdir/webguard-block.log',
        'confPath'  => $confPath,
    ]);

    $t = text($out);
    if (strpos($t, 'FAIL') === false) {
        fail($fails, 'отсутствующий каталог не помечен в выводе');
    } else {
        echo "  → отсутствующий каталог виден в выводе\n\n";
    }

    // ===============================================================
    echo "### 6. Конфиг новее журнала (reload не применён)\n\n";

    file_put_contents($logPath, '');
    touch($logPath, time() - 7200);
    file_put_contents($confPath, "location = /webguard-blocked.html {\n    root \"$tmp\";\n}\n");
    touch($confPath, time() - 60);

    list($out, $problems) = runCase('конфиг новее журнала', [
        'logBlocks' => true,
        'logPath'   => $logPath,
        'confPath'  => $confPath,
    ]);

    $t = text($out);

    if (strpos($t, 'Конфиг НОВЕЕ журнала') === false) {
        fail($fails, 'свежесть конфига относительно журнала не проверяется');
    }

    if (strpos($t, 'nginx -T') === false) {
        fail($fails, 'нет совета, как посмотреть действующий конфиг');
    }

    if ($problems !== []) {
        fail($fails, 'свежесть конфига — подсказка, а не проблема');
    }

    if ($fails === 0) {
        echo "  → подсказка о неприменившемся reload выдана\n\n";
    }

    // Уборка.
    @unlink($logPath);
    @unlink($confPath);
    @rmdir($tmp);

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
