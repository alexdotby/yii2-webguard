<?php
/**
 * Проверка: как убрать из лога лишнее, оставив только строку о блокировке.
 *
 * Запуск: php tests/manual/probe-log-output.php
 *
 * Используется НАСТОЯЩИЙ yii2 2.0.49 (tests/manual/../../../_yii2ref), поэтому
 * проверяются реальные Target::getContextMessage(), Logger::log() и
 * FileTarget::export(), а не их имитация.
 *
 * Разбираются три источника «лишнего» в записи:
 *
 *   1. Дамп $_GET/$_POST/$_FILES/$_COOKIE/$_SESSION — это Target::$logVars,
 *      который FileTarget добавляет ОДИН раз на пакет сообщений как отдельную
 *      запись с категорией 'application'.
 *   2. Три строки "in .../Logger.php:103" — это Logger::$traceLevel.
 *   3. Категория 'webguard' фильтруется Target::$categories.
 */

namespace {

    define('YII_BEGIN_TIME', microtime(true));

    // Фреймворк качается отдельно (в репозиторий не кладётся):
    //     python tests/manual/fetch-yii2.py
    $fw = __DIR__ . '/vendor-yii2/yii2-2.0.49/framework';

    define('YII2_PATH', str_replace('\\', '/', $fw));

    if (!is_dir($fw)) {
        fwrite(STDERR, "Не найден yii2 по пути $fw\n");
        fwrite(STDERR, "Скачайте: python tests/manual/fetch-yii2.py\n");
        exit(2);
    }

    require $fw . '/BaseYii.php';
    // 'Yii' — это alias класса BaseYii (так делает framework/Yii.php).
    class_alias('yii\BaseYii', 'Yii');
    // Порядок важен: BaseObject implements Configurable, Component extends BaseObject.
    require $fw . '/base/Configurable.php';
    require $fw . '/base/BaseObject.php';
    require $fw . '/base/Component.php';
    // Нужны, чтобы поймать установку несуществующего свойства в конфиге
    // (например, traceLevel внутри target) как UnknownPropertyException.
    require $fw . '/base/Exception.php';
    require $fw . '/base/UnknownPropertyException.php';
    require $fw . '/base/InvalidCallException.php';
    require $fw . '/helpers/BaseArrayHelper.php';
    require $fw . '/helpers/ArrayHelper.php';
    require $fw . '/helpers/BaseStringHelper.php';
    require $fw . '/helpers/StringHelper.php';
    require $fw . '/helpers/BaseVarDumper.php';
    require $fw . '/helpers/VarDumper.php';
    require $fw . '/helpers/BaseFileHelper.php';
    require $fw . '/helpers/FileHelper.php';
    require $fw . '/log/Logger.php';
    require $fw . '/log/Target.php';
    require $fw . '/log/Dispatcher.php';
    require $fw . '/log/FileTarget.php';

    /**
     * Минимальное приложение: Target::getMessagePrefix() и FileTarget::init()
     * обращаются к Yii::$app.
     */
    class ProbeApp
    {
        public $runtime = '';

        public function __construct($runtime)
        {
            $this->runtime = $runtime;
        }

        public function getRuntimePath() { return $this->runtime; }
        public function getRequest() { return null; }
        public function has($id, $checkInstance = false) { return false; }
        public function get($id, $throwException = true) { return null; }
        public function getSession() { return null; }
        public function getUser() { return null; }
    }

    use yii\log\Dispatcher;
    use yii\log\FileTarget;
    use yii\log\Logger;

    $tmp = sys_get_temp_dir() . '/wg-log-' . substr(md5((string) mt_rand()), 0, 6);
    @mkdir($tmp, 0777, true);

    Yii::$app = new ProbeApp($tmp);
    Yii::setAlias('@app', $tmp);

    // Yii::createObject() (через него Dispatcher строит targets) в реальном
    // приложении использует DI-контейнер. Без него BaseYii::createObject()
    // падает на null->get(). Настоящий контейнер требует ещё нескольких
    // классов, поэтому подставляем минимальную заглушку — она умеет ровно то,
    // что нужно: создать объект по конфигу.
    Yii::$container = new class {
        public function get($class, $params = [], $config = [])
        {
            return new $class($config);
        }
    };

    $fails = 0;

    /**
     * Пишет сообщение через обёртку.
     *
     * НАСТОЯЩАЯ причина, почему обёртка нужна: Logger::log() делает
     * `array_pop(debug_backtrace())` — отбрасывает последний кадр («это
     * скрипт входа, он бесполезен»). Если звать log() прямо из скрипта, кадр
     * ровно один и его отбрасывают: трассировка получится пустой, и проба
     * ложно решит, что traceLevel не работает. В приложении кадров всегда
     * много (entry script → Application::handleRequest → ... → guard → event),
     * поэтому там трассировка есть. Обёртка воспроизводит это.
     *
     * @param Logger $logger
     * @return void
     */
    function emit(Logger $logger)
    {
        $logger->log('GEOBLOCK_DE: Blocked', Logger::LEVEL_INFO, 'webguard');
    }

    /**
     * Прогоняет один набор настроек и возвращает содержимое лог-файла.
     *
     * @param array    $targetConfig
     * @param int      $traceLevel
     * @param string[] $server Подмена $_SERVER (для проверки CLI без User-Agent)
     * @return string
     */
    function runLog(array $targetConfig, $traceLevel = 0, array $server = null)
    {
        global $tmp;

        // Суперглобальные «шумы» — как в реальном запросе владельца.
        $_GET     = [];
        $_POST    = [];
        $_FILES   = [];
        $_COOKIE  = ['advanced-frontend' => 'lh2fio5th2lqt4b5qk97psuvv7'];
        $_SESSION = ['itemsCounter' => 168, 'JivoLoaded' => 1];
        $_SERVER  = $server !== null
            ? $server
            : [
                'REMOTE_ADDR'     => '48.102.3.40',
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (probe)',
                'REQUEST_URI'     => '/catalog/',
                'SERVER_NAME'     => 'new.4mma.ru',
            ];

        // Имя файла — по счётчику, а НЕ по serialize($targetConfig): в конфиге
        // бывает замыкание ('prefix' => function ...), а serialize() на
        // замыкании бросает Exception «Serialization of 'Closure' is not
        // allowed». Проба на этом уже падала.
        static $case = 0;
        $case++;

        $file = $tmp . '/case-' . $case . '.log';
        @unlink($file);

        $logger = new Logger();
        $logger->traceLevel = $traceLevel;

        $dispatcher = new Dispatcher([
            'logger'  => $logger,
            'targets' => [array_merge([
                'class'   => 'yii\log\FileTarget',
                'logFile' => $file,
                'levels'  => ['error', 'warning', 'info'],
            ], $targetConfig)],
        ]);

        emit($logger);
        $logger->flush(true);

        return is_file($file) ? file_get_contents($file) : '(файл не создан)';
    }

    // ===============================================================
    // 1. Как у владельца сейчас: logVars по умолчанию + traceLevel = 3.
    // ===============================================================
    echo "### 1. Текущее поведение (logVars по умолчанию, traceLevel = 3)\n\n";

    $out = runLog(['categories' => ['webguard']], 3);
    echo $out;

    // ВАЖНО: пути в traссировке идут с ОБРАТНЫМИ слэшами на Windows, поэтому
    // проверять нужно нормализованную строку — иначе тест ложно «не находит»
    // трассировку.
    $norm     = str_replace('\\', '/', $out);
    $hasDump  = strpos($out, '$_GET') !== false || strpos($out, '$_COOKIE') !== false;
    $hasTrace = strpos($norm, 'in C:/DSH') !== false;

    echo "  дамп суперглобалов : " . ($hasDump ? 'ЕСТЬ (лишнее)' : 'нет') . "\n";
    echo "  строки трассировки : " . ($hasTrace ? 'ЕСТЬ (лишнее)' : 'нет') . "\n\n";

    if (!$hasDump || !$hasTrace) {
        $fails++;
        echo "FAIL: ожидались и дамп, и трассировка — иначе нечего чинить\n\n";
    }

    // ===============================================================
    // 2. logVars => [] и traceLevel = 0 — только строка блокировки.
    // ===============================================================
    echo "### 2. После настройки (logVars => [], traceLevel = 0)\n\n";

    $out = runLog(['categories' => ['webguard'], 'logVars' => []], 0);
    echo $out;

    $norm     = str_replace('\\', '/', $out);
    $hasDump  = strpos($out, '$_GET') !== false || strpos($out, '$_COOKIE') !== false;
    $hasTrace = strpos($norm, 'in C:/DSH') !== false;
    $hasBlock = strpos($out, 'GEOBLOCK_DE: Blocked') !== false;

    echo "  строка блокировки  : " . ($hasBlock ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  дамп суперглобалов : " . ($hasDump ? 'ЕСТЬ' : 'нет') . "\n";
    echo "  строки трассировки : " . ($hasTrace ? 'ЕСТЬ' : 'нет') . "\n";
    echo "  строк в файле      : " . count(array_filter(explode("\n", trim($out)))) . "\n\n";

    if ($hasDump || $hasTrace) {
        $fails++;
        echo "FAIL: лишнее осталось\n\n";
    }
    if (!$hasBlock) {
        $fails++;
        echo "FAIL: строка блокировки потерялась\n\n";
    }

    // ===============================================================
    // 3. Частичный logVars — если дамп нужен, но не весь.
    // ===============================================================
    echo "### 3. Частичный logVars (только \$_SERVER, с маскированием cookie)\n\n";

    $out = runLog([
        'categories' => ['webguard'],
        'logVars'    => ['_SERVER'],
    ], 0);
    echo $out;

    $hasCookie = strpos($out, 'advanced-frontend') !== false;
    echo "  cookie в логе      : " . ($hasCookie ? 'ЕСТЬ' : 'нет') . "\n\n";

    if ($hasCookie) {
        $fails++;
        echo "FAIL: cookie попал в лог, хотя logVars = ['_SERVER']\n\n";
    }

    // ===============================================================
    // 3b. Только user_agent в логе — точечная нотация logVars.
    //
    // ArrayHelper::filter() понимает правило 'var.key' (с yii2 2.0.9), поэтому
    // из $_SERVER можно взять ОДИН ключ, не вываливая в лог весь суперглобал.
    // Проверяем оба варианта: 'logVars' => ['_SERVER.HTTP_USER_AGENT'] как
    // замену прежнему ['_GET', '_POST', ...] и дополнительный таргет.
    // ===============================================================
    echo "### 3b. Только User-Agent: logVars => ['_SERVER.HTTP_USER_AGENT']\n\n";

    $out = runLog([
        'categories' => ['webguard'],
        'logVars'    => ['_SERVER.HTTP_USER_AGENT'],
    ], 0);
    echo $out;

    $norm = str_replace('\\', '/', $out);

    $hasUa     = strpos($out, 'Mozilla/5.0 (probe)') !== false;
    $hasOther  = strpos($out, 'REMOTE_ADDR') !== false;
    $hasCookie = strpos($out, 'advanced-frontend') !== false;
    $hasTrace  = strpos($norm, 'in C:/DSH') !== false;
    $hasBlock  = strpos($out, 'GEOBLOCK_DE: Blocked') !== false;

    echo "  строка блокировки  : " . ($hasBlock ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  User-Agent         : " . ($hasUa ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  прочий \$_SERVER    : " . ($hasOther ? 'ЕСТЬ (лишнее)' : 'нет') . "\n";
    echo "  cookie             : " . ($hasCookie ? 'ЕСТЬ (лишнее)' : 'нет') . "\n";
    echo "  строки трассировки : " . ($hasTrace ? 'ЕСТЬ (лишнее)' : 'нет') . "\n";
    echo "  строк в файле      : " . count(array_filter(explode("\n", trim($out)))) . "\n\n";

    if (!$hasUa) {
        $fails++;
        echo "FAIL: User-Agent не попал в лог — точечная нотация не сработала\n\n";
    }
    if ($hasOther || $hasCookie || $hasTrace) {
        $fails++;
        echo "FAIL: кроме User-Agent в лог попало лишнее\n\n";
    }
    if (!$hasBlock) {
        $fails++;
        echo "FAIL: строка блокировки потерялась\n\n";
    }

    // ===============================================================
    // 3c. В CLI HTTP_USER_AGENT отсутствует. ArrayHelper::filter() при
    //     отсутствующем ключе молча пропускает правило (continue 2), поэтому
    //     контекст-записи не будет вовсе — и это НЕ ошибка конфигурации.
    // ===============================================================
    echo "### 3c. Консольный запуск: HTTP_USER_AGENT отсутствует\n\n";

    $out = runLog([
        'categories' => ['webguard'],
        'logVars'    => ['_SERVER.HTTP_USER_AGENT'],
    ], 0, ['REMOTE_ADDR' => '127.0.0.1']);   // $_SERVER есть, UA нет
    echo $out;

    $hasBlock = strpos($out, 'GEOBLOCK_DE: Blocked') !== false;
    $hasEmpty = strpos($out, '$_SERVER =') !== false;

    echo "  строка блокировки   : " . ($hasBlock ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  пустая контекст-запись : " . ($hasEmpty ? 'ЕСТЬ (лишнее)' : 'нет') . "\n";
    echo "  строк в файле       : " . count(array_filter(explode("\n", trim($out)))) . "\n\n";

    if (!$hasBlock) {
        $fails++;
        echo "FAIL: строка блокировки потерялась в консоли\n\n";
    }
    if ($hasEmpty) {
        $fails++;
        echo "FAIL: появилась пустая контекст-запись\n\n";
    }

    // ===============================================================
    // 3d. User-Agent в КАЖДОЙ строке — через callback 'prefix'.
    //
    // Вариант 3b печатает UA отдельной контекст-записью с категорией
    // 'application'. Если хочется видеть UA рядом с самим событием (удобнее
    // для grep и сортировки), его подставляет getMessagePrefix(): свойство
    // 'prefix' перебивает штатный "[ip][user][session]".
    // ===============================================================
    echo "### 3d. User-Agent в каждой строке: 'prefix' => function (\$message)\n\n";

    // Колбэк повторяет то, что владелец положит в конфиг. Обязательно с
    // проверкой наличия ключа: в консоли HTTP_USER_AGENT не существует, и без
    // isset() каждая строка лога получит предупреждение о неопределённом индексе.
    $uaPrefix = function ($message) {
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '-';
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '-';

        return '[' . $ip . '][' . $ua . '] ';
    };

    $out = runLog([
        'categories' => ['webguard'],
        'logVars'    => [],
        'prefix'     => $uaPrefix,
    ], 0);
    echo $out;

    $hasUa     = strpos($out, '[48.102.3.40][Mozilla/5.0 (probe)]') !== false;
    $hasBlock  = strpos($out, 'GEOBLOCK_DE: Blocked') !== false;
    $hasDump   = strpos($out, '$_SERVER') !== false;

    echo "  строка блокировки   : " . ($hasBlock ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  User-Agent в строке : " . ($hasUa ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  дамп суперглобалов  : " . ($hasDump ? 'ЕСТЬ (лишнее)' : 'нет') . "\n";
    echo "  строк в файле       : " . count(array_filter(explode("\n", trim($out)))) . "\n\n";

    if (!$hasUa || !$hasBlock) {
        $fails++;
        echo "FAIL: UA не попал в строку события\n\n";
    }
    if ($hasDump) {
        $fails++;
        echo "FAIL: вместе с UA вернулся дамп суперглобалов\n\n";
    }

    // В консоли UA нет: колбэк обязан деградировать без предупреждений.
    echo "  -- то же в консоли (HTTP_USER_AGENT отсутствует) --\n\n";

    $prev = error_reporting(E_ALL);
    $out  = runLog([
        'categories' => ['webguard'],
        'logVars'    => [],
        'prefix'     => $uaPrefix,
    ], 0, ['REMOTE_ADDR' => '127.0.0.1']);

    error_reporting($prev);
    echo $out;

    $consoleOk = strpos($out, '[127.0.0.1][-]') !== false
        && strpos($out, 'Undefined index') === false
        && strpos($out, 'Undefined array key') === false;

    echo "\n  подстановка без предупреждений : " . ($consoleOk ? 'да' : 'НЕТ') . "\n\n";

    if (!$consoleOk) {
        $fails++;
        echo "FAIL: в консоли колбэк даёт предупреждение или пустой префикс\n\n";
    }

    // ===============================================================
    // 4. Побочный эффект: categories => ['webguard'] глушит ВСЁ остальное,
    //    включая ошибки приложения. Проверяем, что это осознанный выбор.
    // ===============================================================
    echo "### 4. Что теряется при categories => ['webguard']\n\n";

    $file = $tmp . '/mixed.log';
    @unlink($file);

    $_GET = [];
    $_POST = [];
    $_FILES = [];
    $_COOKIE = [];
    $_SESSION = [];
    $_SERVER = [];

    $logger = new Logger();
    $logger->traceLevel = 0;

    $dispatcher = new Dispatcher([
        'logger'  => $logger,
        'targets' => [[
            'class'      => 'yii\log\FileTarget',
            'logFile'    => $file,
            'levels'     => ['error', 'warning', 'info'],
            'categories' => ['webguard'],
            'logVars'    => [],
        ]],
    ]);

    $logger->log('GEOBLOCK_DE: Blocked', Logger::LEVEL_INFO, 'webguard');
    $logger->log('Что-то сломалось в приложении', Logger::LEVEL_ERROR, 'application');
    $logger->flush(true);

    $out = is_file($file) ? file_get_contents($file) : '';
    echo $out;

    $keptBlock = strpos($out, 'GEOBLOCK_DE') !== false;
    $keptApp   = strpos($out, 'Что-то сломалось') !== false;
    $appEntry  = strpos($out, '[application]') !== false;

    echo "  запись webguard    : " . ($keptBlock ? 'ЕСТЬ' : 'НЕТ') . "\n";
    echo "  запись application : " . ($keptApp ? 'ЕСТЬ' : 'нет (отфильтрована)') . "\n";
    echo "  контекст-запись [application] : " . ($appEntry ? 'ЕСТЬ' : 'нет') . "\n\n";

    if (!$keptBlock) {
        $fails++;
        echo "FAIL: запись webguard потерялась\n\n";
    }

    echo "  ВЫВОД: categories => ['webguard'] отсекает и ошибки приложения\n";
    echo "  (в том числе от самого пакета — Yii::error в Logger::event).\n";
    echo "  Владельцу, который хочет видеть только блокировки, это подходит;\n";
    echo "  если нужны и ошибки — добавьте 'application' и/или категорию\n";
    echo "  пакета, но тогда вернутся чужие записи.\n\n";

    // ===============================================================
    // 5. Где задавать traceLevel: в КОМПОНЕНТЕ log, а не в target.
    //
    // Это ключевая тонкость: traceLevel — свойство yii\log\Logger (доступно
    // через компонент log), а НЕ yii\log\Target. Внутри target'а это опечатка.
    // ===============================================================
    echo "### 5. Где задавать traceLevel\n\n";

    // 5a. В компоненте log — так это делает шаблон advanced.
    $file = $tmp . '/place-component.log';
    @unlink($file);

    $loggerA = new Logger();
    $dispA = new Dispatcher([
        'logger'     => $loggerA,
        'traceLevel' => 3,               // ← свойство КОМПОНЕНТА log
        'targets'    => [[
            'class'      => 'yii\log\FileTarget',
            'logFile'    => $file,
            'levels'     => ['info'],
            'categories' => ['webguard'],
            'logVars'    => [],
        ]],
    ]);
    emit($loggerA);
    $loggerA->flush(true);

    $outA   = is_file($file) ? file_get_contents($file) : '';
    $traceA = strpos(str_replace('\\', '/', $outA), 'in C:/DSH') !== false;

    echo "  компонент log, traceLevel = 3 : трассировка " . ($traceA ? 'ЕСТЬ' : 'нет') . "\n";

    if (!$traceA) {
        $fails++;
        echo "  FAIL: ожидалась трассировка при traceLevel = 3\n";
    }

    // 5b. То же, но traceLevel = 0 — трассировки быть не должно.
    $file = $tmp . '/place-component-zero.log';
    @unlink($file);

    $loggerB = new Logger();
    $dispB   = new Dispatcher([
        'logger'     => $loggerB,
        'traceLevel' => 0,
        'targets'    => [[
            'class'      => 'yii\log\FileTarget',
            'logFile'    => $file,
            'levels'     => ['info'],
            'categories' => ['webguard'],
            'logVars'    => [],
        ]],
    ]);
    emit($loggerB);
    $loggerB->flush(true);

    $outB   = is_file($file) ? file_get_contents($file) : '';
    $traceB = strpos(str_replace('\\', '/', $outB), 'in C:/DSH') !== false;

    echo "  компонент log, traceLevel = 0 : трассировка " . ($traceB ? 'ЕСТЬ' : 'нет') . "\n";
    echo "  строк в файле                 : "
        . count(array_filter(explode("\n", trim($outB)))) . "\n";

    if ($traceB) {
        $fails++;
        echo "  FAIL: трассировка осталась при traceLevel = 0\n";
    }

    // 5c. ВНУТРИ target — так делать нельзя.
    echo "\n  попытка задать traceLevel внутри target:\n";

    $file = $tmp . '/place-target.log';
    @unlink($file);

    try {
        $loggerC = new Logger();
        new Dispatcher([
            'logger'  => $loggerC,
            'targets' => [[
                'class'      => 'yii\log\FileTarget',
                'logFile'    => $file,
                'levels'     => ['info'],
                'categories' => ['webguard'],
                'logVars'    => [],
                'traceLevel' => 0,       // ← НЕ свойство Target
            ]],
        ]);

        echo "    исключения не было (неожиданно)\n";
        $fails++;
    } catch (\Throwable $e) {
        echo "    " . get_class($e) . "\n";
        echo "    " . $e->getMessage() . "\n";
        echo "    → traceLevel живёт в yii\\log\\Logger (компонент log),\n";
        echo "      а не в target'е: внутри target'а это опечатка.\n";
    }

    echo "\n";

    // ===============================================================
    // 6. Трассировка глобальна: её нельзя убрать у одного таргета.
    //
    // Трассировка записывается В САМО СООБЩЕНИЕ в момент log(), до всякой
    // фильтрации, а formatMessage() печатает её без условий. Значит один
    // target не может её «не показывать» — только все сразу.
    // ===============================================================
    echo "### 6. Можно ли убрать трассировку только у одного таргета\n\n";

    $fileOne = $tmp . '/global-one.log';
    $fileTwo = $tmp . '/global-two.log';
    @unlink($fileOne);
    @unlink($fileTwo);

    $loggerG = new Logger();
    $dispG   = new Dispatcher([
        'logger'     => $loggerG,
        'traceLevel' => 2,
        'targets'    => [
            'one' => [
                'class'      => 'yii\log\FileTarget',
                'logFile'    => $fileOne,
                'levels'     => ['info'],
                'categories' => ['webguard'],
                'logVars'    => [],
            ],
            'two' => [
                'class'      => 'yii\log\FileTarget',
                'logFile'    => $fileTwo,
                'levels'     => ['info'],
                'categories' => ['webguard'],
                'logVars'    => [],
            ],
        ],
    ]);
    emit($loggerG);
    $loggerG->flush(true);

    $oneA = is_file($fileOne) ? file_get_contents($fileOne) : '';
    $twoA = is_file($fileTwo) ? file_get_contents($fileTwo) : '';
    $tOne = strpos(str_replace('\\', '/', $oneA), 'in C:/DSH') !== false;
    $tTwo = strpos(str_replace('\\', '/', $twoA), 'in C:/DSH') !== false;

    echo "  target 'one': трассировка " . ($tOne ? 'ЕСТЬ' : 'нет') . "\n";
    echo "  target 'two': трассировка " . ($tTwo ? 'ЕСТЬ' : 'нет') . "\n";
    echo "  → трассировка пишется в САМО сообщение при log() и попадает во все\n";
    echo "    таргеты. Убрать её у одного таргета штатными средствами нельзя:\n";
    echo "    либо traceLevel = 0 (глобально), либо свой target с\n";
    echo "    переопределённым formatMessage().\n\n";

    if (!$tOne || !$tTwo) {
        $fails++;
        echo "FAIL: ожидалась трассировка в обоих таргетах\n\n";
    }

    // Чистка.
    foreach (glob($tmp . '/*.log') as $f) {
        @unlink($f);
    }
    @rmdir($tmp);

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
