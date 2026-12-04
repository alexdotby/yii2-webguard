<?php

/**
 * Интеграционная проверка ПРИОРИТЕТОВ конвейера WebGuard на реальных guard'ах.
 *
 * Запуск:  php tests/manual/smoke-priority.php
 *
 * Проверяется главный контракт порта: порядок проверок совпадает с
 * onAfterInitialise() Joomla-плагина, а именно:
 *   - URL из белого списка не блокируется чёрным списком URL;
 *   - URL-чёрный список срабатывает ДАЖЕ для белого IP;
 *   - UTM/referrer ставят куку _bypass, IP/URL — нет;
 *   - гео-блокировка не трогает поисковых роботов;
 *   - при выключенных правилах ничего не блокируется.
 *
 * Блокировка перехватывается подменой Blocker (вместо Yii::$app->end()),
 * поэтому тест не требует web-приложения.
 */

require __DIR__ . '/yii-stubs.php';

spl_autoload_register(function ($class) {
    $prefix = 'alexdotby\\webguard\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file     = dirname(__DIR__, 2) . '/src/' . $relative . '.php';

    if (is_file($file)) {
        require $file;
    }
});

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Guard\BlacklistGuard;
use alexdotby\webguard\Guard\GeoblockGuard;
use alexdotby\webguard\Guard\WhitelistGuard;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\BypassCookie;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;

/**
 * Блокировка «прерывает» выполнение этим исключением.
 */
class BlockedException extends RuntimeException
{
    public $event;

    /**
     * @param string $event
     */
    public function __construct($event)
    {
        $this->event = $event;

        parent::__construct("Blocked: {$event}");
    }
}

/**
 * Заглушка Blocker: фиксирует событие вместо завершения запроса.
 */
class RecordingBlocker extends Blocker
{
    public $blocked = [];

    public function __construct()
    {
    }

    public function block($event, $template = null)
    {
        $this->blocked[] = $event;

        throw new BlockedException($event);
    }

    public function blockWithCaptcha($event, $template = null)
    {
        $this->blocked[] = 'CAPTCHA:' . $event;

        throw new BlockedException('CAPTCHA:' . $event);
    }
}

/**
 * Заглушка куки: фиксирует установку.
 */
class RecordingCookie extends BypassCookie
{
    public $setCount = 0;

    public function set()
    {
        $this->setCount++;
    }
}

/**
 * Заглушка логгера: собирает события.
 */
class RecordingLogger extends Logger
{
    public $events = [];

    public function event($event, $message, array $data = [], $force = false)
    {
        $this->events[] = $event;
    }
}

/**
 * Настройки без БД: значения задаются прямо в defaults.
 */
class PrioritySettings extends Settings
{
    /**
     * @param array $merged
     */
    public function __construct(array $merged)
    {
        parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
    }
}

/**
 * @param array $overrides
 * @return Settings
 */
function makeSettings(array $overrides)
{
    $defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

    return new PrioritySettings(array_merge($defaults, $overrides));
}

/**
 * @param array $overrides
 * @return RequestContext
 */
function makeContext(array $overrides = [])
{
    return new RequestContext(
        isset($overrides['ip']) ? $overrides['ip'] : '203.0.113.10',
        isset($overrides['userAgent']) ? $overrides['userAgent'] : 'Mozilla/5.0',
        isset($overrides['referrer']) ? $overrides['referrer'] : '',
        isset($overrides['requestUri']) ? $overrides['requestUri'] : '/catalog/item',
        isset($overrides['country']) ? $overrides['country'] : 'RU',
        isset($overrides['bypassCookie']) ? $overrides['bypassCookie'] : '',
        isset($overrides['params']) ? $overrides['params'] : []
    );
}

/**
 * Прогоняет конвейер в порядке плагина.
 *
 * @param Settings       $settings
 * @param RequestContext $ctx
 * @return array{blocked: string|null, cookieSet: int, events: string[]}
 */
function runPipeline(Settings $settings, RequestContext $ctx)
{
    $blocker = new RecordingBlocker();
    $cookie  = new RecordingCookie();
    $cookie->configureFrom($settings);
    $logger = new RecordingLogger();
    $logger->configureFrom($settings, $ctx);

    $whitelist = new WhitelistGuard($settings, $logger, $blocker, $cookie);
    $blacklist = new BlacklistGuard($settings, $logger, $blocker);
    $geoblock  = new GeoblockGuard($settings, $logger, $blocker);

    $result = ['blocked' => null, 'cookieSet' => 0, 'events' => []];

    try {
        // 1. Кука _bypass
        if ($whitelist->bypassCookieAllowed($ctx)) {
            return ['blocked' => null, 'cookieSet' => 0, 'events' => $logger->events];
        }

        // 3. URL-чёрный список (кроме URL из белого списка)
        $urlWhitelisted = $settings->bool('wl_url_enabled') && $whitelist->matchesUrl($ctx);
        if (!$urlWhitelisted) {
            $blacklist->checkUrl($ctx);
        }

        // 4. Белый список
        if ($whitelist->check($ctx)) {
            return ['blocked' => null, 'cookieSet' => $cookie->setCount, 'events' => $logger->events];
        }

        // 5. IP-чёрный список
        $blacklist->checkIp($ctx);

        // 6. Гео
        $geoblock->check($ctx);
    } catch (BlockedException $e) {
        $result['blocked'] = $e->event;
    }

    $result['cookieSet'] = $cookie->setCount;
    $result['events']    = $logger->events;

    return $result;
}

$checks = [];

// ---------------------------------------------------------------------
//  A. URL-чёрный список приоритетнее белого IP
// ---------------------------------------------------------------------
$settings = makeSettings([
    'blacklist_enabled' => 1,
    'bl_url_enabled' => 1,
    'bl_url_list' => '/catalog/*',
    'wl_ip_enabled' => 1,
    'wl_ip_list' => '203.0.113.10',
]);
$ctx = makeContext(['requestUri' => '/catalog/123', 'ip' => '203.0.113.10']);
$r = runPipeline($settings, $ctx);
$checks['URL-blacklist блокирует даже белый IP'] = $r['blocked'] === 'CAPTCHA:BLACKLIST_URL' || $r['blocked'] === 'BLACKLIST_URL';

// ---------------------------------------------------------------------
//  B. URL из белого списка — исключение для URL-чёрного списка
// ---------------------------------------------------------------------
$settings = makeSettings([
    'blacklist_enabled' => 1,
    'bl_url_enabled' => 1,
    'bl_url_list' => '/catalog/*',
    'wl_url_enabled' => 1,
    'wl_url_list' => '/catalog/123',
]);
$r = runPipeline($settings, makeContext(['requestUri' => '/catalog/123']));
$checks['URL-whitelist снимает URL-блокировку'] = $r['blocked'] === null;

// ---------------------------------------------------------------------
//  C. Кука _bypass пропускает всё, включая URL-блокировку
// ---------------------------------------------------------------------
$settings = makeSettings([
    'blacklist_enabled' => 1,
    'bl_url_enabled' => 1,
    'bl_url_list' => '/wp-login.php',
    'bl_ip_enabled' => 1,
    'bl_ip_list' => '203.0.113.10',
]);
$r = runPipeline($settings, makeContext(['requestUri' => '/wp-login.php', 'bypassCookie' => '1']));
$checks['кука _bypass пропускает URL и IP блокировку'] = $r['blocked'] === null && $r['cookieSet'] === 0;

// ---------------------------------------------------------------------
//  D. UTM ставит куку _bypass
// ---------------------------------------------------------------------
$settings = makeSettings(['whitelist_enabled' => 1, 'wl_utm_enabled' => 1]);
$r = runPipeline($settings, makeContext(['params' => ['utm_source' => 'yandex_direct']]));
$checks['UTM пропускает и ставит куку _bypass'] = $r['blocked'] === null && $r['cookieSet'] === 1;

// ---------------------------------------------------------------------
//  E. IP-правило НЕ ставит куку (как в плагине)
// ---------------------------------------------------------------------
$settings = makeSettings(['whitelist_enabled' => 1, 'wl_utm_enabled' => 0, 'wl_ip_enabled' => 1, 'wl_ip_list' => '203.0.113.10']);
$r = runPipeline($settings, makeContext(['ip' => '203.0.113.10']));
$checks['IP-whitelist пропускает без установки куки'] = $r['blocked'] === null && $r['cookieSet'] === 0;

// ---------------------------------------------------------------------
//  F. Referrer ставит куку
// ---------------------------------------------------------------------
$settings = makeSettings(['whitelist_enabled' => 1, 'wl_utm_enabled' => 0, 'wl_ref_enabled' => 1, 'wl_ref_domains' => 'yandex.ru']);
$r = runPipeline($settings, makeContext(['referrer' => 'https://yandex.ru/search/?text=x']));
$checks['Referrer пропускает и ставит куку'] = $r['blocked'] === null && $r['cookieSet'] === 1;

// ---------------------------------------------------------------------
//  G. Гео-блокировка блокирует страну из списка
// ---------------------------------------------------------------------
$settings = makeSettings(['geoblock_enabled' => 1, 'geoblock_mode' => 'blacklist', 'geoblock_countries' => 'RU,CN']);
$r = runPipeline($settings, makeContext(['country' => 'RU']));
$checks['гео-блокировка блокирует RU'] = $r['blocked'] === 'CAPTCHA:GEOBLOCK_RU' || $r['blocked'] === 'GEOBLOCK_RU';

// ---------------------------------------------------------------------
//  H. Поисковый робот пропускается в обход гео-блокировки
// ---------------------------------------------------------------------
$settings = makeSettings([
    'geoblock_enabled' => 1,
    'geoblock_mode' => 'blacklist',
    'geoblock_countries' => 'RU',
    'botdetect_known_bots' => "Googlebot:googlebot.com\n",
]);
$r = runPipeline($settings, makeContext(['country' => 'RU', 'userAgent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']));
$checks['гео-блокировка пропускает Googlebot'] = $r['blocked'] === null;

// ---------------------------------------------------------------------
//  I. geoblock_missing_action=deny блокирует при пустой стране
// ---------------------------------------------------------------------
$settings = makeSettings(['geoblock_enabled' => 1, 'geoblock_countries' => 'RU', 'geoblock_missing_action' => 'deny']);
$r = runPipeline($settings, makeContext(['country' => '']));
$checks['пустая страна + deny блокирует'] = $r['blocked'] === 'CAPTCHA:GEOBLOCK_MISSING' || $r['blocked'] === 'GEOBLOCK_MISSING';

// ---------------------------------------------------------------------
//  J. Всё выключено — запрос проходит
// ---------------------------------------------------------------------
$settings = makeSettings([
    'whitelist_enabled' => 0,
    'blacklist_enabled' => 0,
    'geoblock_enabled' => 0,
    'wl_url_enabled' => 0,
    'bl_url_enabled' => 0,
]);
$r = runPipeline($settings, makeContext(['requestUri' => '/wp-login.php', 'ip' => '203.0.113.10']));
$checks['все правила выключены — запрос проходит'] = $r['blocked'] === null;

// ---------------------------------------------------------------------
//  K. whitelist_enabled=0 — UTM не пропускает (кроме куки)
// ---------------------------------------------------------------------
$settings = makeSettings(['whitelist_enabled' => 0, 'geoblock_enabled' => 1, 'geoblock_countries' => 'RU']);
$r = runPipeline($settings, makeContext(['country' => 'RU', 'params' => ['utm_source' => 'x']]));
$checks['whitelist_enabled=0 отключает UTM-правило'] = $r['blocked'] !== null;

// ---------------------------------------------------------------------
//  L. WILDCARD: маска учитывает query string как в плагине
// ---------------------------------------------------------------------
$settings = makeSettings([
    'blacklist_enabled' => 1,
    'bl_url_enabled' => 1,
    'bl_url_list' => '*?option=com_users*',
]);
$r = runPipeline($settings, makeContext(['requestUri' => '/index.php?option=com_users&view=login']));
$checks['маска *?option=com_users* ловит query string'] = $r['blocked'] !== null;

// Итог
$failed = 0;
foreach ($checks as $name => $ok) {
    if ($ok) {
        echo "ok    {$name}\n";
    } else {
        $failed++;
        echo "FAIL  {$name}\n";
    }
}

echo "\n========================================\n";
echo "Провалено проверок приоритета: {$failed}\n";
echo "========================================\n";

exit($failed === 0 ? 0 : 1);
