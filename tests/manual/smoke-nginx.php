<?php

declare(strict_types=1);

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

spl_autoload_register(static function (string $class): void {
    $prefix = 'acme\\webguard\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file     = dirname(__DIR__, 2) . '/src/' . $relative . '.php';

    if (is_file($file)) {
        require $file;
    }
});

use acme\webguard\Service\Nginx\NginxConfigBuilder;
use acme\webguard\Service\Settings;

$defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

// Настройки с включёнными всеми правилами — проверяем ветвление генератора.
// Settings читает БД только когда dbOverrides = true, поэтому оверрайды
// подмешиваем прямо в defaults — аналог сохранённых настроек.
$overrides = [
    'geoblock_sync_server' => 1,
    'geoblock_enabled' => 1,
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

$settings = new class($defaults, $overrides) extends Settings {
    /** @param array<string, mixed> $overrides */
    public function __construct(array $defaults, array $overrides)
    {
        parent::__construct(['defaults' => array_merge($defaults, $overrides), 'dbOverrides' => false]);
    }
};

$builder = new NginxConfigBuilder($settings);
$builder->geoipVar = '$geoip2_data_country_code';

$maps     = $builder->mapsConfig();
$location = $builder->locationConfig();
$html     = $builder->blockHtml('<div id="captcha"></div>');
$snippet  = $builder->manualSnippet();

$checks = [
    'maps: geo map открыт' => str_contains($maps, 'map $geoip2_data_country_code $webguard_geo_block {'),
    'maps: страна CN в списке' => str_contains($maps, '    CN 1;'),
    'maps: missing header → block' => str_contains($maps, '"" 1;'),
    'maps: IP whitelist geo' => str_contains($maps, 'geo $webguard_ip_whitelist {'),
    'maps: CIDR в whitelist' => str_contains($maps, '    10.0.0.0/8 1;'),
    'maps: IP blacklist geo' => str_contains($maps, 'geo $webguard_ip_blacklist {'),
    'maps: bot map по googlebot' => str_contains($maps, '~*googlebot 1;'),
    'maps: referrer wildcard' => str_contains($maps, '~*//([^/]*\.)?example\.com 1;'),
    'maps: referrer частичный домен' => str_contains($maps, '~*//([^/]*\.)?google\. 1;'),
    'maps: URL blacklist заякорен для маски' => str_contains($maps, '~*^/catalog/.*$ 1;'),
    'maps: URL blacklist по вхождению для точного' => str_contains($maps, '~*/wp-login\.php 1;'),
    'maps: статика' => str_contains($maps, '~*\.(?:css|js|png)$ 1;'),
    'maps: log_format' => str_contains($maps, 'log_format webguard_block'),

    'location: self-exclusion' => str_contains($location, 'set $webguard_is_block_page 0;'),
    'location: IP blacklist форсирует' => preg_match('/webguard_ip_blacklist = 1.*?set \$webguard_block 1;/s', $location) === 1,
    'location: URL blacklist форсирует' => preg_match('/webguard_url_blacklist = 1.*?set \$webguard_block 1;/s', $location) === 1,
    'location: URL whitelist сбрасывает' => preg_match('/webguard_url_whitelist = 1.*?set \$webguard_block 0;/s', $location) === 1,
    'location: URL blacklist ПОСЛЕ IP whitelist' => strpos($location, '$webguard_url_blacklist = 1') > strpos($location, '$webguard_ip_whitelist = 1'),
    'location: кука _bypass' => str_contains($location, 'if ($cookie__bypass = "1")'),
    'location: UTM' => str_contains($location, 'if ($arg_utm_source = 1)'),
    'location: click-id gclid' => str_contains($location, 'if ($arg_gclid = 1)'),
    'location: токен капчи' => str_contains($location, 'if ($arg_webguard_captcha_token = 1)'),
    'location: self-exclusion reset ПОСЛЕ log_block' => strpos($location, 'Self-exclusion reset') > strpos($location, 'Block logging switch'),
    'location: rewrite на страницу блокировки' => str_contains($location, 'rewrite ^ /webguard/webguard-blocked.html break;'),
    'location: access_log с условием' => str_contains($location, 'access_log /var/log/nginx/webguard-block.log webguard_block if=$webguard_log_block;'),

    'html: doctype' => str_starts_with($html, '<!DOCTYPE html>'),
    'html: виджет капчи подставлен' => str_contains($html, '<div id="captcha"></div>'),
    'html: плейсхолдер убран' => !str_contains($html, '{{captcha_widget}}'),
    'html: noindex' => str_contains($html, 'noindex, nofollow'),

    'snippet: include maps' => str_contains($snippet, 'include /etc/nginx/conf.d/webguard-maps.*.conf;'),
    'snippet: include location' => str_contains($snippet, 'include /etc/nginx/conf.d/webguard-blocked.*.conf;'),
];

$failed = 0;
foreach ($checks as $name => $ok) {
    if (!$ok) {
        $failed++;
        echo "FAIL  {$name}\n";
    } else {
        echo "ok    {$name}\n";
    }
}

echo "\n--- mounts/balance не важны; баланс фигурных скобок в конфигах ---\n";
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
@mkdir($outDir, 0o777, true);
file_put_contents($outDir . '/webguard-maps.conf', $maps);
file_put_contents($outDir . '/webguard-location.conf', $location);
file_put_contents($outDir . '/webguard-blocked.html', $html);
file_put_contents($outDir . '/webguard-snippet.txt', $snippet);

echo "Артефакты: tests/manual/out/\n";

exit($failed === 0 ? 0 : 1);
