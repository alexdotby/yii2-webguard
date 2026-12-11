<?php

/**
 * Smoke-прогон генератора nginx-конфига на РЕАЛЬНЫХ классах WebGuard.
 *
 * Запуск:  php tests/manual/smoke-nginx.php
 *
 * Проверяет, что генератор выдаёт валидный по структуре конфиг и что
 * приоритеты правил (URL-blacklist выше IP-whitelist, self-exclusion после
 * log_block) сохранены ровно как в Joomla-плагине.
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

use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Settings;

$defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

// Настройки с включёнными всеми правилами — проверяем ветвление генератора.
// Settings читает БД только когда dbOverrides = true, поэтому оверрайды
// подмешиваем прямо в defaults — аналог сохранённых настроек.
$overrides = [
    'geoblock_sync_server' => 1,
    // ГЛАВНЫЕ выключатели разделов включены намеренно: генератор обязан их
    // уважать (иначе nginx блокирует то, что в PHP выключено). Без этих строк
    // пример «все правила включены» был бы некорректен.
    'geoblock_enabled' => 1,
    'whitelist_enabled' => 1,
    'blacklist_enabled' => 1,
    'geoblock_mode' => 'blacklist',
    'geoblock_countries' => 'RU, CN, KP',
    'geoblock_missing_action' => 'deny',
    'captcha_enabled' => 1,
    'wl_ip_enabled' => 1,
    'wl_ip_list' => "203.0.113.5\n10.0.0.0/8",
    'bl_ip_enabled' => 1,
    'bl_ip_list' => '198.51.100.0/24',
    'wl_ref_enabled' => 1,
    'wl_ref_domains' => "yandex.ru\n*.example.com\ngoogle",
    'bl_url_enabled' => 1,
    'bl_url_list' => "/wp-login.php\n/catalog/*",
    'wl_url_enabled' => 1,
    'wl_url_list' => '/callback/payment',
    'botdetect_enabled' => 1,
    'logger_static_ext' => 'css,js,png',
];

/**
 * Настройки без БД: значения задаются прямо в defaults.
 */
class SmokeSettings extends Settings
{
    /**
     * @param array $merged
     */
    public function __construct(array $merged)
    {
        parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
    }
}

$settings = new SmokeSettings(array_merge($defaults, $overrides));

$builder = new NginxConfigBuilder($settings);
$builder->geoipVar = '$geoip2_data_country_code';

$maps     = $builder->mapsConfig();
$location = $builder->locationConfig();
$html     = $builder->blockHtml('<div id="captcha"></div>');
$snippet  = $builder->manualSnippet();

// Полный набор параметров генерации: из него берутся URI и путь страницы
// блокировки, чтобы проверки не дублировали вычисления хардкодом.
$builderOpts = $builder->options();

/**
 * Проверка вхождения подстроки (PHP 7.1: str_contains недоступен).
 *
 * @param string $haystack
 * @param string $needle
 * @return bool
 */
function has($haystack, $needle)
{
    return strpos($haystack, $needle) !== false;
}

/**
 * Проверка начала строки.
 *
 * @param string $haystack
 * @param string $needle
 * @return bool
 */
function startsWith($haystack, $needle)
{
    return strpos($haystack, $needle) === 0;
}

$checks = [
    'maps: geo map открыт' => has($maps, 'map $geoip2_data_country_code $webguard_geo_block {'),
    'maps: страна CN в списке' => has($maps, '    CN 1;'),
    'maps: missing header → block' => has($maps, '"" 1;'),
    'maps: IP whitelist geo' => has($maps, 'geo $webguard_ip_whitelist {'),
    'maps: CIDR в whitelist' => has($maps, '    10.0.0.0/8 1;'),
    'maps: IP blacklist geo' => has($maps, 'geo $webguard_ip_blacklist {'),
    'maps: bot map по googlebot' => has($maps, '~*googlebot 1;'),
    'maps: referrer wildcard' => has($maps, '~*//([^/]*\.)?example\.com 1;'),
    'maps: referrer частичный домен' => has($maps, '~*//([^/]*\.)?google\. 1;'),
    'maps: URL blacklist заякорен для маски' => has($maps, '~*^/catalog/.*$ 1;'),
    'maps: URL blacklist по вхождению для точного' => has($maps, '~*/wp-login\.php 1;'),
    'maps: статика' => has($maps, '~*\.(?:css|js|png)$ 1;'),
    'maps: log_format' => has($maps, 'log_format webguard_block'),

    'location: self-exclusion' => has($location, 'set $webguard_is_block_page 0;'),
    'location: IP blacklist форсирует' => preg_match('/webguard_ip_blacklist = 1.*?set \$webguard_block 1;/s', $location) === 1,
    'location: URL blacklist форсирует' => preg_match('/webguard_url_blacklist = 1.*?set \$webguard_block 1;/s', $location) === 1,
    'location: URL whitelist сбрасывает' => preg_match('/webguard_url_whitelist = 1.*?set \$webguard_block 0;/s', $location) === 1,
    'location: URL blacklist ПОСЛЕ IP whitelist' => strpos($location, '$webguard_url_blacklist = 1') > strpos($location, '$webguard_ip_whitelist = 1'),
    // Кука _bypass проверяется на НЕПУСТОЕ значение, а не на '= "1"'.
    // Response::sendCookies() ПОДПИСЫВАЕТ значение, поэтому браузер хранит
    // подпись (~100 символов), а не '1' — условие '= "1"' не выполнялось
    // никогда, и nginx куку «не видел». Проверено на настоящем nginx:
    // tests/manual/nginx-lab/probe-cookie-nginx.py.
    'location: кука _bypass непустая' => has($location, 'if ($cookie__bypass != "")'),
    // GET-параметры проверяются на НЕПУСТОЕ значение, а не на равенство «1»:
    // реальные значения — '?utm_source=google', '?gclid=Cjw...', а токен
    // SmartCaptcha вообще длинная строка. Форма '= 1' не срабатывала никогда,
    // из-за чего пройденная капча не разблокировала сайт. Проверено на
    // настоящем nginx: tests/manual/nginx-lab/probe-captcha-bypass.py.
    'location: UTM непустой' => has($location, 'if ($arg_utm_source != "")'),
    'location: click-id gclid непустой' => has($location, 'if ($arg_gclid != "")'),
    'location: токен капчи непустой' => has($location, 'if ($arg_webguard_captcha_token != "")'),
    // Страховка от возврата дефекта: сравнений с «1» быть не должно ни у
    // GET-параметров, ни у куки (в куке лежит подпись, а не '1').
    'location: нет сравнений $arg_* с 1' => preg_match('/if \(\$arg_[a-z0-9_]+ = 1\)/', $location) !== 1,
    'location: кука не сравнивается с "1"' => strpos($location, '$cookie__bypass = "1"') === false,
    'location: нет двойного знака (= !=)' => strpos($location, '= != ') === false,
    'location: self-exclusion reset ПОСЛЕ log_block' => strpos($location, 'Self-exclusion reset') > strpos($location, 'Block logging switch'),
    'location: access_log с условием' => has($location, 'access_log /var/log/nginx/webguard-block.log webguard_block if=$webguard_log_block;'),
];

// Адрес страницы блокировки берём из самого генератора, а не хардкодом:
// он зависит от webroot/confPath и уже менялся.
$blockUri  = $builderOpts['blockHtmlUri'];
$blockPath = $builderOpts['blockHtmlPath'];

// Привязка URI->файл: без неё страница отдаётся через root сайта и при
// расхождении путей nginx отвечает 404 (исходный дефект).
// Используется root, а НЕ alias: в location, где URI был переписан rewrite'ом,
// nginx запрещает alias (alert в логе + 404).
$blockRoot = $builderOpts['blockHtmlRoot'];

$checks['location: rewrite на страницу блокировки'] =
    has($location, 'rewrite ^ ' . $blockUri . ' break;');
$checks['location: location = <uri> для страницы блокировки'] =
    has($location, 'location = ' . $blockUri . ' {');
$checks['location: root указывает на blockHtmlRoot'] =
    has($location, 'root "' . $blockRoot . '";');
$checks['location: alias НЕ используется (запрещён после rewrite)'] =
    !has($location, 'alias "');
$checks['location: инвариант blockHtmlPath = root + uri'] =
    $blockPath === $blockRoot . $blockUri;
$checks['location: header предупреждает про уровень server{}'] =
    has($location, 'include it at server{} level');
$checks['location: путь без задвоения webguard/webguard'] =
    strpos($blockPath, '/webguard/webguard/') === false;

$checks['html: doctype'] = startsWith($html, '<!DOCTYPE html>');
$checks['html: виджет капчи подставлен'] = has($html, '<div id="captcha"></div>');
$checks['html: плейсхолдер убран'] = !has($html, '{{captcha_widget}}');
$checks['html: noindex'] = has($html, 'noindex, nofollow');

$checks['snippet: maps include (http{})'] = has($snippet, 'include /etc/nginx/conf.d/webguard-maps.*.conf;');
$checks['snippet: blocked include (server{})'] = has($snippet, 'include /etc/nginx/webguard/webguard-blocked.*.conf;');
$checks['snippet: blocked НЕ советует conf.d'] = !has(
    substr($snippet, strpos($snippet, '2) BLOCKED')),
    'положите файл в /etc/nginx/conf.d'
);
$checks['snippet: упоминает уровень server{}'] = has($snippet, 'уровень server{}');
$checks['snippet: предупреждает про вложенный location{}'] = has($snippet, 'Внутрь location{} его тоже нельзя');
$checks['snippet: показывает путь страницы блокировки'] = has($snippet, $blockPath);
$checks['snippet: показывает URI страницы блокировки'] = has($snippet, $blockUri);
$checks['snippet: упоминает Дополнительные директивы Plesk'] = has($snippet, 'Дополнительные директивы nginx');
$checks['snippet: права chown/chmod присутствуют'] = has($snippet, 'chown root:www-data')
    && has($snippet, 'chmod 664');

$failed = 0;
foreach ($checks as $name => $ok) {
    if (!$ok) {
        $failed++;
        echo "FAIL  {$name}\n";
    } else {
        echo "ok    {$name}\n";
    }
}

echo "\n--- баланс фигурных скобок в конфигах ---\n";
foreach (['maps' => $maps, 'location' => $location] as $kind => $conf) {
    $open  = substr_count($conf, '{');
    $close = substr_count($conf, '}');
    $ok    = $open === $close;
    echo ($ok ? 'ok    ' : 'FAIL  ') . "{$kind}: { = {$open}, } = {$close}\n";
    if (!$ok) {
        $failed++;
    }
}

echo "\n========================================\n";
echo "Провалено проверок: {$failed}\n";
echo "========================================\n";

// Сохраняем артефакты для ручного просмотра.
$outDir = __DIR__ . '/out';
@mkdir($outDir, 0777, true);
file_put_contents($outDir . '/webguard-maps.conf', $maps);
file_put_contents($outDir . '/webguard-location.conf', $location);
file_put_contents($outDir . '/webguard-blocked.html', $html);
file_put_contents($outDir . '/webguard-snippet.txt', $snippet);

echo "Артефакты: tests/manual/out/\n";

exit($failed === 0 ? 0 : 1);
