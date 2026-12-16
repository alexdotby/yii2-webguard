<?php

/**
 * Диагностика подключения WebGuard.
 *
 * Отвечает на вопрос «почему команды не видны» без чтения стеков:
 *   yii webguard/doctor
 *
 * Проверяет: загружены ли классы, зарегистрирован ли алиас, есть ли
 * компонент 'webguard', подхватились ли настройки, настроен ли nginx.
 *
 * @package alexdotby\webguard\Console
 */

namespace alexdotby\webguard\Console;

use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Nginx\NginxSync;
use alexdotby\webguard\Guard\CustomRuleGuard;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\BotCache;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Webguard;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

class DoctorController extends Controller
{
    /**
     * Проверяет подключение пакета и подсказывает, что исправить.
     *
     * @return int
     */
    public function actionIndex()
    {
        $problems = [];

        // --- 1. Классы пакета -------------------------------------------------
        $this->stdout("1. Классы пакета\n", Console::FG_YELLOW);

        $classes = [
            Webguard::class,
            'alexdotby\webguard\Console\CleanController',
            'alexdotby\webguard\Console\SyncNginxController',
            Settings::class,
            'alexdotby\webguard\Service\Nginx\NginxSync',
        ];

        foreach ($classes as $class) {
            $ok = class_exists($class);
            $this->line($ok, $class);
            if (!$ok) {
                $problems[] = "Класс {$class} не загружается: проверьте, что пакет установлен "
                    . 'и выполнен composer dump-autoload.';
            }
        }

        // Версия yii2 и, на старых версиях, состояние куки _bypass. Свойство
        // yii\web\Cookie::$sameSite появилось в 2.0.21, поэтому на 2.0.13–2.0.20
        // BypassCookie работает по «ручной» ветке — именно там кука терялась,
        // если её значение не было подписано так, как ждёт Request::loadCookies().
        $this->printYiiVersion();

        // --- 2. Алиас ---------------------------------------------------------        $this->stdout("\n2. Алиас пути\n", Console::FG_YELLOW);

        $alias = '@' . str_replace('\\', '/', 'alexdotby\webguard');
        $path = Yii::getAlias($alias, false);
        $this->line($path !== false, $alias . ' => ' . var_export($path, true));

        if ($path === false) {
            $problems[] = "Алиас {$alias} не зарегистрирован. Обычно его ставит "
                . 'Webguard::bootstrap(); проверьте, что bootstrap => [..., \'webguard\'] '
                . 'добавлен в конфиг и компонент \'webguard\' объявлен в components.';
        }

        // --- 3. Компонент и модуль -------------------------------------------
        $this->stdout("\n3. Компонент и модуль\n", Console::FG_YELLOW);

        $hasComponent = Yii::$app->has('webguard');
        $this->line($hasComponent, "components['webguard']");

        if (!$hasComponent) {
            $problems[] = "В конфиге нет components['webguard'] => ['class' => '\\alexdotby\\webguard\\Webguard']. "
                . 'Без него bootstrap => [\'webguard\'] подхватит одноимённый МОДУЛЬ, '
                . 'который не вызывает Webguard::bootstrap(), и сервисы не зарегистрируются.';
        }

        $module = Yii::$app->getModule('webguard');
        $this->line($module !== null, 'modules[webguard] => ' . ($module !== null ? get_class($module) : 'null'));

        if ($module !== null) {
            $ns = $module->controllerNamespace;
            $this->line(true, 'controllerNamespace = ' . var_export($ns, true));

            if (strpos((string) $ns, '\\Console') === false) {
                $problems[] = "controllerNamespace модуля ({$ns}) не указывает на консольные "
                    . 'контроллеры. Ожидается alexdotby\\webguard\\Console. Скорее всего в консольном '
                    . 'конфиге объявлен админ-модуль (WebguardAdminModule) вместо yii\\base\\Module.';
            }

            try {
                $controllerPath = $module->getControllerPath();
                $this->line(true, 'controllerPath = ' . $controllerPath);
            } catch (\Exception $e) {
                $this->line(false, 'getControllerPath(): ' . $e->getMessage());
                $problems[] = 'Не удалось определить каталог контроллеров: ' . $e->getMessage();
            }
        } else {
            $problems[] = "Модуль 'webguard' не зарегистрирован. Пакет регистрирует его сам "
                . 'при bootstrap, но только в консольном приложении.';
        }

        // ACL админки: частая причина «403 на /webguard для всех».
        $this->printAdminAcl($problems);

        // --- 4. Настройки ------------------------------------------------------
        $this->stdout("\n4. Настройки\n", Console::FG_YELLOW);

        // Откуда взялись настройки. После того как params['webguard'] стало
        // СЛИВАТЬСЯ с дефолтами пакета, счётчик ключей сам по себе ничего не
        // доказывает: 67 ключей получаются и без params. Поэтому отдельно
        // показываем наличие params['webguard'] и переопределённые ключи.
        $paramsWg = isset(Yii::$app->params['webguard']) ? Yii::$app->params['webguard'] : null;

        $pkgFile     = dirname(__DIR__, 2) . '/config/webguard.php';
        $pkgDefaults = is_file($pkgFile) ? require $pkgFile : [];
        if (!is_array($pkgDefaults)) {
            $pkgDefaults = [];
        }

        if ($paramsWg === null) {
            $this->line(false, "params['webguard'] НЕ задан — работают только дефолты пакета");
            $this->stdout(
                "     Ваши переопределения не применяются.\n"
                . "     Частая причина: правки внесены в vendor/.../config/webguard.php —\n"
                . "     composer update их стирает. Задавайте настройки в params-local.php\n"
                . "     (README §5 «Где хранить настройки»).\n",
                Console::FG_YELLOW
            );
        } elseif (!is_array($paramsWg)) {
            $this->line(false, "params['webguard'] задан, но это не массив: " . gettype($paramsWg));
            $problems[] = "params['webguard'] должен быть массивом вида ['ключ' => значение].";
        } else {
            $this->line(true, "params['webguard'] задан: ключей " . count($paramsWg));

            $diff = [];
            foreach ($paramsWg as $k => $v) {
                if (!array_key_exists($k, $pkgDefaults) || $pkgDefaults[$k] !== $v) {
                    $diff[$k] = $v;
                }
            }

            if ($diff === []) {
                $this->stdout(
                    "     значения совпадают с дефолтами пакета — фактических переопределений нет\n",
                    Console::FG_GREY
                );
            } else {
                $this->stdout('     переопределяют дефолты: ' . count($diff) . " ключ(ей)\n");
                foreach ($diff as $k => $v) {
                    $this->stdout('       ' . $k . ' = ' . self::shorten($v) . "\n");
                }
            }

            $unknown = array_diff(array_keys($paramsWg), array_keys($pkgDefaults));
            if ($unknown !== []) {
                $this->stdout(
                    '     неизвестные ключи (опечатка? игнорируются): '
                    . implode(', ', array_slice($unknown, 0, 10)) . "\n",
                    Console::FG_YELLOW
                );
            }
        }

        try {
            /** @var Settings $settings */
            $settings = Yii::$container->get(Settings::class);
            $all = $settings->all();
            $this->line($all !== [], 'итоговых ключей настроек: ' . count($all));

            if ($all === []) {
                $problems[] = 'Настройки пусты: ни params[\'webguard\'], ни config/webguard.php '
                    . 'пакета не найдены.';
            } else {
                $this->line(true, 'block_http_status = ' . $settings->int('block_http_status', 0));
                $this->line(true, 'geoblock_enabled = ' . var_export($settings->bool('geoblock_enabled'), true));
                $this->line(true, 'captcha_enabled = ' . var_export($settings->bool('captcha_enabled'), true));
                $this->line(true, 'geoblock_sync_server = ' . var_export($settings->bool('geoblock_sync_server'), true));
            }

            // Оверрайды из БД имеют НАИВЫСШИЙ приоритет: Settings::all()
            // накладывает строки таблицы webguard_setting ПОВЕРХ defaults.
            // Поэтому значение, сохранённое в админке, перебивает params —
            // и правка в params-local.php «не действует», пока оверрайд жив.
            $this->printDbOverrides($settings, $problems);
            $this->printCustomRules($settings, $problems);
        } catch (\Exception $e) {
            $this->line(false, 'Settings: ' . $e->getMessage());
            $problems[] = 'Не удалось создать Settings: ' . $e->getMessage();
        }

        // --- 5. БД и кэш -------------------------------------------------------
        $this->stdout("\n5. БД и кэш\n", Console::FG_YELLOW);

        $this->line(Yii::$app->has('db'), "компонент 'db'");
        if (Yii::$app->has('db')) {
            try {
                $exists = Yii::$app->db->schema->getTableSchema('{{%webguard_log}}', true) !== null;
                $this->line($exists, 'таблица webguard_log');
                if (!$exists) {
                    $problems[] = 'Таблица webguard_log не найдена: выполните '
                        . 'yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations';
                }
            } catch (\Exception $e) {
                $this->line(false, 'проверка таблицы: ' . $e->getMessage());
            }
        } else {
            $problems[] = "Нет компонента 'db' — команда webguard/clean не сможет чистить журнал.";
        }

        $this->line(Yii::$app->getCache() !== null, "компонент 'cache'");
        if (Yii::$app->getCache() === null) {
            $problems[] = "Нет компонента 'cache' — кэш проверок ботов работать не будет.";
        }

        // Как выглядит лог 'webguard' в файле: шумные настройки не ошибка, но
        // именно они превращают одну строку блокировки в дамп всего запроса.
        $this->printLogTargets();

        // --- 6. vendor/yiisoft/extensions.php ---------------------------------
        $this->stdout("\n6. Плагин composer\n", Console::FG_YELLOW);

        $vendorPath = Yii::getAlias('@vendor', false);
        $extFile = $vendorPath !== false ? $vendorPath . '/yiisoft/extensions.php' : null;
        $hasExt = $extFile !== null && is_file($extFile);

        $this->line($hasExt, 'vendor/yiisoft/extensions.php');
        if (!$hasExt) {
            $this->stdout(
                "     (не критично: пакет регистрирует алиас и сам,\n"
                . "      но yii2-composer обычно создаёт этот файл)\n",
                Console::FG_GREY
            );
        }

        // --- 7. Синхронизация nginx -------------------------------------------
        $this->printSyncStatus($problems);

        // --- Итог --------------------------------------------------------------
        $this->stdout("\n" . str_repeat('=', 60) . "\n");

        if ($problems === []) {
            $this->stdout("Проблем не найдено: подключение корректно.\n", Console::FG_GREEN);
            $this->stdout("Доступные команды: yii webguard/clean, yii webguard/sync-nginx\n");

            return ExitCode::OK;
        }

        $this->stdout('Найдено проблем: ' . count($problems) . "\n\n", Console::FG_RED);
        foreach ($problems as $i => $p) {
            $this->stdout(($i + 1) . ') ' . $p . "\n\n", Console::FG_RED);
        }

        return ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Проверяет ACL админки WebGuard.
     *
     * Типовая ловушка: `allowedRoles => ['admin']` (значение по умолчанию),
     * но в модели пользователя нет свойства `role` и не настроен RBAC.
     * Тогда `User::can()` всегда возвращает false (проверено на yii2 2.0.18),
     * и админка отдаёт 403 ЛЮБОМУ — включая настоящего администратора.
     *
     * Особенность: проверять имеет смысл только в web-приложении, где есть
     * компонент user с загруженной identity. В CLI пользователь — гость,
     * поэтому о роли судить нельзя; в этом случае проверяем лишь RBAC.
     *
     * @param string[] $problems
     * @return void
     */
    protected function printAdminAcl(array &$problems)
    {
        $module = Yii::$app->getModule('webguard');

        if ($module === null || !method_exists($module, 'explainAcl')) {
            return; // админ-модуль не объявлен — проверять нечего
        }

        $acl = $module->explainAcl();

        $this->stdout("\n3a. Доступ к админке (ACL)\n", Console::FG_YELLOW);

        if ($acl['roles'] === []) {
            $this->line(true, 'allowedRoles = [] — модуль доступ не ограничивает '
                . '(контроль на приложении)');

            return;
        }

        $this->line(true, 'allowedRoles = ' . json_encode($acl['roles'], JSON_UNESCAPED_UNICODE));
        $this->line(true, 'RBAC (authManager/accessChecker): ' . ($acl['hasRbac'] ? 'настроен' : 'нет'));

        if ($acl['hasRole'] === null) {
            $this->stdout(
                "     роль у текущего пользователя не проверить (в CLI пользователь — гость)\n",
                Console::FG_GREY
            );
        } else {
            $this->line($acl['hasRole'], 'у identity есть свойство role: '
                . ($acl['hasRole'] ? 'да' : 'НЕТ'));
        }

        if ($acl['ignorable']) {
            $this->stdout(
                "     !!! Ни один способ проверки не сработает: свойства role нет,\n"
                . "     RBAC не настроен -> /webguard отдаст 403 ВСЕМ.\n"
                . "     Исправьте одно из двух:\n"
                . "       'allowedRoles' => []            // контроль оставить приложению\n"
                . "       'allowedRoles' => ['admin']     // и добавить свойство role\n"
                . "                                       // или настроить authManager\n",
                Console::FG_RED
            );

            $problems[] = 'ACL админки не может пропустить никого: allowedRoles = '
                . json_encode($acl['roles'], JSON_UNESCAPED_UNICODE)
                . ', но у identity нет свойства role и authManager не настроен. '
                . 'Задайте allowedRoles => [] или настройте роль/RBAC.';
        }
    }

    /**
     * Печатает состояние синхронизации nginx.
     *
     * Отвечает на вопрос «почему sync-nginx пишет “Синхронизация выключена”».
     * Сообщение печатается, когда NginxSync::sync() вернул executed=false,
     * а это происходит при geoblock_sync_server = 0. Значение читается через
     * Settings, то есть с учётом оверрайдов и кэша — поэтому в отчёте оно
     * может расходиться с params.
     *
     * Дополнительно проверяем записываемость каталогов: без прав на запись
     * команда отработает, но файлы не создастся.
     *
     * @param string[] $problems
     * @return void
     */
    protected function printSyncStatus(array &$problems)
    {
        $this->stdout("\n7. Синхронизация nginx\n", Console::FG_YELLOW);

        try {
            /** @var Settings $settings */
            $settings = Yii::$container->get(Settings::class);
            $enabled  = $settings->bool('geoblock_sync_server');
        } catch (\Exception $e) {
            $this->line(false, 'Settings: ' . $e->getMessage());

            return;
        }

        $this->line($enabled, 'geoblock_sync_server = ' . var_export($enabled, true));

        // Сочетание «dryRun + синхронизация nginx» — ловушка: dryRun управляет
        // ТОЛЬКО PHP-конвейером, а nginx блокирует сам, отдавая статическую
        // страницу в обход PHP. Такие запросы не доходят до PHP, поэтому в
        // журнале БД их нет (пишутся только в файл nginx).
        $this->printDryRunSyncWarning($settings, $enabled, $problems);

        if (!$enabled) {
            $this->stdout(
                "     Именно поэтому sync-nginx отвечает «Синхронизация выключена».\n"
                . "     Значение берётся из Settings (params + оверрайды + кэш),\n"
                . "     поэтому сверьтесь с разделом 4: если там params говорит 1,\n"
                . "     а здесь false — виноват оверрайд в БД или устаревший кэш.\n",
                Console::FG_YELLOW
            );

            $problems[] = 'geoblock_sync_server = 0 в действующих настройках, '
                . 'поэтому sync-nginx ничего не записывает. Включите '
                . 'geoblock_sync_server = 1 (в params-local.php или в админке) '
                . 'и выполните yii webguard/clean --cache-only.';

            return;
        }

        // Проверяем пути, которые будет писать sync-файлы.
        try {
            $builder = Yii::$container->get(NginxConfigBuilder::class);
            $opts    = $builder->options();
        } catch (\Exception $e) {
            $this->line(false, 'не удалось получить пути: ' . $e->getMessage());

            return;
        }

        $paths = [
            'maps'        => $opts['mapsPath'],
            'location'    => $opts['confPath'],
            'block html'  => $opts['blockHtmlPath'],
            'log'         => $settings->string('geoblock_sync_log_path', ''),
        ];

        foreach ($paths as $label => $path) {
            $path = (string) $path;
            if ($path === '') {
                continue;
            }

            $dir = is_dir($path) ? $path : dirname($path);
            $dirWritable = is_dir($dir) && is_writable($dir);

            $this->line(
                $dirWritable,
                sprintf('%s: %s', $label, $path) . ($dirWritable ? '' : ' — каталог не доступен на запись')
            );

            if (!$dirWritable) {
                $problems[] = 'Каталог для ' . $label . ' не доступен на запись: ' . $dir
                    . '. Файлы nginx не будут созданы — проверьте владельца и права '
                    . '(см. README §6).';
            }
        }

        // Пути внутри веб-корня отдаются по HTTP: конфиг можно скачать снаружи.
        // Типовая причина — geoblock_sync_conf_path указал на frontend/config/.
        // ВАЖНО: 'block html' намеренно исключён — страница блокировки обязана
        // быть доступна по HTTP, иначе nginx не сможет её отдать.
        // Веб-корень берётся из @webroot; ключ webroot сюда НЕ передаётся —
        // это «каталог для страницы блокировки», а не документ-рут сайта.
        $this->printWebrootExposure([
            'maps'     => $opts['mapsPath'],
            'location' => $opts['confPath'],
            'log'      => $settings->string('geoblock_sync_log_path', ''),
        ], $problems);

        // Согласованность URI страницы блокировки с её файлом и наличие
        // привязки root в конфиге. Без этого рассинхрон даёт 404 на странице
        // блокировки, причём синхронизация отчитывается об успехе.
        $this->printBlockPageBinding($opts, $problems);

        // Журнал блокировок nginx: почему файл есть, а записей нет.
        $this->printBlockLogDiagnostics($opts, $problems);

        $this->stdout(
            "     exec() для nginx -t/reload: "
            . (NginxSync::execAllowedInCurrentApp() ? "разрешён\n" : "запрещён (только запись файлов)\n"),
            Console::FG_GREY
        );
    }

    /**
     * Показывает версию yii2 и состояние ручной ветки куки _bypass.
     *
     * Проверка нужна потому, что BypassCookie::set() выбирает реализацию по
     * наличию yii\web\Cookie::$sameSite: появилось только в yii2 2.0.21.
     * На 2.0.13–2.0.20 заголовок Set-Cookie формируется вручную, и значение
     * там обязано быть подписано — иначе Request::loadCookies() молча
     * отбрасывает куку, и посетитель после CAPTCHA_OK снова получает
     * блокировку, а события WHITELIST_COOKIE в журнале нет.
     *
     * @return void
     */
    protected function printYiiVersion()
    {
        $version = method_exists('Yii', 'getVersion') ? Yii::getVersion() : '';

        $this->stdout(
            '     yii2: ' . ($version !== '' ? $version : '(версия неизвестна)') . "\n",
            Console::FG_GREY
        );

        $sameSite = property_exists('yii\web\Cookie', 'sameSite');

        $this->stdout(
            '     ветка куки _bypass: '
            . ($sameSite
                ? "подпись делает Yii (Cookie-объект)\n"
                : "РУЧНОЙ заголовок Set-Cookie (yii < 2.0.21)\n"),
            $sameSite ? Console::FG_GREY : Console::FG_YELLOW
        );

        if (!$sameSite) {
            $this->stdout(
                "     На этой версии yii проверьте куку в DevTools → Application →\n"
                . "     Cookies. Значение _bypass должно быть ДЛИННОЙ строкой\n"
                . "     (hex + %3A), а не просто '1': голое '1' означает, что Yii\n"
                . "     отбросит куку при чтении, и после CAPTCHA_OK снова будет\n"
                . "     блокировка. Подробности — TROUBLESHOOTING, статья\n"
                . "     «Кука _bypass сбрасывается».\n",
                Console::FG_YELLOW
            );
        }
    }

    /**
     * Диагностика журнала блокировок nginx.
     *
     * Отвечает на жалобу «файл журнала создан, но пуст, хотя nginx блокирует».
     * Все утверждения ниже проверены на настоящем nginx 1.27.4
     * (стенд: tests/manual/nginx-lab/probe-nginx-log.py).
     *
     * 1. Файл создаёт САМ nginx — и при старте рабочего процесса, и при
     *    `nginx -t`. Файл появляется пустым до первого запроса, поэтому его
     *    наличие и нулевой размер НЕ доказывают, что записей не было.
     *    Замер: файла нет → старт рабочего процесса → файл есть, 0 байт.
     *
     * 2. `nginx -s reload` возвращает КОД 0, даже когда новый конфиг
     *    неприменим: `nginx -t` при этом падает (код 1), рабочий процесс
     *    пишет emerg в error.log и продолжает работать по СТАРОМУ конфигу.
     *    Отсюда «блокировка работает, а журнал пуст»: блокирует старая
     *    конфигурация, а строка access_log в новом файле ещё не действует.
     *    Синхронизация считает такой reload успешным.
     *
     * 3. `access_log` открывается РАБОЧИМ процессом. `nginx -t` выполняется
     *    в CLI (обычно от владельца сайта) и файл создаёт успешно; рабочий
     *    процесс под nginx/www-data писать в него не может. Тогда в
     *    error.log появляется отказ CreateFile().
     *
     * @param array<string, mixed> $opts
     * @param string[]             $problems
     * @return void
     */
    protected function printBlockLogDiagnostics(array $opts, array &$problems)
    {
        $this->stdout("\n7b. Журнал блокировок nginx\n", Console::FG_YELLOW);

        if (empty($opts['logBlocks'])) {
            $this->stdout(
                "     Логирование блокировок выключено (geoblock_sync_log_blocks = 0):\n"
                . "     в конфиге нет access_log, файл журнала не создаётся.\n",
                Console::FG_GREY
            );

            return;
        }

        $path = (string) $opts['logPath'];
        $this->line($path !== '', 'geoblock_sync_log_path = ' . var_export($path, true));

        if ($path === '') {
            $problems[] = 'geoblock_sync_log_path пуст, а логирование блокировок включено: '
                . 'access_log будет записан без пути. Задайте путь к журналу.';

            return;
        }

        $dir = dirname($path);
        $this->line(is_dir($dir), 'каталог журнала: ' . $dir);

        if (!is_file($path)) {
            $this->stdout(
                "     Файла журнала ещё нет.\n"
                . "     Он появится при старте рабочего процесса nginx, при `nginx -t`\n"
                . "     или при первой же блокировке.\n",
                Console::FG_GREY
            );

            return;
        }

        $size = (int) filesize($path);
        $this->stdout('     файл существует, размер: ' . $size . " байт\n", Console::FG_GREY);

        if ($size === 0) {
            $this->stdout(
                "     ПУСТОЙ ФАЙЛ — САМ ПО СЕБЕ НЕ ПРИЗНАК ПОЛОМКИ.\n"
                . "     nginx открывает access_log при старте рабочего процесса и при\n"
                . "     `nginx -t`, то есть файл появляется пустым до первого запроса.\n"
                . "     Записей может не быть по одной из причин:\n"
                . "       а) блокировок ещё не было — файл создан при старте nginx;\n"
                . "       б) рабочий процесс не перечитал конфиг (reload не применён);\n"
                . "       в) наш location-конфиг не подключён к server{} этого сайта;\n"
                . "       г) рабочий процесс не может открыть файл по правам.\n",
                Console::FG_YELLOW
            );
        }

        $this->printLogFreshnessHint($path, $opts);
        $this->printLogPermissionsHint($path);
        $this->printLogErrorLogHint($path, $problems);
    }

    /**
     * Сравнивает время правки конфига и время последней записи в журнал.
     *
     * Если конфиг новее журнала, рабочий процесс, скорее всего, ещё работает
     * по прежней конфигурации: строка access_log в файле есть, но nginx её
     * не применял. Проверено на nginx 1.27.4, что `nginx -s reload` при
     * неприменимом конфиге возвращает код 0 и оставляет старый конфиг
     * действующим — то есть синхронизация может отчитаться об успехе.
     *
     * @param string               $path
     * @param array<string, mixed> $opts
     * @return void
     */
    protected function printLogFreshnessHint($path, array $opts)
    {
        $confPath = (string) $opts['confPath'];

        if (!is_file($confPath)) {
            return;
        }

        $confTime = (int) @filemtime($confPath);
        $logTime  = (int) @filemtime($path);

        if ($confTime === 0 || $logTime === 0) {
            return;
        }

        $this->stdout(
            '     конфиг изменён : ' . date('Y-m-d H:i:s', $confTime) . "\n"
            . '     журнал изменён : ' . date('Y-m-d H:i:s', $logTime) . "\n",
            Console::FG_GREY
        );

        if ($confTime > $logTime) {
            $this->stdout(
                "     Конфиг НОВЕЕ журнала. Убедитесь, что nginx действительно\n"
                . "     применил конфигурацию: `nginx -s reload` возвращает код 0 даже\n"
                . "     тогда, когда новый конфиг не загрузился (проверено на nginx\n"
                . "     1.27.4) — рабочий процесс пишет отказ в error.log и продолжает\n"
                . "     работать по СТАРОЙ конфигурации.\n"
                . "     Проверьте, какой конфиг действует сейчас:\n"
                . "       nginx -T | grep -n 'access_log'\n"
                . "       php yii webguard/sync-nginx\n",
                Console::FG_YELLOW
            );
        }
    }

    /**
     * Подсказка по правам на файл журнала.
     *
     * ВАЖНО про is_writable(): она отвечает от имени ПОЛЬЗОВАТЕЛЯ PHP, а не
     * рабочего процесса nginx, которому (и только ему) нужно право записи в
     * access_log. На Plesk это разные пользователи. Поэтому «доступен на
     * запись» здесь НЕ означает, что nginx сможет писать, и наоборот. Здесь
     * показывается режим файла и владелец — по ним видно типовую ошибку,
     * когда `nginx -t` создал файл root:root 644.
     *
     * @param string $path
     * @return void
     */
    protected function printLogPermissionsHint($path)
    {
        $perms = @fileperms($path);
        if ($perms === false) {
            return;
        }

        $octal = substr(sprintf('%o', $perms), -4);
        $owner = @fileowner($path);
        $group = @filegroup($path);

        $ownerName = $owner !== false && function_exists('posix_getpwuid')
            ? $this->userName($owner)
            : ($owner !== false ? (string) $owner : '?');
        $groupName = $group !== false && function_exists('posix_getgrgid')
            ? $this->groupName($group)
            : ($group !== false ? (string) $group : '?');

        $this->stdout(
            '     права: ' . $octal . ' владелец: ' . $ownerName . ':' . $groupName . "\n",
            Console::FG_GREY
        );

        $this->stdout(
            "     Право записи нужно РАБОЧЕМУ процессу nginx (nginx/www-data), а не\n"
            . "     пользователю PHP и не тому, от кого выполняется синхронизация.\n"
            . "     Если `nginx -t` запускается от root, файл создаётся root:root 644 —\n"
            . "     и рабочий процесс писать в него не сможет. Тогда блокировка\n"
            . "     продолжит работать по СТАРОЙ конфигурации, а журнал останется пустым.\n",
            Console::FG_GREY
        );
    }

    /**
     * Имя пользователя по uid (если доступен posix).
     *
     * @param int $uid
     * @return string
     */
    protected function userName($uid)
    {
        $info = @posix_getpwuid($uid);

        return is_array($info) && isset($info['name']) ? (string) $info['name'] : (string) $uid;
    }

    /**
     * Имя группы по gid (если доступен posix).
     *
     * @param int $gid
     * @return string
     */
    protected function groupName($gid)
    {
        $info = @posix_getgrgid($gid);

        return is_array($info) && isset($info['name']) ? (string) $info['name'] : (string) $gid;
    }

    /**
     * Ищет в error.log nginx отказ открыть наш файл журнала.
     *
     * Это самая сильная улика и самая неочевидная. `nginx -t`, который
     * sync-nginx запускает перед reload, выполняется в CLI — обычно от
     * владельца сайта, — и файл создаётся успешно. Рабочий же процесс
     * работает под пользователем nginx/www-data и в чужой файл писать не
     * может.
     *
     * Тогда (проверено на nginx 1.27.4) `nginx -s reload` ВОЗВРАЩАЕТ КОД 0,
     * рабочий процесс пишет в error.log `CreateFile() ... failed` и
     * ПРОДОЛЖАЕТ работать по СТАРОМУ конфигу. Со стороны это выглядит ровно
     * как жалоба владельца: файл журнала создан, блокировка работает, а
     * записей нет.
     *
     * @param string   $path
     * @param string[] $problems
     * @return void
     */
    protected function printLogErrorLogHint($path, array &$problems)
    {
        $matches = [];

        foreach ($this->errorLogCandidates() as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }

            $tail = $this->readFileTail($file, 262144);
            if ($tail === '') {
                continue;
            }

            foreach (preg_split('/\r\n|\r|\n/', $tail) as $line) {
                if ($line === '' || stripos($line, 'failed') === false) {
                    continue;
                }

                // Интересуют отказы, связанные с нашим журналом или access_log.
                if (strpos($line, $path) === false && stripos($line, 'access_log') === false) {
                    continue;
                }

                $matches[] = ['file' => $file, 'line' => trim($line)];
            }
        }

        if ($matches === []) {
            return;
        }

        $this->stdout(
            "\n     В error.log nginx найдены отказы открыть журнал:\n",
            Console::FG_RED
        );

        foreach (array_slice($matches, -5) as $m) {
            $this->stdout('       ' . $m['line'] . "\n", Console::FG_RED);
            $this->stdout('       (' . $m['file'] . ")\n", Console::FG_GREY);
        }

        $this->stdout(
            "\n     Это объясняет симптом полностью. `nginx -t` создаёт файл от\n"
            . "     пользователя CLI (владелец сайта или root), а access_log\n"
            . "     открывает РАБОЧИЙ процесс под nginx/www-data. При этом\n"
            . "     `nginx -s reload` возвращает код 0 и НЕ переключает конфигурацию:\n"
            . "     старый процесс продолжает блокировать по прежним правилам,\n"
            . "     поэтому блокировка «работает», а журнал остаётся пустым.\n"
            . "     Лечение: перенести журнал туда, где писать может именно рабочий\n"
            . "     процесс (обычно /var/log/nginx/), либо выдать права группе nginx.\n",
            Console::FG_YELLOW
        );

        $problems[] = 'nginx не может открыть журнал блокировок ' . $path
            . ': в error.log найден отказ. Файл создаётся `nginx -t` от пользователя CLI, '
            . 'а access_log открывает рабочий процесс под другим пользователем. '
            . '`nginx -s reload` при этом возвращает код 0 и оставляет СТАРЫЙ конфиг — '
            . 'блокировка продолжает работать, а записи в журнал не идут. '
            . 'Перенесите журнал в каталог, доступный рабочему процессу '
            . '(например /var/log/nginx/), или выдайте права группе nginx.';
    }

    /**
     * Типовые места error.log на Plesk и Debian/Ubuntu.
     *
     * @return string[]
     */
    protected function errorLogCandidates()
    {
        $files = [
            '/var/log/nginx/error.log',
            '/var/log/nginx/error_log',
        ];

        foreach ([
            '/var/log/nginx/*error*.log',
            '/var/www/vhosts/*/logs/error_log',
            '/var/www/vhosts/system/*/logs/error_log',
        ] as $pattern) {
            $found = @glob($pattern);
            if (is_array($found)) {
                $files = array_merge($files, $found);
            }
        }

        return $files;
    }

    /**
     * Читает хвост файла: журналы бывают очень большими.
     *
     * @param string $file
     * @param int    $maxBytes
     * @return string
     */
    protected function readFileTail($file, $maxBytes)
    {
        $size = @filesize($file);
        if ($size === false || $size === 0) {
            return '';
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return '';
        }

        if ($size > $maxBytes) {
            @fseek($handle, $size - $maxBytes);
        }

        $data = @stream_get_contents($handle);
        @fclose($handle);

        return $data === false ? '' : $data;
    }

    /**
     * Показывает, как события 'webguard' выглядят в файловом логе Yii.
     *
     * Пакет пишет в штатный лог одну строку на событие
     * (`Yii::info($event . ': ' . $message, 'webguard')`). Но в файле рядом с
     * ней оказываются ДВЕ вещи, которых пакет не добавляет:
     *
     *   1. дамп $_GET/$_POST/$_FILES/$_COOKIE/$_SESSION/$_SERVER — это
     *      `yii\log\Target::$logVars` (по умолчанию все шесть). Выводится
     *      ОДНОЙ отдельной записью с категорией 'application' на каждый пакет
     *      сообщений, поэтому выглядит как «мусор после полезной строки»;
     *   2. строки «in .../Logger.php:103» — это `traceLevel` компонента log
     *      (`YII_DEBUG ? 3 : 0` в шаблоне advanced).
     *
     * Обе настройки — в ведении приложения, а не пакета, поэтому здесь только
     * диагностика: что именно попадёт в лог и как это убрать.
     *
     * @return void
     */
    protected function printLogTargets()
    {
        /** @var \yii\log\Dispatcher|null $log */
        $log = Yii::$app->has('log', true) ? Yii::$app->get('log', false) : null;

        if ($log === null || !isset($log->targets)) {
            $this->stdout(
                "     канал лога 'webguard': компонент log не настроен — события\n"
                . "     идут только в таблицу webguard_log (журнал в админке).\n",
                Console::FG_GREY
            );

            return;
        }

        $this->stdout("     канал лога 'webguard' (Yii::info):\n", Console::FG_GREY);

        $traceLevel = isset($log->traceLevel) ? (int) $log->traceLevel : 0;
        $found      = false;

        foreach ($log->targets as $name => $target) {
            if (!$this->targetHandlesCategory($target, 'webguard')) {
                continue;
            }

            $found = true;

            $logVars = property_exists($target, 'logVars') ? $target->logVars : [];
            $file    = property_exists($target, 'logFile') ? (string) $target->logFile : '';

            $this->stdout(
                '       ' . (is_string($name) ? $name : get_class($target))
                . ($file !== '' ? ' → ' . $file : '') . "\n",
                Console::FG_GREY
            );

            // Дамп суперглобалов — главный источник «лишнего».
            if ($logVars === []) {
                $this->stdout("         logVars = [] — дампа \$_GET/\$_COOKIE не будет\n", Console::FG_GREY);
            } else {
                $this->stdout(
                    '         logVars = ' . implode(', ', (array) $logVars)
                    . " — в лог попадёт ДАМП этих переменных\n",
                    Console::FG_YELLOW
                );
                $this->stdout(
                    "         чтобы оставить только строку события, задайте в этом\n"
                    . "         target: 'logVars' => []\n",
                    Console::FG_GREY
                );
            }

            if ($traceLevel > 0) {
                $this->stdout(
                    "         traceLevel = {$traceLevel} — к каждой строке добавятся\n"
                    . "         {$traceLevel} строки 'in .../файл.php:NN'. Для чистого лога\n"
                    . "         задайте 'traceLevel' => 0 ВНУТРИ КОМПОНЕНТА log\n"
                    . "         (в шаблонах Yii он равен YII_DEBUG ? 3 : 0).\n"
                    . "         ВНИМАНИЕ: это свойство компонента log, а НЕ target'а —\n"
                    . "         у yii\\log\\Target такого свойства нет, и попытка задать\n"
                    . "         его внутри target'а даёт UnknownPropertyException.\n",
                    Console::FG_YELLOW
                );
            }
        }

        if (!$found) {
            $this->stdout(
                "       ни один target не принимает категорию 'webguard' —\n"
                . "       события PHP попадут только в таблицу webguard_log.\n",
                Console::FG_GREY
            );
        }
    }

    /**
     * Принимает ли лог-таргет сообщения указанной категории.
     *
     * Повторяет правила yii\log\Target::filterMessages(): пустой categories
     * означает «любые», звёздочка в конце — совпадение по префиксу, а except
     * исключает категорию даже из разрешённых.
     *
     * @param object $target
     * @param string $category
     * @return bool
     */
    protected function targetHandlesCategory($target, $category)
    {
        $categories = property_exists($target, 'categories') ? (array) $target->categories : [];
        $except     = property_exists($target, 'except') ? (array) $target->except : [];

        $matched = $categories === [];

        foreach ($categories as $pattern) {
            if ($pattern === $category) {
                $matched = true;
                break;
            }

            $pattern = (string) $pattern;
            if ($pattern !== '' && substr($pattern, -1) === '*'
                && strpos($category, rtrim($pattern, '*')) === 0
            ) {
                $matched = true;
                break;
            }
        }

        if (!$matched) {
            return false;
        }

        foreach ($except as $pattern) {
            $pattern = (string) $pattern;
            $prefix  = rtrim($pattern, '*');

            if (($category === $pattern || $prefix !== $pattern)
                && strpos($category, $prefix) === 0
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Предупреждает о сочетании dryRun и включённой синхронизации с nginx.
     *
     * Это разные механизмы, и вместе они дают неожиданную картину:
     *
     *   - `Webguard::$dryRun` — флаг ТОЛЬКО PHP-конвейера: запрос не
     *     прерывается, вместо блокировки пишется событие DRYRUN_BLOCK;
     *   - сгенерированный конфиг nginx блокирует сам — `rewrite` на статическую
     *     HTML-страницу, вообще без обращения к PHP.
     *
     * Поэтому при включённой синхронизации посетитель увидит страницу
     * блокировки, хотя стоит `dryRun => true`, а в журнале БД этой блокировки
     * не будет (её пишет только nginx, в свой файл из
     * `geoblock_sync_log_path`). Ровно на это и жалуются как на «dryRun не
     * работает и лог пустой».
     *
     * @param Settings  $settings
     * @param bool      $syncEnabled
     * @param string[]  $problems
     * @return void
     */
    protected function printDryRunSyncWarning(Settings $settings, $syncEnabled, array &$problems)
    {
        if (!$syncEnabled) {
            return; // синхронизация выключена — конфликта нет
        }

        // Компонент может быть не объявлен (например, в консольном конфиге) —
        // тогда судить о dryRun нечем.
        $component = null;
        try {
            $component = Yii::$app->get('webguard', false);
        } catch (\Exception $e) {
            $component = null;
        }

        if ($component === null || !property_exists($component, 'dryRun')) {
            return;
        }

        if (!$component->dryRun) {
            return;
        }

        $logPath = (string) $settings->string('geoblock_sync_log_path', '');

        $this->stdout(
            "     !!! ВНИМАНИЕ: dryRun = true ВМЕСТЕ с geoblock_sync_server = true.\n"
            . "     dryRun управляет ТОЛЬКО PHP: он не прерывает запросы и пишет\n"
            . "     событие DRYRUN_BLOCK. Но nginx блокирует сам — rewrite на\n"
            . "     статическую страницу, минуя PHP.\n"
            . "     Итог: посетители увидят страницу блокировки, а в журнале БД\n"
            . "     этих блокировок НЕ будет (nginx пишет их только в файл"
            . ($logPath !== '' ? " " . $logPath : '') . ").\n"
            . "     Для чистого dry-run: geoblock_sync_server = 0.\n",
            Console::FG_RED
        );

        $problems[] = 'dryRun = true включён одновременно с geoblock_sync_server = true. '
            . 'Сгенерированный конфиг nginx блокирует запросы сам, до PHP, поэтому '
            . 'dryRun их не увидит, а в журнале БД блокировок не будет (только файл '
            . ($logPath !== '' ? $logPath : 'geoblock_sync_log_path') . '). '
            . 'На время dry-run выключите geoblock_sync_server.';
    }

    /**
     * Предупреждает, если конфиги nginx лежат внутри веб-корня.
     *
     * Файлы в document root отдаются веб-сервером как статика: конфиг с
     * путями, доменами и IP можно просто скачать по HTTP. Проверка нужна
     * потому, что путь по умолчанию — /etc/nginx/..., но его часто меняют
     * на каталог рядом с приложением (например, frontend/config/).
     *
     * ВАЖНО: веб-корень берётся ТОЛЬКО из алиаса @webroot. Ключ `webroot` для
     * этого НЕ годится, хотя раньше подставлялся сюда: он означает «каталог
     * для страницы блокировки» и в боевой настройке указывает на
     * frontend/config/webguard, тогда как документ-рут сайта — frontend/web.
     *
     * Из-за подмены получалось сразу две ошибки:
     *   - ЛОЖНОЕ срабатывание: maps/location в frontend/config/webguard
     *     объявлялись доступными по HTTP, хотя nginx отдаёт из этого каталога
     *     только один URI (`location = /webguard-blocked.html`), и конфиги
     *     снаружи не читаются;
     *   - СЛЕПОЕ ПЯТНО: настоящий документ-рут не проверялся вовсе — реальный
     *     файл вроде frontend/web/docs/webguard-block.log оставался незамеченным.
     *
     * В CLI алиас @webroot не определён (его ставит только yii\web\Application),
     * поэтому проверка честно сообщает, что пропущена, и подсказывает, как её
     * включить. Молчаливое «всё чисто» здесь было бы ложью.
     *
     * @param array<string, string> $paths
     * @param string[]              $problems
     * @return void
     */
    protected function printWebrootExposure(array $paths, array &$problems)
    {
        $webroot = '';

        try {
            $alias = Yii::getAlias('@webroot', false);
            if (is_string($alias)) {
                $webroot = $alias;
            }
        } catch (\Exception $e) {
            $webroot = '';
        }

        if ($webroot === '') {
            $this->stdout(
                "     веб-корень неизвестен (@webroot не задан) — проверка путей\n"
                . "     на доступность по HTTP пропущена. Чтобы включить её,\n"
                . "     задайте алиас в конфиге консольного приложения:\n"
                . "         Yii::setAlias('@webroot', dirname(__DIR__) . '/web');\n",
                Console::FG_GREY
            );

            return;
        }

        $webroot = rtrim(str_replace('\\', '/', $webroot), '/');

        foreach ($paths as $label => $path) {
            $path = str_replace('\\', '/', (string) $path);
            if ($path === '' || strpos($path, $webroot . '/') !== 0) {
                continue;
            }

            $this->line(
                false,
                sprintf('%s: %s — лежит внутри веб-корня (%s)', $label, $path, $webroot)
            );

            $problems[] = 'Путь для ' . $label . ' находится внутри веб-корня: ' . $path
                . '. Такой файл отдаётся по HTTP и может быть скачан снаружи. '
                . 'Перенесите его за пределы document root (рекомендуется /etc/nginx/) '
                . 'или закройте каталог в nginx (location ^~ ... { deny all; }).';
        }
    }

    /**
     * Проверяет привязку страницы блокировки: URI, root и файл на диске.
     *
     * Отвечает на вопрос «почему rewrite на страницу блокировки отдаёт 404».
     * Проверяется РЕАЛЬНЫЙ файл `geoblock_sync_conf_path`, а не то, что
     * сгенерировал бы текущий код: иначе диагностика была бы бесполезна —
     * она всегда подтверждала бы сама себя и не заметила бы устаревший
     * конфиг, записанный прежней версией пакета.
     *
     * Без `location = <uri> { root <каталог>; }` nginx ищет страницу
     * относительно root САЙТА, и при расхождении путей отдаёт 404 — при этом
     * синхронизация отчитывается об успехе.
     *
     * Отдельно проверяется, что в файле НЕТ `alias`: в location, где URI был
     * переписан rewrite'ом, nginx запрещает alias и пишет в лог
     * `"alias" cannot be used in location ... where URI was rewritten`.
     *
     * Права на каталог здесь НЕ проверяются: это уже делает раздел 7
     * (там же выводится blockHtmlPath).
     *
     * Метод ничего не бросает: он вызывается из диагностики.
     *
     * @param array<string, mixed> $opts Полный набор параметров генератора
     * @param string[]             $problems
     * @return void
     */
    protected function printBlockPageBinding(array $opts, array &$problems)
    {
        $this->stdout("\n7a. Страница блокировки (URI -> файл)\n", Console::FG_YELLOW);

        if (empty($opts['blockPage'])) {
            $this->stdout(
                "     Страница блокировки выключена (geoblock_sync_block_page = 0):\n"
                . "     отдаётся return <status>, статический файл не нужен.\n",
                Console::FG_GREY
            );

            return;
        }

        $confPath = (string) $opts['confPath'];
        $path     = (string) $opts['blockHtmlPath'];
        $uri      = (string) $opts['blockHtmlUri'];
        $root     = (string) $opts['blockHtmlRoot'];

        $this->line($uri !== '' && $uri[0] === '/', 'blockHtmlUri = ' . var_export($uri, true));
        $this->line($root !== '', 'blockHtmlRoot = ' . var_export($root, true));
        $this->line($path !== '', 'blockHtmlPath = ' . var_export($path, true));

        // Инвариант nginx: файл, который мы пишем, и есть root + URI.
        $consistent = $path === $root . $uri;
        $this->line($consistent, 'согласованность: blockHtmlPath = blockHtmlRoot + blockHtmlUri');

        if (!$consistent) {
            $problems[] = 'Рассинхрон страницы блокировки: blockHtmlPath (' . $path
                . ') не равен blockHtmlRoot . blockHtmlUri (' . $root . ' + ' . $uri
                . '). nginx будет искать файл не там, куда он записан.';
        }

        if (!is_file($confPath)) {
            $this->stdout(
                "     Файл конфига ещё не создан: " . $confPath . "\n"
                . "     Выполните: php yii webguard/sync-nginx\n",
                Console::FG_YELLOW
            );

            $problems[] = 'Файл конфига nginx не найден: ' . $confPath
                . '. Синхронизация ещё не выполнялась — страница блокировки не '
                . 'будет отдаваться. Выполните: php yii webguard/sync-nginx';

            return;
        }

        $content = @file_get_contents($confPath);
        if ($content === false) {
            $this->line(false, 'файл не читается: ' . $confPath);

            $problems[] = 'Файл конфига nginx не читается: ' . $confPath
                . '. Проверьте права (диагностика не может проверить привязку '
                . 'страницы блокировки).';

            return;
        }

        $hasLocation = strpos($content, 'location = ' . $uri . ' {') !== false;
        $hasRoot     = strpos($content, 'root "' . $root . '";') !== false;
        $hasAlias    = strpos($content, 'alias "') !== false;

        $this->line($hasLocation, 'в файле есть location = ' . $uri . ' {');
        $this->line($hasRoot, 'в файле есть root "' . $root . '";');
        $this->line(!$hasAlias, 'alias отсутствует (после rewrite он запрещён nginx)');

        if ($hasAlias) {
            $problems[] = 'В файле ' . $confPath . ' используется alias в location, '
                . 'где URI был переписан rewrite\'ом. nginx запрещает это и пишет '
                . 'в лог `"alias" cannot be used in location ... where URI was '
                . 'rewritten`, а страница отдаёт 404. Перезапишите конфиг: '
                . 'php yii webguard/sync-nginx';

            return;
        }

        if ($hasLocation && $hasRoot) {
            return;
        }

        $problems[] = 'В файле ' . $confPath . ' нет привязки страницы блокировки '
            . 'к файлу (location = ' . $uri . ' { root "' . $root . '"; }). '
            . 'Страница будет искаться относительно root сайта, и при несовпадении '
            . 'путей nginx отдаст 404. Перезапишите конфиг: php yii webguard/sync-nginx';
    }

    /**
     * Печатает оверрайды настроек, сохранённые в БД (админка), и состояние кэша.
     *
     * Это ответ на вопрос «почему моя правка в params не действует».
     * Две независимые причины, и их важно различать:
     *
     *   1. В БД есть строка webguard_setting — Settings::all() накладывает её
     *      ПОВЕРХ defaults, поэтому значение из админки перебивает params.
     *   2. В КЭШЕ лежит устаревшая запись оверрайдов. Settings читает оверрайды
     *      через Yii::$app->cache, и до версии 1.0.1 ключ был константой
     *      с бесконечным TTL: правка params-local.php не инвалидировала кэш,
     *      и Settings продолжал отдавать старые значения. Проверено: params=1,
     *      таблица пуста, а Settings::bool() возвращал false.
     *
     * Метод ничего не бросает: до миграции таблицы может не быть.
     *
     * @param Settings $settings
     * @param string[] $problems
     * @return void
     */
    /**
     * Показывает кастомные правила блокировки и ругается на битые.
     *
     * Молча проигнорированное правило — худший вид ошибки в этой настройке:
     * в конфиге правило есть, защиты нет, и узнать об этом неоткуда. Поэтому
     * обо всём отброшенном сообщаем в problems.
     *
     * @param Settings $settings
     * @param string[] $problems
     * @return void
     */
    protected function printCustomRules(Settings $settings, array &$problems)
    {
        $rules     = $settings->array('custom_rules', []);
        $callbacks = $settings->array('custom_rules_callbacks', []);

        if ($rules === [] && $callbacks === []) {
            return; // правила не настроены — шума не добавляем
        }

        try {
            $guard = new CustomRuleGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(BotCache::class),
                Yii::$container->get(CaptchaService::class)
            );
            $active = $guard->rules();
            $activeCallbacks = $guard->callbacks();
            $broken = $guard->problems();
        } catch (\Exception $e) {
            $this->line(false, 'кастомные правила: ' . $e->getMessage());
            $problems[] = 'Не удалось проверить custom_rules: ' . $e->getMessage();

            return;
        }

        $this->line(true, sprintf(
            'кастомные правила: активных %d, коллбеков %d, отброшено %d',
            count($active),
            count($activeCallbacks),
            count($broken)
        ));

        foreach ($active as $rule) {
            $action = isset($rule['action']) ? (string) $rule['action'] : 'block';
            $this->stdout(sprintf(
                "       %-24s action=%-6s условий: %d\n",
                $rule['name'],
                $action,
                count($rule['when'])
            ), Console::FG_GREY);
        }

        foreach ($broken as $problem) {
            $this->stdout('       !! ' . $problem . "\n", Console::FG_RED);
            $problems[] = 'Кастомное правило отброшено — ' . $problem
                . '. Оно НЕ действует: проверьте custom_rules в config/webguard.php.';
        }
    }

    protected function printDbOverrides(Settings $settings, array &$problems)
    {
        if (!Yii::$app->has('db')) {
            return; // про отсутствие БД скажет раздел 5
        }

        $diag = $settings->diagnoseOverrides();
        $rows = $diag['db'];

        if ($rows === []) {
            $this->stdout(
                "     в webguard_setting нет оверрайдов — действуют params и дефолты\n",
                Console::FG_GREY
            );
        } else {
            $this->stdout(
                '     в БД ' . count($rows) . " оверрайд(ов) — они ПЕРЕБИВАЮТ params:\n",
                Console::FG_YELLOW
            );

            foreach ($rows as $key => $value) {
                $this->stdout('       ' . $key . ' = ' . self::shorten($value) . "\n");
            }

            $problems[] = 'В таблице webguard_setting есть оверрайды (' . count($rows)
                . ' шт.) — они перекрывают params. Значения из params-local.php '
                . 'не действуют для этих ключей, пока оверрайды не удалены.';
        }

        // Состояние кэша — вторая, менее очевидная причина.
        if ($diag['stale']) {
            $this->stdout(
                "     !!! В КЭШЕ устаревшая запись оверрайдов — она ПЕРЕБИВАЕТ и params, и БД:\n",
                Console::FG_RED
            );
            $this->stdout(
                '       ' . self::shorten($diag['cached']) . "\n"
                . "     Сбросьте кэш: yii webguard/clean --cache-only\n",
                Console::FG_RED
            );

            $problems[] = 'Кэш оверрайдов настроек устарел — Settings отдаёт значения, '
                . 'которых нет ни в params, ни в БД. Выполните: '
                . 'yii webguard/clean --cache-only';
        } else {
            $this->stdout(
                "     кэш оверрайдов актуален (ключ зависит от params)\n",
                Console::FG_GREY
            );
        }

        // Запись под старым ключом (до 1.0.1) уже не читается, но объясняет
        // симптом «поправил params, а настройка не изменилась».
        if ($diag['legacy'] !== null) {
            $this->stdout(
                "     найдена запись под старым ключом кэша (до 1.0.1): "
                . self::shorten($diag['legacy']) . "\n"
                . "     она больше не читается, но почистите кэш, чтобы не путала:\n"
                . "       yii webguard/clean --cache-only\n",
                Console::FG_YELLOW
            );
        }

        if ($rows !== []) {
            $this->stdout(
                "     Чтобы значение из params-local.php вступило в силу, удалите\n"
                . "     соответствующий оверрайд в админке или напрямую:\n"
                . "       DELETE FROM webguard_setting WHERE `key` = '<ключ>';\n"
                . "     после этого: yii webguard/clean --cache-only\n",
                Console::FG_YELLOW
            );
        }
    }

    /**
     * Печатает строку результата.
     *
     * @param bool   $ok
     * @param string $text
     * @return void
     */
    protected function line($ok, $text)
    {
        $this->stdout($ok ? '   [ok]   ' : '   [!!]   ', $ok ? Console::FG_GREEN : Console::FG_RED);
        $this->stdout($text . "\n");
    }

    /**
     * Короткое представление значения настройки для вывода в консоль.
     *
     * Нужно, чтобы многострочные значения (block_page_template, список ботов)
     * не разрывали вывод: показываем первую строку и число строк.
     *
     * @param mixed $value
     * @return string
     */
    protected static function shorten($value)
    {
        if (is_bool($value)) {
            return var_export($value, true);
        }

        if (is_array($value)) {
            return 'array(' . count($value) . ') ' . self::shorten(implode(', ', array_slice($value, 0, 3)));
        }

        $str = (string) $value;
        $str = str_replace(["\r\n", "\r", "\n"], [' | ', ' | ', ' | '], $str);

        if (mb_strlen($str) > 60) {
            $str = mb_substr($str, 0, 60) . '…';
        }

        return $str === '' ? "''" : $str;
    }
}
