<?php
/**
 * Почему кука _bypass не переживает обновление страницы.
 *
 * Запуск: php tests/manual/probe-bypass-cookie.php
 *         (требует скачанный yii2: python tests/manual/fetch-yii2.py)
 *
 * Гипотеза: у BypassCookie::set() две ветки, и ветка для yii2 < 2.0.21
 * формирует заголовок ВРУЧНУЮ со значением '1' — без хеша, который Yii
 * добавляет сам. Request::loadCookies() при enableCookieValidation = true
 * (значение по умолчанию) проверяет хеш через Security::validateData() и
 * молча ОТБРАСЫВАЕТ такую куку. Отсюда наблюдаемая картина: CAPTCHA_OK в
 * журнале есть, Set-Cookie браузер получает, но следующий запрос снова
 * блокируется, и события WHITELIST_COOKIE нет.
 *
 * Проба вызывает НАСТОЯЩИЙ BypassCookie::buildSetCookieHeader() и
 * encodeValue() через рефлексию и проверяет результат настоящим
 * Security::validateData() — то есть тестирует реальный код, а не его копию.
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

    // BaseStringHelper::byteLength()/byteSubstr() используют mb_* функции, а в
    // этих сборках PHP mbstring не подключён. Нужны только эти две функции —
    // для ASCII-значения куки (hex-хеш) эквиваленты на strlen/substr работают
    // ровно так же. Полифилл объявляем ДО подключения Security.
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
    require $fw . '/web/Cookie.php';
    require $fw . '/web/CookieCollection.php';

    // Автозагрузка классов пакета — тестируем его настоящий код.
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

    use alexdotby\webguard\Service\BypassCookie;
    use alexdotby\webguard\Support\Tracking;
    use yii\base\Security;

    /** Запрос-заглушка: только то, что читает encodeValue(). */
    class ProbeRequest
    {
        public $enableCookieValidation = true;
        public $cookieValidationKey = 'test-cookie-validation-key';
    }

    /** Приложение-заглушка: Security и Request. */
    class ProbeApp
    {
        private $request;
        private $security;

        public function __construct($enableValidation, $key)
        {
            $this->request = new ProbeRequest();
            $this->request->enableCookieValidation = $enableValidation;
            $this->request->cookieValidationKey = $key;
            $this->security = new Security();
        }

        public function getRequest() { return $this->request; }
        public function getSecurity() { return $this->security; }
    }

    $fails = 0;

    $KEY = 'test-cookie-validation-key';

    /**
     * Строит Set-Cookie НАСТОЯЩИМ кодом пакета и возвращает разобранный
     * результат: [заголовок, значение-из-заголовка, атрибуты].
     *
     * @return array{header: string, value: string, attrs: string}
     */
    function buildRealHeader($secure, $ttl, $enableValidation = true, $key = 'test-cookie-validation-key')
    {
        Yii::$app = new ProbeApp($enableValidation, $key);

        $cookie = new BypassCookie();
        $cookie->ttl = $ttl;

        // Значение готовит encodeValue() — та же функция, что и в set().
        $enc = new ReflectionMethod($cookie, 'encodeValue');
        $enc->setAccessible(true);
        $value = $enc->invoke($cookie);

        $m = new ReflectionMethod($cookie, 'buildSetCookieHeader');
        $m->setAccessible(true);
        $header = $m->invoke($cookie, $value, $secure);

        $parts = explode(';', $header);
        $first = array_shift($parts);
        $pos   = strpos($first, '=');

        return [
            'header' => $header,
            'value'  => $pos === false ? '' : substr($first, $pos + 1),
            'attrs'  => implode(';', $parts),
        ];
    }

    /**
     * Повторяет чтение куки так, как это делает Request::loadCookies():
     * validateData → unserialize → проверка имени.
     *
     * @return string|null значение куки или null, если Yii её отбросил
     */
    function readAsYii($rawHeaderValue, $key, $name = '_bypass')
    {
        $security = new Security();

        // PHP уже url-decoded значение, когда положил его в $_COOKIE.
        $data = $security->validateData(urldecode($rawHeaderValue), $key);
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
    // 1. Ветка для старого yii (ручной заголовок) — реальный код пакета.
    // ===============================================================
    echo "### 1. Ручной заголовок: переживёт ли кука чтение Yii\n\n";

    $r = buildRealHeader(true, 2592000);
    echo "  заголовок, который уйдёт браузеру:\n";
    echo "    " . substr($r['header'], 0, 96)
        . (strlen($r['header']) > 96 ? "...\n" : "\n");
    echo "  значение куки : " . (strlen($r['value']) > 40
        ? substr($r['value'], 0, 36) . "... (" . strlen($r['value']) . " симв.)"
        : "'" . $r['value'] . "'") . "\n";

    $value = readAsYii($r['value'], $KEY);
    echo "  чтение как Yii : " . ($value === null ? '(ОТБРОШЕНА)' : "'" . $value . "'") . "\n";

    if ($value !== '1') {
        $fails++;
        echo "\n  FAIL: кука не переживает чтение — Yii отбрасывает её,\n";
        echo "        потому что значение не прошло validateData().\n";
        echo "        Браузер куку хранит и шлёт, но приложение её НЕ ВИДИТ:\n";
        echo "        hasBypassCookie() вернёт false, и следующий запрос снова\n";
        echo "        заблокируется, хотя CAPTCHA_OK записан.\n";
    } else {
        echo "\n  → кука корректна: значение хешировано так, как ждёт Yii\n";
    }
    echo "\n";

    // ===============================================================
    // 2. Атрибуты заголовка: TTL и SameSite.
    // ===============================================================
    echo "### 2. Атрибуты ручного заголовка\n\n";

    foreach ([2592000, 0] as $ttl) {
        $r = buildRealHeader(true, $ttl);
        $attrs = trim($r['attrs']);

        $hasMaxAge = stripos($attrs, 'Max-Age') !== false;
        $maxAge    = $hasMaxAge ? trim(substr($attrs, stripos($attrs, 'Max-Age'))) : '(НЕТ)';

        echo "  wl_utm_cookie_ttl = " . str_pad((string) $ttl, 8) . "\n";
        echo "    атрибуты : " . ($attrs !== '' ? $attrs : '(нет)') . "\n";
        echo "    Max-Age  : " . explode(';', $maxAge)[0] . "\n";
    }

    $r0 = buildRealHeader(true, 0);
    if (stripos($r0['attrs'], 'Max-Age') === false) {
        $fails++;
        echo "\n  FAIL: при ttl = 0 нет Max-Age — кука станет СЕССИОННОЙ,\n";
        echo "        хотя ветка с Cookie-объектом в этом случае ставит expire=now\n";
        echo "        (немедленное истечение, как Max-Age=0 в Joomla-оригинале).\n";
        echo "        Две ветки ведут себя по-разному для одного значения настройки.\n";
    } else {
        echo "\n  → ttl = 0 даёт Max-Age=0, поведение веток согласовано\n";
    }
    echo "\n";

    // ===============================================================
    // 3. Ветка с Cookie-объектом (yii >= 2.0.21) — для сравнения.
    // ===============================================================
    echo "### 3. Ветка Cookie-объекта (yii >= 2.0.21)\n\n";

    $sent  = (new Security())->hashData(serialize(['_bypass', '1']), $KEY);
    $value3 = readAsYii($sent, $KEY);

    echo "  значение хеширует сам Yii при отправке\n";
    echo "  чтение как Yii : " . ($value3 === null ? '(ОТБРОШЕНА)' : "'" . $value3 . "'") . "\n";

    if ($value3 !== '1') {
        $fails++;
        echo "  FAIL: ветка Cookie-объекта должна работать\n";
    } else {
        echo "  → работает (Response::sendCookies хеширует значение)\n";
    }
    echo "\n";

    // ===============================================================
    // 4. Какая ветка используется здесь и когда ломается.
    // ===============================================================
    echo "### 4. Какая ветка выбирается\n\n";

    $hasSameSite = property_exists(yii\web\Cookie::class, 'sameSite');
    echo "  yii\\web\\Cookie::sameSite есть        : " . ($hasSameSite ? 'да' : 'НЕТ') . "\n";
    echo "  supportsSameSite() на этой версии     : " . ($hasSameSite ? 'true' : 'false') . "\n";
    echo "  ветка BypassCookie::set()             : "
        . ($hasSameSite ? 'Cookie-объект' : 'ручной заголовок') . "\n\n";

    echo "  Пакет требует yiisoft/yii2 ^2.0.13.\n";
    echo "  → на yii2 2.0.13–2.0.20 (Cookie::sameSite ещё нет) работает\n";
    echo "    РУЧНАЯ ветка. До исправления она клала голое '1' без подписи,\n";
    echo "    и Yii отбрасывал куку при каждом чтении — отсюда повторная\n";
    echo "    блокировка после CAPTCHA_OK. Теперь значение подписывается.\n\n";

    // ===============================================================
    // 5. Валидация выключена — тут голое '1' КОРРЕКТНО, и обе ветки
    //    должны вести себя одинаково.
    // ===============================================================
    echo "### 5. При enableCookieValidation = false\n\n";

    $r5   = buildRealHeader(true, 2592000, false);
    $val5 = readAsYii($r5['value'], $KEY);

    echo "  значение куки : '" . $r5['value'] . "'\n";
    echo "  чтение как Yii (валидация выключена) : "
        . ($val5 === null ? '(отброшена)' : "'" . $val5 . "'") . "\n";

    if ($r5['value'] !== '1') {
        $fails++;
        echo "  FAIL: без валидации значение обязано быть простым '1'\n";
    } else {
        echo "  → верно: без валидации Yii читает '1' как есть (хеш не нужен)\n";
    }
    echo "\n";

    echo "  КАК ПРОВЕРИТЬ У СЕБЯ за 5 секунд: откройте DevTools → Application →\n";
    echo "  Cookies и посмотрите значение _bypass.\n";
    echo "    длинная строка (hex + %3A...) = подпись есть, кука читается;\n";
    echo "    ровно '1'                     = подписи нет → на yii < 2.0.21\n";
    echo "                                    кука будет отброшена.\n\n";

    echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
    exit($fails === 0 ? 0 : 1);
}
