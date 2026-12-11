<?php

/**
 * Журнал блокировок nginx: почему файл есть, а записей нет.
 *
 * Запуск: php tests/manual/probe-block-log.php
 *
 * Жалоба владельца: «лог nginx при блокировке не пишется, но файл создаётся;
 * PHP-файл пуст, значит блокирует nginx».
 *
 * Установлено на НАСТОЯЩЕМ nginx 1.27.4 (стенд: tests/manual/nginx-lab/):
 *
 *   1. Файл access_log создаёт САМ nginx — и при старте рабочего процесса,
 *      и при `nginx -t`. Поэтому пустой файл ничего не доказывает: он
 *      появляется до первого запроса. Замер: файла нет → старт → файл есть,
 *      размер 0 байт.
 *
 *   2. `nginx -t` падает, а `nginx -s reload` отвечает КОДОМ 0, когда новый
 *      конфиг неприменим. Рабочий процесс пишет emerg в error.log и
 *      продолжает работать по СТАРОМУ конфигу. Отсюда «блокировка работает,
 *      а журнал пуст»: блокирует старая конфигурация. Синхронизация при этом
 *      считает reload успешным.
 *
 *   3. `access_log` открывается РАБОЧИМ процессом. `nginx -t` выполняется в
 *      CLI (обычно от владельца сайта) и файл создаёт успешно; рабочий
 *      процесс под nginx/www-data писать в него не может.
 *
 *   4. Запрос, ЗАВЕРШИВШИЙСЯ в location с собственным access_log (так устроен
 *      Plesk), пишется только в журнал этого location: вложенная директива
 *      ОТМЕНЯЕТ унаследованную. Но блокировка со страницей завершается в
 *      location страницы блокировки, где своего access_log нет, — поэтому
 *      запись в наш журнал сохраняется. Опасен именно `return` внутри
 *      location со своим access_log (geoblock_sync_block_page = 0).
 *
 * Проба проверяет структуру НАСТОЯЩЕГО конфига генератора и фиксирует
 * выводы, на которые опирается диагностика `doctor` (раздел 7b).
 */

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

use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Settings;

class BlockLogSettings extends Settings
{
    public function __construct(array $merged)
    {
        parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
    }
}

$defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

$LOG_PATH = '/var/log/nginx/webguard-block.log';

$overrides = [
    'geoblock_sync_server'          => 1,
    'geoblock_sync_log_blocks'      => 1,
    'geoblock_sync_log_skip_static' => 1,
    'geoblock_sync_log_path'        => $LOG_PATH,
    'geoblock_sync_block_page'      => 1,
    'geoblock_enabled'              => 1,
    'geoblock_mode'                 => 'whitelist',
    'geoblock_preset'               => 'cis_border',
];

$settings = new BlockLogSettings(array_merge($defaults, $overrides));
$builder  = new NginxConfigBuilder($settings);
$builder->geoipVar = '$geoip2_data_country_code';

$location = $builder->locationConfig();
$maps     = $builder->mapsConfig();

$fails = 0;

function fail(&$fails, $msg)
{
    $fails++;
    echo "  FAIL: $msg\n";
}

function blockPageBlock($config)
{
    $start = strpos($config, 'location = /webguard-blocked.html');
    if ($start === false) {
        return '';
    }

    $end = strpos($config, '}', $start);

    return $end === false ? substr($config, $start) : substr($config, $start, $end - $start + 1);
}

// ===============================================================
echo "### 1. access_log стоит на уровне server{} — ровно один раз\n\n";

$serverCount = 0;
$nested = [];

foreach (explode("\n", $location) as $line) {
    if (strpos($line, 'access_log') === false) {
        continue;
    }

    if ($line !== ltrim($line)) {
        $nested[] = trim($line);
    } else {
        $serverCount++;
    }
}

echo "  на уровне server{} : " . $serverCount . "\n";
echo "  внутри location    : " . count($nested) . "\n";

if ($serverCount !== 1) {
    fail($fails, 'ожидалась одна строка access_log в server{}, найдено ' . $serverCount);
} else {
    echo "\n  → строка на месте, без дублей\n";
}
echo "\n";

// ===============================================================
echo "### 2. access_log НЕ дублируется внутри location страницы блокировки\n\n";

$block = blockPageBlock($location);
echo "  " . str_replace("\n", "\n  ", trim($block)) . "\n\n";

if (strpos($block, 'access_log') !== false) {
    fail(
        $fails,
        'access_log попал внутрь location страницы блокировки. Проверено на '
        . 'nginx 1.27.4: вложенная директива ОТМЕНЯЕТ унаследованную, поэтому '
        . 'блокировки исчезнут из ОСНОВНОГО журнала сайта (замер: журнал сайта '
        . '1 строка → 0). Наследование и так работает: rewrite завершает запрос '
        . 'в этом location, где своего access_log нет.'
    );
} else {
    echo "  → вложенной строки нет: журнал сайта сохраняет блокировки,\n";
    echo "    а наследование из server{} даёт запись в наш журнал\n";
}
echo "\n";

// ===============================================================
echo "### 3. Условие if= ссылается на объявленную переменную\n\n";

$declared = strpos($location, 'set $webguard_log_block 0;') !== false;
$used     = strpos($location, 'if=$webguard_log_block') !== false;

echo "  переменная объявлена (set) : " . ($declared ? 'да' : 'НЕТ') . "\n";
echo "  условие if= используется   : " . ($used ? 'да' : 'НЕТ') . "\n";

if (!$declared || !$used) {
    fail($fails, 'if=$webguard_log_block без объявления: nginx не стартует');
} else {
    echo "\n  → имя переменной совпадает: nginx не упадёт с unknown variable\n";
}
echo "\n";

// ===============================================================
echo "### 4. При выключенном логировании директив нет\n\n";

$off = new BlockLogSettings(array_merge($defaults, $overrides, [
    'geoblock_sync_log_blocks' => 0,
]));
$offBuilder = new NginxConfigBuilder($off);
$offBuilder->geoipVar = '$geoip2_data_country_code';
$offConf = $offBuilder->locationConfig();
$offMaps = $offBuilder->mapsConfig();

$hasAccess = strpos($offConf, 'access_log') !== false;
$hasFormat = strpos($offMaps, 'log_format') !== false;

echo "  access_log в location-конфиге : " . ($hasAccess ? 'ЕСТЬ' : 'нет') . "\n";
echo "  log_format в maps-конфиге     : " . ($hasFormat ? 'ЕСТЬ' : 'нет') . "\n";

if ($hasAccess || $hasFormat) {
    fail($fails, 'при geoblock_sync_log_blocks = 0 остались директивы журнала');
} else {
    echo "\n  → выключенное логирование не оставляет следов\n";
}
echo "\n";

// ===============================================================
echo "### 5. log_format ссылается только на известные nginx переменные\n\n";

$fmtLine = '';
foreach (explode("\n", $maps) as $line) {
    if (strpos($line, 'log_format webguard_block') === 0) {
        $fmtLine = $line;
    }
}

echo "  " . substr($fmtLine, 0, 96) . "...\n";

$known = ['$remote_addr', '$time_local', '$host', '$request', '$status',
          '$body_bytes_sent', '$http_referer', '$http_user_agent'];

$unknown = [];
if (preg_match_all('/\$[a-z_0-9]+/i', $fmtLine, $m)) {
    foreach ($m[0] as $var) {
        if (in_array($var, $known, true) || $var === '$geoip2_data_country_code') {
            continue;
        }
        $unknown[] = $var;
    }
}

if ($unknown !== []) {
    fail($fails, 'в log_format незнакомые переменные: ' . implode(', ', $unknown));
} else {
    echo "\n  → все переменные либо встроены в nginx, либо это geoipVar\n";
}
echo "\n";

// ===============================================================
echo "### 6. Список статики не подавляет логирование страниц\n\n";

$staticMap = '';
$pos = strpos($maps, 'map $uri $webguard_is_static');
if ($pos !== false) {
    $staticMap = substr($maps, $pos, strpos($maps, '}', $pos) - $pos + 1);
}

echo "  " . str_replace("\n", "\n  ", trim($staticMap)) . "\n\n";

$dangerous = [];
foreach (['html', 'php', 'htm'] as $ext) {
    if (preg_match('/\(\?:[^)]*\b' . $ext . '\b[^)]*\)/', $staticMap)) {
        $dangerous[] = $ext;
    }
}

if ($dangerous !== []) {
    fail($fails, 'в список статики попали страницы: ' . implode(', ', $dangerous));
} else {
    echo "  → html/php/htm в статике НЕТ: страницы логируются\n";
}
echo "\n";

// ===============================================================
echo "### 7. Жёсткая блокировка: где завершается запрос\n\n";

// При block_page = 0 генератор ставит `return <status>` на уровне server{}.
// Если на сайте (Plesk) объявлен location со своим access_log, запрос всё
// равно попадает в location — но `return` в server{} срабатывает РАНЬШЕ
// выбора location, поэтому действует access_log уровня server{}.
$hard = new BlockLogSettings(array_merge($defaults, $overrides, [
    'geoblock_sync_block_page' => 0,
]));
$hardBuilder = new NginxConfigBuilder($hard);
$hardBuilder->geoipVar = '$geoip2_data_country_code';
$hardConf = $hardBuilder->locationConfig();

$hasReturn   = strpos($hardConf, 'return ') !== false;
$hasRewrite  = strpos($hardConf, 'rewrite ^ ') !== false;
$hasBlockLoc = strpos($hardConf, 'location = /webguard-blocked.html') !== false;

echo "  return <status>          : " . ($hasReturn ? 'есть' : 'нет') . "\n";
echo "  rewrite на страницу      : " . ($hasRewrite ? 'есть' : 'нет') . "\n";
echo "  location страницы        : " . ($hasBlockLoc ? 'есть' : 'НЕТ') . "\n";

if (!$hasReturn || $hasBlockLoc) {
    fail($fails, 'при block_page = 0 ожидался return без location страницы');
} else {
    echo "\n  → жёсткая блокировка обходится без location страницы\n";
}
echo "\n";

echo "ВЫВОД\n";echo "  Пустой файл журнала сразу после синхронизации — ОЖИДАЕМОЕ состояние:\n";
echo "  файл открывает сам nginx (при старте и при `nginx -t`), ещё до первого\n";
echo "  запроса. Если после реальной блокировки записей нет — искать надо не в\n";
echo "  генераторе, а в применении конфига и в правах; перечень причин и\n";
echo "  проверки печатает `php yii webguard/doctor` (раздел 7b).\n\n";

echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
exit($fails === 0 ? 0 : 1);
