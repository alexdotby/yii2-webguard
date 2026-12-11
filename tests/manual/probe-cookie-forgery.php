<?php

/**
 * Что происходит с ПОДДЕЛАННОЙ кукой _bypass.
 *
 * Запуск: php tests/manual/probe-cookie-forgery.php
 *
 * Контекст. Условие в nginx ослаблено с `= "1"` до `!= ""`, потому что Yii
 * подписывает значение куки и браузер хранит подпись, а не '1'. Законный
 * вопрос: не открывает ли это сайт тому, кто поставит куку руками?
 *
 * Ответ проверяется на НАСТОЯЩЕМ Security::validateData(), то есть тем же
 * кодом, которым Request::loadCookies() решает, принимать куку или отбросить:
 *
 *   1. подпись, сделанная СВОИМ ключом            -> принята, значение '1';
 *   2. подпись, сделанная ЧУЖИМ ключом            -> отброшена;
 *   3. сырое '1' (то, что ставит Joomla-оригинал) -> отброшена;
 *   4. мусор                                      -> отброшен;
 *   5. пустое значение                            -> отброшено;
 *   6. подпись от ДРУГОГО имени куки              -> отброшена.
 *
 * Случай 3 важен отдельно: в Joomla-оригинале кука была сырой '1' и
 * подделывалась тривиально. Здесь показано, что на стороне PHP этого мало —
 * нужен ключ приложения.
 */

namespace {

    define('YII_BEGIN_TIME', microtime(true));

    $fw = __DIR__ . '/vendor-yii2/yii2-2.0.49/framework';
    define('YII2_PATH', str_replace('\\', '/', $fw));

    if (!is_dir($fw)) {
        fwrite(STDERR, "Не найден yii2 по пути $fw\n");
        fwrite(STDERR, "Скачайте: python tests/manual/fetch-yii2.php\n");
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

    $fails = 0;

    function fail(&$fails, $msg)
    {
        $fails++;
        echo "  FAIL: $msg\n";
    }

    $realKey  = 'the-real-cookie-validation-key';
    $otherKey = 'an-attackers-guessed-key';

    $security = new Security();

    /**
     * Повторяет Request::loadCookies(): validateData -> unserialize -> имя.
     *
     * @return string|null значение куки или null, если Yii её отбросил
     */
    function readAsYii($raw, $key, $name = '_bypass')
    {
        $security = new Security();

        $data = $security->validateData(urldecode($raw), $key);
        if ($data === false) {
            return null;
        }

        $un = @unserialize($data, ['allowed_classes' => false]);
        if (is_array($un) && isset($un[0], $un[1]) && $un[0] === $name) {
            return (string) $un[1];
        }

        return null;
    }

    // ===============================================================
    echo "### Что делает Yii с разными значениями куки _bypass\n\n";

    $cases = [
        'подпись своим ключом (легитимная)' => [
            'value'  => $security->hashData(serialize(['_bypass', '1']), $realKey),
            'key'    => $realKey,
            'expect' => '1',
        ],
        'подпись ЧУЖИМ ключом' => [
            'value'  => $security->hashData(serialize(['_bypass', '1']), $otherKey),
            'key'    => $realKey,
            'expect' => null,
        ],
        "сырое '1' (как ставил Joomla-оригинал)" => [
            'value'  => '1',
            'key'    => $realKey,
            'expect' => null,
        ],
        'мусор' => [
            'value'  => 'not-a-hash-at-all',
            'key'    => $realKey,
            'expect' => null,
        ],
        'пустое значение' => [
            'value'  => '',
            'key'    => $realKey,
            'expect' => null,
        ],
        'подпись от другого имени куки' => [
            'value'  => $security->hashData(serialize(['other', '1']), $realKey),
            'key'    => $realKey,
            'expect' => null,
        ],
    ];

    foreach ($cases as $label => $case) {
        $got = readAsYii($case['value'], $case['key']);

        $ok = $got === $case['expect'];
        if (!$ok) {
            fail($fails, sprintf(
                '%s: ожидалось %s, получено %s',
                $label,
                $case['expect'] === null ? 'ОТБРОШЕНА' : "'" . $case['expect'] . "'",
                $got === null ? 'ОТБРОШЕНА' : "'" . $got . "'"
            ));
        }

        printf(
            "  %-42s -> %s\n",
            $label,
            $got === null ? 'ОТБРОШЕНА' : "'" . $got . "'"
        );
    }

    echo "\n";

    // ===============================================================
    echo "### Вывод для безопасности\n\n";

    $legit = readAsYii($security->hashData(serialize(['_bypass', '1']), $realKey), $realKey);
    $fake  = readAsYii($security->hashData(serialize(['_bypass', '1']), $otherKey), $realKey);
    $raw   = readAsYii('1', $realKey);

    echo "  легитимная кука            : " . ($legit === '1' ? 'принята' : 'ОТБРОШЕНА') . "\n";
    echo "  подпись чужим ключом       : " . ($fake === null ? 'отброшена' : 'ПРИНЯТА (дыра!)') . "\n";
    echo "  сырое '1' без подписи      : " . ($raw === null ? 'отброшено' : 'ПРИНЯТО (дыра!)') . "\n\n";

    if ($legit !== '1') {
        fail($fails, 'легитимная кука не принимается — сломана проверка');
    }

    if ($fake !== null) {
        fail($fails, 'кука с подписью чужим ключом принята: защита не работает');
    }

    if ($raw !== null) {
        fail($fails, "сырое '1' принято: подделка куки тривиальна");
    }

    if ($fails === 0) {
        echo "  Ослабление условия в nginx (наличие вместо '= \"1\"') НЕ открывает\n";
        echo "  сайт: подпись проверяет PHP, и без ключа приложения кука\n";
        echo "  отбрасывается. В Joomla-оригинале кука была сырой '1' и\n";
        echo "  подделывалась тривиально — здесь это уже невозможно.\n";
    }

    echo "\n";
    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
