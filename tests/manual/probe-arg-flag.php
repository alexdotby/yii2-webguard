<?php

/**
 * Согласие nginx и PHP на «пустой» GET-параметр.
 *
 * Запуск: php tests/manual/probe-arg-flag.php
 *
 * Дефект: генератор ставил условие
 *
 *     if ($arg_utm_source = 1) { set $webguard_block 0; }
 *
 * то есть требовал, чтобы параметр БЫЛ РАВЕН единице. Реальные значения другие
 * (?utm_source=google, ?webguard_captcha_token=<длинная строка>), поэтому
 * условие не срабатывало: капча пройдена, токен в URL есть, а nginx продолжает
 * блокировать. В Joomla-эталоне стояло `if ($arg_utm_source) {` — проверка
 * НАЛИЧИЯ.
 *
 * Проба сверяет PHP-сторону (RequestContext::param + hasAnyParam) с тем, что
 * должен делать nginx, и фиксирует, какая форма условия совпадает с PHP на всех
 * значениях, включая пограничные:
 *
 *     x отсутствует   PHP: нет  | 'if ($arg_x)' нет      | '!= ""' нет
 *     x=              PHP: нет  | нет                   | нет
 *     x=0             PHP: ЕСТЬ | НЕТ  ← расхождение    | ЕСТЬ
 *     x=google        PHP: ЕСТЬ | ЕСТЬ                  | ЕСТЬ
 *     x=1             PHP: ЕСТЬ | ЕСТЬ                  | ЕСТЬ
 *
 * В nginx и пустая строка, и строка "0" считаются ложью — поэтому форма из
 * Joomla-эталона расходится с PHP на значении "0". Форма '!= ""' совпадает с
 * PHP везде. Поведение nginx проверено на настоящем сервере:
 * tests/manual/nginx-lab/probe-arg-flag.py.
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

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\Tracking;

class ArgFlagSettings extends Settings
{
    public function __construct(array $merged)
    {
        parent::__construct(['defaults' => $merged, 'dbOverrides' => false]);
    }
}

$fails = 0;

function fail(&$fails, $msg)
{
    $fails++;
    echo "  FAIL: $msg\n";
}

/**
 * Разбирает значение так же, как это делает RequestContext::param().
 *
 * @param array<string, string> $params
 * @param string                $key
 * @return string
 */
function phpParam(array $params, $key)
{
    $ctx = new RequestContext(
        '48.102.3.40',      // ip
        'Mozilla/5.0',      // userAgent
        '',                 // referrer
        '/catalog/',        // requestUri
        'DE',               // country
        '',                 // bypassCookie
        $params             // params
    );

    return $ctx->param($key);
}

/** Совпадает ли PHP-условие с nginx-формой 'if ($arg_x)' (truthy в nginx). */
function nginxTruthy($phpValue)
{
    // В nginx ложь — это пустая строка и "0".
    return $phpValue !== '' && $phpValue !== '0';
}

/** Совпадает ли PHP-условие с nginx-формой 'if ($arg_x != "")'. */
function nginxNotEmpty($phpValue)
{
    return $phpValue !== '';
}

// ===============================================================
echo "### 1. Как PHP отвечает на пограничные значения параметра\n\n";

$values = [
    'отсутствует' => [],
    'пустое'      => ['utm_source' => ''],
    'нуль'        => ['utm_source' => '0'],
    'google'      => ['utm_source' => 'google'],
    'единица'     => ['utm_source' => '1'],
    'пробелы'     => ['utm_source' => '   '],
];

printf("  %-14s | %-10s | %-12s | %-12s\n", 'параметр', 'PHP param', "'if (\$arg)'", "'!= \"\"'");
echo '  ' . str_repeat('-', 58) . "\n";

$rows = [];

foreach ($values as $label => $params) {
    $php  = phpParam($params, 'utm_source');
    $phpOk = $php !== '';

    $b = nginxTruthy($php);
    $c = nginxNotEmpty($php);

    printf(
        "  %-14s | %-10s | %-12s | %-12s\n",
        $label,
        "'" . $php . "'",
        $b === $phpOk ? ($b ? 'сброс' : 'нет') : ($b ? 'сброс РАСХ' : 'нет РАСХ'),
        $c === $phpOk ? ($c ? 'сброс' : 'нет') : ($c ? 'сброс РАСХ' : 'нет РАСХ')
    );

    $rows[$label] = ['php' => $phpOk, 'b' => $b, 'c' => $c];
}

$mismatchB = [];
$mismatchC = [];

foreach ($rows as $label => $r) {
    if ($r['b'] !== $r['php']) {
        $mismatchB[] = $label;
    }
    if ($r['c'] !== $r['php']) {
        $mismatchC[] = $label;
    }
}

echo "\n  форма 'if (\$arg_x)'      расходится с PHP: "
    . ($mismatchB === [] ? 'нет' : implode(', ', $mismatchB)) . "\n";
echo "  форма 'if (\$arg_x != \"\")' расходится с PHP: "
    . ($mismatchC === [] ? 'нет' : implode(', ', $mismatchC)) . "\n\n";

if ($mismatchC !== []) {
    fail($fails, "форма '!= \"\"' расходится с PHP: " . implode(', ', $mismatchC));
} else {
    echo "  → '!= \"\"' совпадает с PHP на всех проверенных значениях\n";
}

if ($mismatchB === []) {
    echo "  (замечание: форма из Joomla-эталона тоже совпала — проверьте набор значений)\n";
}
echo "\n";

// ===============================================================
echo "### 2. Что генерирует nginx-конфиг (после исправления)\n\n";

$defaults = require dirname(__DIR__, 2) . '/config/webguard.php';

$settings = new ArgFlagSettings(array_merge($defaults, [
    'geoblock_sync_server'   => 1,
    'geoblock_enabled'       => 1,
    'geoblock_mode'          => 'whitelist',
    'geoblock_preset'        => 'cis_border',
    'whitelist_enabled'      => 1,
    'wl_utm_enabled'         => 1,
    'captcha_enabled'        => 1,
]));

$builder = new NginxConfigBuilder($settings);
$builder->geoipVar = '$geoip2_data_country_code';
$location = $builder->locationConfig();

$broken = [];
$fixed  = [];

foreach (explode("\n", $location) as $line) {
    $trimmed = trim($line);

    if (preg_match('/^if \(\$arg_[a-z0-9_]+ = 1\)/', $trimmed)) {
        $broken[] = $trimmed;
    }

    if (preg_match('/^if \(\$arg_[a-z0-9_]+ != ""\)/', $trimmed)) {
        $fixed[] = $trimmed;
    }
}

echo "  условий вида '= 1' (сломано) : " . count($broken) . "\n";
foreach ($broken as $l) {
    echo "    " . $l . "\n";
}

echo "  условий вида '!= \"\"'          : " . count($fixed) . "\n";
foreach (array_slice($fixed, 0, 4) as $l) {
    echo "    " . $l . "\n";
}
if (count($fixed) > 4) {
    echo "    ... всего " . count($fixed) . "\n";
}

echo "\n";

if ($broken !== []) {
    fail(
        $fails,
        'остались условия с "= 1": реальный токен капчи никогда не равен 1, '
        . 'поэтому после прохождения капчи блокировка сохраняется'
    );
} else {
    echo "  → условий '= 1' на \$arg_* больше нет\n";
}

// Токен капчи обязан присутствовать в списке.
$hasToken = false;
foreach ($fixed as $l) {
    if (strpos($l, Tracking::CAPTCHA_TOKEN) !== false) {
        $hasToken = true;
    }
}

if (!$hasToken) {
    fail($fails, 'в конфиге нет условия для ' . Tracking::CAPTCHA_TOKEN);
} else {
    echo "  → условие для " . Tracking::CAPTCHA_TOKEN . " есть\n";
}
echo "\n";

// ===============================================================
echo "### 3. Кука _bypass осталась строгой (значение ровно '1')\n\n";

$cookieLine = '';
foreach (explode("\n", $location) as $line) {
    if (strpos($line, '$cookie__bypass') !== false) {
        $cookieLine = trim($line);
    }
}

echo "  " . $cookieLine . "\n\n";

if (strpos($cookieLine, '= "1"') === false) {
    fail($fails, 'условие куки _bypass должно остаться строгим (= "1")');
} else {
    echo "  → кука проверяется строго, как и раньше: '!= \"\"' к ней не применён.\n";
    echo "    Это важно: кука _bypass содержит ровно '1', и подписанное значение\n";
    echo "    (hex) тоже не пустое — если ослабить сравнение до '!= \"\"',\n";
    echo "    любая подделанная кука с непустым значением откроет сайт.\n";
}
echo "\n";

echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
exit($fails === 0 ? 0 : 1);
