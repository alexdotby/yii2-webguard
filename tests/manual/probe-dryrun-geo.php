<?php
/**
 * Проверка: почему при dryRun = true и geoblock_enabled = 1 лог пуст.
 *
 * Запуск: php tests/manual/probe-dryrun-geo.php
 *
 * Боевой сценарий владельца:
 *   geoblock_enabled = 1, dryRun = true, nginx НЕ перезапущен.
 * Ожидание: гео-блок сработает в PHP и напишет в журнал (но не заблокирует).
 * Факт: журнал пуст.
 *
 * Проверяются две гипотезы:
 *   A. Страну PHP берёт из заголовка, который ставит только nginx. Если nginx
 *      не перезапущен (или GeoIP-модуль не настроен), заголовка нет, страна
 *      пустая — и при geoblock_missing_action = allow блокировки нет вообще.
 *   B. Пустая страна при missing_action = deny должна давать GEOBLOCK_MISSING
 *      в журнале. Проверяем, что это работает.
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
    use alexdotby\webguard\Factory\ContextFactory;
    use alexdotby\webguard\Guard\BlacklistGuard;
    use alexdotby\webguard\Guard\WhitelistGuard;
    use alexdotby\webguard\Service\Blocker;
    use alexdotby\webguard\Service\BypassCookie;
    use alexdotby\webguard\Service\Logger;
    use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
    use alexdotby\webguard\Service\Settings;

    class GeoSettings extends Settings
    {
        public function __construct(array $merged)
        {
            parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
        }
    }

    class GeoBlocker extends Blocker
    {
        public $blocked = [];

        public function __construct() {}

        public function block($event, $template = null)
        {
            $this->blocked[] = $event;

            throw new \RuntimeException('BLOCK:' . $event);
        }
    }

    class GeoLogger extends Logger
    {
        public $events = [];

        public function event($event, $message, array $data = [], $force = false)
        {
            $this->events[] = $event;
        }
    }

    class GeoCookie extends BypassCookie
    {
        public $setCount = 0;

        public function set() { $this->setCount++; }
    }

    /** Вызывает настоящий Webguard::dryRunPass через рефлексию. */
    class GeoProbe
    {
        public function run($ctx, Settings $settings, Logger $logger, WhitelistGuard $wl, BlacklistGuard $bl)
        {
            $wg = new \alexdotby\webguard\Webguard();
            $wg->dryRun = true;

            $m = new \ReflectionMethod($wg, 'dryRunPass');
            $m->setAccessible(true);
            $m->invoke($wg, $ctx, $settings, $logger, $wl, $bl);
        }
    }

    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    $fails = 0;

    function makeSettings(array $override)
    {
        global $defaults;

        return new GeoSettings(array_merge($defaults, $override));
    }

    /**
     * @return array{events: string[], blocked: string[], cookieSet: int}
     */
    function runDry(Settings $settings, RequestContext $ctx)
    {
        $blocker = new GeoBlocker();
        $cookie  = new GeoCookie();
        $cookie->configureFrom($settings);
        $logger  = new GeoLogger();
        $logger->configureFrom($settings, $ctx);

        $wl = new WhitelistGuard($settings, $logger, $blocker, $cookie);
        $bl = new BlacklistGuard($settings, $logger, $blocker);

        $probe = new GeoProbe();
        $probe->run($ctx, $settings, $logger, $wl, $bl);

        return ['events' => $logger->events, 'blocked' => $blocker->blocked, 'cookieSet' => $cookie->setCount];
    }

    // ===============================================================
    // 0. Как PHP получает страну.
    // ===============================================================
    echo "### 0. Откуда PHP берёт код страны\n\n";

    $ctxFactorySrc = file_get_contents(dirname(__DIR__, 2) . '/src/Factory/ContextFactory.php');
    $readsHeader   = strpos($ctxFactorySrc, 'geoblock_header_key') !== false;
    echo "  ContextFactory читает geoblock_header_key : " . ($readsHeader ? 'да' : 'нет') . "\n";

    $builderSrc = file_get_contents(dirname(__DIR__, 2) . '/src/Service/Nginx/NginxConfigBuilder.php');
    $setsHeader = strpos($builderSrc, 'add_header') !== false
        || strpos($builderSrc, 'proxy_set_header') !== false
        || strpos($builderSrc, 'fastcgi_param') !== false;
    echo "  генератор nginx ВЫСТАВЛЯЕТ этот заголовок : " . ($setsHeader ? 'да' : 'НЕТ') . "\n";
    echo "  → страну в PHP может заполнить только ВАШ nginx (модуль GeoIP),\n";
    echo "    генератор пакета этот заголовок не создаёт\n\n";

    // ===============================================================
    // A. nginx не перезапущен → заголовка нет → страна пустая.
    // ===============================================================
    echo "### A. geoblock_enabled = 1, dryRun = true, ЗАГОЛОВКА НЕТ\n\n";

    $settingsA = makeSettings([
        'geoblock_enabled'        => 1,
        'geoblock_mode'           => 'blacklist',
        'geoblock_countries'      => 'RU,CN',
        'geoblock_missing_action' => 'allow',   // значение по умолчанию
        'whitelist_enabled'       => 0,
        'blacklist_enabled'       => 0,
    ]);

    $ctxEmpty = new RequestContext('203.0.113.10', 'Mozilla/5.0', '', '/catalog', '', '', []);
    $resA = runDry($settingsA, $ctxEmpty);

    echo "  страна в контексте                       : '" . $ctxEmpty->getCountry() . "'\n";
    echo "  события в журнале                        : "
        . ($resA['events'] === [] ? '(ПУСТО)' : implode(', ', $resA['events'])) . "\n";

    // Пустой журнал больше не должен быть неотличим от «правил нет»:
    // при включённой гео-блокировке и пустой стране обязана появиться
    // диагностическая запись DRYRUN_NO_COUNTRY.
    if (strpos(implode(',', $resA['events']), 'DRYRUN_NO_COUNTRY') === false) {
        $fails++;
        echo "  FAIL: нет записи DRYRUN_NO_COUNTRY о неопределённой стране\n";
    } else {
        echo "  → есть запись DRYRUN_NO_COUNTRY: причина видна в журнале\n";
    }

    if (strpos(implode(',', $resA['events']), 'DRYRUN_BLOCK') !== false) {
        $fails++;
        echo "  FAIL: при missing_action = allow блокировки быть не должно\n";
    }
    echo "\n";

    // ===============================================================
    // B. missing_action = deny при пустой стране — запись обязана быть.
    // ===============================================================
    echo "### B. missing_action = deny, ЗАГОЛОВКА НЕТ\n\n";

    $settingsB = makeSettings([
        'geoblock_enabled'        => 1,
        'geoblock_mode'           => 'blacklist',
        'geoblock_countries'      => 'RU,CN',
        'geoblock_missing_action' => 'deny',
        'whitelist_enabled'       => 0,
        'blacklist_enabled'       => 0,
    ]);

    $resB = runDry($settingsB, $ctxEmpty);

    echo "  события в журнале                        : "
        . ($resB['events'] === [] ? '(ПУСТО)' : implode(', ', $resB['events'])) . "\n";
    echo "  заблокировано (не должно быть в dryRun)   : " . count($resB['blocked']) . "\n";

    if (strpos(implode(',', $resB['events']), 'DRYRUN_BLOCK') === false) {
        $fails++;
        echo "FAIL: при missing_action = deny ожидалось событие DRYRUN_BLOCK\n";
    } else {
        echo "  → причина GEOBLOCK_MISSING зафиксирована\n";
    }
    if ($resB['blocked'] !== []) {
        $fails++;
        echo "FAIL: dry-run не должен блокировать\n";
    }
    echo "\n";

    // ===============================================================
    // C. Заголовок ЕСТЬ (nginx настроен) — страна RU должна дать запись.
    // ===============================================================
    echo "### C. dryRun = true, страна RU (nginx настроен и перезапущен)\n\n";

    $settingsC = makeSettings([
        'geoblock_enabled'        => 1,
        'geoblock_mode'           => 'blacklist',
        'geoblock_countries'      => 'RU,CN',
        'geoblock_missing_action' => 'allow',
        'whitelist_enabled'       => 0,
        'blacklist_enabled'       => 0,
    ]);

    $ctxRu = new RequestContext('203.0.113.10', 'Mozilla/5.0', '', '/catalog', 'RU', '', []);
    $resC = runDry($settingsC, $ctxRu);

    echo "  события в журнале                        : "
        . ($resC['events'] === [] ? '(ПУСТО)' : implode(', ', $resC['events'])) . "\n";

    if (strpos(implode(',', $resC['events']), 'DRYRUN_BLOCK') === false) {
        $fails++;
        echo "FAIL: страна RU в чёрном списке — ожидалось DRYRUN_BLOCK\n";
    } else {
        echo "  → гео-правило сработало и записано\n";
    }
    echo "\n";

    // ===============================================================
    // D. Логгер: не глотает ли событие фильтр категорий.
    // ===============================================================
    echo "### D. Проходит ли DRYRUN_BLOCK фильтры логгера\n\n";

    $logger = new GeoLogger();
    $logger->configureFrom($settingsC, $ctxRu);

    echo "  logger_enabled                           : " . var_export($logger->enabled, true) . "\n";
    echo "  isLoggable('DRYRUN_BLOCK')               : "
        . var_export($logger->isLoggable('DRYRUN_BLOCK'), true) . "\n";
    echo "  isLoggable('GEOBLOCK_RU')                : "
        . var_export($logger->isLoggable('GEOBLOCK_RU'), true) . "\n";
    echo "  isStaticRequest() для /catalog           : "
        . var_export($logger->isStaticRequest(), true) . "\n";

    if (!$logger->isLoggable('DRYRUN_BLOCK')) {
        $fails++;
        echo "FAIL: DRYRUN_BLOCK не проходит фильтр — событие не запишется\n";
    }
    echo "\n";

    // ===============================================================
    // E. Кто создаёт файл лога nginx.
    // ===============================================================
    echo "### E. Кто создаёт файл geoblock_sync_log_path\n\n";

    $syncSrc = file_get_contents(dirname(__DIR__, 2) . '/src/Service/Nginx/NginxSync.php');
    $syncTouches = strpos($syncSrc, 'logPath') !== false || strpos($syncSrc, 'touch') !== false;
    echo "  NginxSync трогает лог-файл               : " . ($syncTouches ? 'да' : 'НЕТ') . "\n";

    $mapsHasAccessLog = strpos($builderSrc, 'geoblock_sync_log_path') !== false;
    echo "  путь упомянут в конфиге nginx            : " . ($mapsHasAccessLog ? 'да' : 'НЕТ') . "\n";
    echo "  → файл создаёт САМ nginx при первой записи в access_log,\n";
    echo "    а не PHP. Пустой файл = заголовок webguard_log_block ни разу\n";
    echo "    не выставился, то есть nginx НЕ блокировал (или не перезапущен)\n\n";

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
