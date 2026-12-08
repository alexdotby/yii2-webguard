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

        // --- 2. Алиас ---------------------------------------------------------
        $this->stdout("\n2. Алиас пути\n", Console::FG_YELLOW);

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
     * Печатает оверрайды настроек, сохранённые в БД (админка).
     *
     * Это ответ на вопрос «почему моя правка в params не действует»:
     * Settings::all() накладывает строки webguard_setting ПОВЕРХ defaults,
     * поэтому значение из админки перебивает params-local.php. Проверено
     * на живой БД: params=451, в таблице 418 -> Settings отдаёт 418.
     *
     * Метод ничего не бросает: до миграции таблицы может не быть.
     *
     * @param Settings  $settings
     * @param string[]  $problems
     * @return void
     */
    protected function printDbOverrides(Settings $settings, array &$problems)
    {
        if (!Yii::$app->has('db')) {
            return; // про отсутствие БД скажет раздел 5
        }

        try {
            $rows = (new \yii\db\Query())
                ->select(['key', 'value'])
                ->from($settings->tableName)
                ->all(Yii::$app->db);
        } catch (\Exception $e) {
            // Таблицы ещё нет — это нормально до миграции.
            return;
        }

        if ($rows === []) {
            $this->stdout(
                "     в webguard_setting нет оверрайдов — действуют params и дефолты\n",
                Console::FG_GREY
            );

            return;
        }

        $this->stdout(
            '     ВНИМАНИЕ: в БД ' . count($rows) . " оверрайд(ов) — они ПЕРЕБИВАЮТ params:\n",
            Console::FG_YELLOW
        );

        foreach ($rows as $row) {
            $key = (string) $row['key'];
            $this->stdout('       ' . $key . ' = ' . self::shorten($row['value']) . "\n");
        }

        $this->stdout(
            "     Чтобы значение из params-local.php вступило в силу, удалите\n"
            . "     соответствующий оверрайд в админке или напрямую:\n"
            . "       DELETE FROM webguard_setting WHERE `key` = '<ключ>';\n"
            . "     после этого: yii webguard/flush-bot-cache (сбросит кэш настроек)\n",
            Console::FG_YELLOW
        );

        $problems[] = 'В таблице webguard_setting есть оверрайды (' . count($rows)
            . ' шт.) — они перекрывают params. Значения из params-local.php '
            . 'не действуют для этих ключей, пока оверрайды не удалены.';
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
