<?php

/**
 * Значение куки _bypass, которое реально уходит браузеру.
 *
 * Запуск: php tests/manual/probe-cookie-value.php
 *
 * Печатает и сохраняет в tests/manual/out/cookie-value.json:
 *   - значение, которое отправляет Yii (хешированное);
 *   - значение, которое получает PHP при чтении ('1');
 *   - значение «сырой» ветки для yii < 2.0.21.
 *
 * Зачем это отдельным файлом. Значение зависит от cookieValidationKey и
 * алгоритма Yii, поэтому его НЕЛЬЗЯ хардкодить в тестах nginx: тогда проба
 * проверяла бы выдуманную строку, а не то, что реально приходит в браузер.
 * Python-стенд (nginx-lab/probe-cookie-nginx.py) читает этот JSON и подаёт
 * настоящее значение настоящему nginx.
 */

namespace {

    define('YII_BEGIN_TIME', microtime(true));

    $fw = __DIR__ . '/vendor-yii2/yii2-2.0.49/framework';
    define('YII2_PATH', str_replace('\\', '/', $fw));

    if (!is_dir($fw)) {
        fwrite(STDERR, "Не найден yii2 по пути $fw\n");
        fwrite(STDERR, "Скачайте: python tests/manual/fetch-yii2.py\n");
        exit(2);
    }

    require $fw . '/BaseYii.php';
    class_alias('yii\BaseYii', 'Yii');
    require $fw . '/base/Configurable.php';
    require $fw . '/base/BaseObject.php';
    require $fw . '/base/Exception.php';
    require $fw . '/base/InvalidConfigException.php';
    require $fw . '/base/Component.php';
    require $fw . '/base/UnknownPropertyException.php';
    require $fw . '/base/InvalidCallException.php';

    // В этой сборке PHP нет mbstring, а BaseStringHelper его требует.
    if (!function_exists('mb_strlen')) {
        function mb_strlen($s, $encoding = null) { return strlen($s); }
    }
    if (!function_exists('mb_substr')) {
        function mb_substr($s, $start, $length = null, $encoding = null)
        {
            return $length === null ? substr($s, $start) : substr($s, $start, $length);
        }
    }

    require $fw . '/helpers/BaseStringHelper.php';
    require $fw . '/helpers/StringHelper.php';
    require $fw . '/base/Security.php';

    use yii\base\Security;

    // Ключ, который стенд передаст и в nginx-конфиг не нужно: nginx проверяет
    // значение как есть, не зная ключа.
    $key = 'probe-cookie-validation-key';

    // Значение, которое Yii отправляет браузеру (Response::sendCookies):
    // hashData(serialize([$name, $value]), $key)
    $sent = (new Security())->hashData(serialize(['_bypass', '1']), $key);

    // Что «сырая» ветка BypassCookie (yii < 2.0.21) кладёт в заголовок вручную.
    $raw = '1';

    $out = [
        'key'          => $key,
        'sent_value'   => $sent,          // хеш — это и есть значение в браузере
        'sent_length'  => strlen($sent),
        'raw_value'    => $raw,           // ручная ветка / Joomla-оригинал
        'php_reads'    => '1',            // что видит PHP после validateData
    ];

    $dir = __DIR__ . '/out';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    file_put_contents($dir . '/cookie-value.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    echo "### Значение куки _bypass, которое уходит браузеру\n\n";
    echo "  yii2 отправляет (хеш) : " . substr($sent, 0, 56) . "...\n";
    echo "  длина значения        : " . strlen($sent) . " символов\n";
    echo "  'сырая' ветка (Joomla): '" . $raw . "'\n";
    echo "  PHP при чтении видит  : '" . $out['php_reads'] . "'\n\n";

    echo "  ВЫВОД: браузер хранит ДЛИННЫЙ ХЕШ, а не '1'. Поэтому nginx,\n";
    echo "  сравнивающий \$cookie__bypass с \"1\", эту куку не находит.\n";
    echo "  PHP видит '1' потому, что Request::loadCookies() проверяет подпись\n";
    echo "  и распаковывает serialize([name, value]).\n\n";
    echo "  Записано: tests/manual/out/cookie-value.json\n";
}
