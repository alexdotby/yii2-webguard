<?php
/**
 * Точечная проверка DoctorController::printWebrootExposure().
 *
 * Запуск: php tests/manual/probe-webroot.php
 *
 * Проверяем, что предупреждение о конфигах внутри веб-корня (открытый
 * вопрос №1) срабатывает на реальные пути и НЕ срабатывает на похожие
 * (web vs web2) и на страницу блокировки, которой HTTP-доступен по замыслу.
 */

namespace yii\console {

    class Controller
    {
        public $color = false;
        public $id;
        public $module;

        public function __construct($id, $module = null, array $config = [])
        {
            $this->id = $id;
            $this->module = $module;
        }

        public function stdout($s) { echo $s; }
        public function stderr($s) { echo $s; }
    }

    class ExitCode
    {
        const OK = 0;
        const UNSPECIFIED_ERROR = 1;
    }
}

namespace yii\helpers {

    class Console
    {
        const FG_YELLOW = '';
        const FG_GREEN  = '';
        const FG_RED    = '';
        const FG_GREY   = '';
    }
}

namespace {

    require __DIR__ . '/yii-stubs.php';
    require dirname(__DIR__, 2) . '/src/Console/DoctorController.php';

    use alexdotby\webguard\Console\DoctorController;

    /**
     * Перехватывает вывод line() вместо печати в консоль.
     */
    class ProbeController extends DoctorController
    {
        public $captured = [];

        public function line($ok, $text)
        {
            $this->captured[] = ($ok ? 'OK  ' : 'BAD ') . $text;
        }
    }

    /**
     * @param string      $webroot         Значение алиаса @webroot ('' — снять)
     * @param string|null $configuredWebroot Значение ключа webroot (3-й аргумент)
     */
    function runCase($title, array $paths, $webroot = null, $configuredWebroot = '')
    {
        if ($webroot !== null && $webroot !== '') {
            \Yii::$aliases['@webroot'] = $webroot;
        } elseif ($webroot === '') {
            unset(\Yii::$aliases['@webroot']);
        }

        $c = new ProbeController('doctor', \Yii::$app);
        $problems = [];

        $m = new ReflectionMethod($c, 'printWebrootExposure');
        $m->setAccessible(true);
        $m->invokeArgs($c, [$paths, &$problems, $configuredWebroot]);

        echo "--- $title ---\n";
        foreach ($c->captured as $l) {
            echo "    $l\n";
        }
        foreach ($problems as $p) {
            echo "    PROBLEM: $p\n";
        }
        if (!$c->captured && !$problems) {
            echo "    (вывода нет — пути чистые)\n";
        }
        echo "\n";

        return $problems;
    }

    $fails = 0;
    $wr = 'C:/DSH/test/web';

    // 1. Типовые /etc/nginx — предупреждений быть не должно.
    $p = runCase('вне веб-корня', [
        'maps'     => '/etc/nginx/conf.d/webguard-maps.auto.conf',
        'location' => '/etc/nginx/webguard/webguard-blocked.auto.conf',
        'log'      => '/var/log/nginx/webguard-block.log',
    ], $wr);
    if ($p !== []) { $fails++; echo "FAIL: ожидалось молчание\n\n"; }

    // 2. Открытый вопрос №1: конфиги указали в frontend/config.
    $p = runCase('конфиги внутри веб-корня', [
        'maps'     => 'C:/DSH/test/web/frontend/config/webguard-maps.auto.conf',
        'location' => 'C:/DSH/test/web/frontend/config/webguard-blocked.auto.conf',
        'log'      => '/var/log/nginx/webguard-block.log',
    ], $wr);
    if (count($p) !== 2) { $fails++; echo "FAIL: ожидалось 2 предупреждения, получено " . count($p) . "\n\n"; }

    // 3. Ловушка на префикс: /web2 не является веб-корнем /web.
    $p = runCase('похожий префикс (web2)', [
        'maps' => 'C:/DSH/test/web2/conf/webguard-maps.auto.conf',
    ], $wr);
    if ($p !== []) { $fails++; echo "FAIL: ложное срабатывание на web2\n\n"; }

    // 4. Windows-разделители.
    $p = runCase('обратные слэши', [
        'maps' => 'C:\\DSH\\test\\web\\conf\\maps.conf',
    ], $wr);
    if (count($p) !== 1) { $fails++; echo "FAIL: не поймал путь с обратными слэшами\n\n"; }

    // 5. Веб-корень неизвестен — проверка обязана молчать, а не падать.
    $p = runCase('веб-корень неизвестен', [
        'maps' => 'C:/DSH/test/web/conf/maps.conf',
    ], '');
    if ($p !== []) { $fails++; echo "FAIL: предупреждение при неизвестном веб-корне\n\n"; }

    // 6. CLI: алиаса @webroot нет, но ключ webroot задан в настройках —
    //    проверка обязана сработать по нему. Иначе CLI-запуск не проверял бы
    //    ничего, хотя именно из cron конфиги и попадают в веб-корень.
    $p = runCase('ключ webroot задан, алиаса нет (CLI)', [
        'maps' => 'C:/DSH/test/web/frontend/config/webguard-maps.auto.conf',
    ], '', 'C:/DSH/test/web');
    if (count($p) !== 1) { $fails++; echo "FAIL: не сработал ключ webroot без алиаса\n\n"; }

    // 7. Ключ webroot пуст, алиас есть — работает алиас (web-запрос).
    $p = runCase('алиас задан, ключ пуст (web)', [
        'maps' => 'C:/DSH/test/web/frontend/config/webguard-maps.auto.conf',
    ], $wr, '');
    if (count($p) !== 1) { $fails++; echo "FAIL: не сработал алиас при пустом ключе\n\n"; }

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
