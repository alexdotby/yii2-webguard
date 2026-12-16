<?php

/**
 * Сборка RequestContext из запроса Yii.
 *
 * Заменяет приватный buildRequestContext() Joomla-плагина, который читал
 * $_SERVER/$_GET/$_COOKIE напрямую. Здесь используются штатные API Yii,
 * поэтому корректно работают прокси-заголовки при настроенном
 * Request::$trustedHosts и ipHeaders.
 *
 * @package alexdotby\webguard\Factory
 */

namespace alexdotby\webguard\Factory;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\Tracking;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\Request;

final class ContextFactory
{
    /**
     * Собирает контекст текущего запроса.
     *
     * @param Request|null  $request
     * @param Settings|null $settings
     * @throws InvalidConfigException
     * @return RequestContext
     */
    public static function create(Request $request = null, Settings $settings = null)
    {
        $request  = $request !== null ? $request : Yii::$app->getRequest();
        $settings = $settings !== null ? $settings : Yii::$container->get(Settings::class);

        if (!$request instanceof Request) {
            throw new InvalidConfigException('ContextFactory поддерживает только yii\web\Request.');
        }

        $params = [];
        foreach (Tracking::allParamKeys() as $key) {
            $params[$key] = (string) $request->get($key, '');
        }

        return new RequestContext(
            (string) $request->getUserIP(),
            (string) $request->getUserAgent(),
            (string) $request->getReferrer(),
            self::requestUri($request),
            strtoupper(trim(self::country($request, $settings))),
            (string) $request->getCookies()->getValue(Tracking::BYPASS_COOKIE, ''),
            $params,
            self::queryParams($request)
        );
    }

    /**
     * Собирает все GET-параметры запроса в плоский массив строк.
     *
     * Нужен кастомным правилам: они могут смотреть на произвольные
     * параметры приложения, а Tracking::allParamKeys() знает только UTM
     * и клик-идентификаторы.
     *
     * Вложенные массивы (a[]=1&a[]=2) отбрасываются: правило должно
     * получать плоские пары, а не структуру произвольной глубины.
     * Значения приводятся к строке, как и в $params.
     *
     * @param Request $request
     * @return array<string, string>
     */
    protected static function queryParams(Request $request)
    {
        $result = [];

        foreach ($request->getQueryParams() as $key => $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }

            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }

            if ($value === null) {
                $value = '';
            }

            $result[(string) $key] = (string) $value;
        }

        return $result;
    }

    /**
     * REQUEST_URI в виде пути и query string.
     *
     * В Joomla использовался $_SERVER['REQUEST_URI'] — то есть URL вместе с
     * query string, — именно по нему работают маски bl_url_list/wl_url_list.
     *
     * @param Request $request
     * @return string
     */
    public static function requestUri(Request $request)
    {
        $url  = $request->getUrl();
        $path = $request->getPathInfo();

        if ($url !== '' && $url !== '/') {
            return $url;
        }

        return '/' . ltrim($path, '/');
    }

    /**
     * Код страны из настроенного заголовка.
     *
     * Настройка geoblock_header_key может быть записана тремя способами:
     *   X-Geoip-Country-Code    — имя HTTP-заголовка;
     *   HTTP_GEOIP_COUNTRY_CODE — в стиле $_SERVER (как в Joomla по умолчанию);
     *   GEOIP_COUNTRY_CODE      — «голая» переменная fastcgi_param.
     *
     * ВАЖНО: коллекция заголовков Yii ($request->headers) заполняется ТОЛЬКО
     * из $_SERVER-переменных с префиксом HTTP_. Значение, положенное через
     * `fastcgi_param GEOIP_COUNTRY_CODE $geoip2_data_country_code;` (без
     * префикса) или выставленное в $_SERVER вручную, в заголовки не попадает —
     * и раньше страна оставалась пустой, хотя Joomla-оригинал читал
     * $_SERVER[$countryHeaderKey] напрямую (advanced_webguard.php:226) и
     * находил её.
     *
     * Итог: при пустой стране geoblock_missing_action = allow (значение по
     * умолчанию) молча пропускает всех, и гео-блокировка не работает —
     * а в dryRun-журнал не попадает ни одной записи.
     *
     * Поэтому сначала штатный путь (заголовки), затем — прямой откат к
     * $_SERVER, как в Joomla.
     *
     * @param Request  $request
     * @param Settings $settings
     * @return string
     */
    public static function country(Request $request, Settings $settings)
    {
        $headerKey = $settings->string('geoblock_header_key', 'X-Geoip-Country-Code');

        $country = (string) $request->headers->get(self::normalizeHeaderName($headerKey), '');
        if ($country !== '') {
            return $country;
        }

        return self::serverCountry($headerKey);
    }

    /**
     * Код страны напрямую из $_SERVER — как это делал Joomla-плагин.
     *
     * Перебираются все разумные написания одного и того же ключа, потому что
     * администратор задаёт его так, как называет переменную его nginx:
     *
     *   HTTP_GEOIP_COUNTRY_CODE  → HTTP_GEOIP_COUNTRY_CODE
     *   X-Geoip-Country-Code     → HTTP_X_GEOIP_COUNTRY_CODE (и X_GEOIP_COUNTRY_CODE)
     *   GEOIP_COUNTRY_CODE       → GEOIP_COUNTRY_CODE (и HTTP_GEOIP_COUNTRY_CODE)
     *
     * @param string $headerKey
     * @return string
     */
    protected static function serverCountry($headerKey)
    {
        $key = trim($headerKey);
        if ($key === '') {
            return '';
        }

        $upper  = strtoupper(str_replace('-', '_', $key));
        $hasHttpPrefix = strncmp($upper, 'HTTP_', 5) === 0;
        $bare   = $hasHttpPrefix ? substr($upper, 5) : $upper;

        $candidates = $hasHttpPrefix
            ? [$upper, $bare]
            : ['HTTP_' . $bare, $bare];

        foreach ($candidates as $name) {
            if (isset($_SERVER[$name]) && (string) $_SERVER[$name] !== '') {
                return (string) $_SERVER[$name];
            }
        }

        return '';
    }

    /**
     * Приводит запись заголовка к каноническому имени.
     *
     * HTTP_GEOIP_COUNTRY_CODE → Geoip-Country-Code
     * HTTP_CF_IPCOUNTRY       → Cf-Ipcountry
     * X-Geoip-Country-Code    → X-Geoip-Country-Code
     *
     * @param string $name
     * @return string
     */
    public static function normalizeHeaderName($name)
    {
        $name = trim($name);
        if ($name === '') {
            return 'X-Geoip-Country-Code';
        }

        if (strtoupper(substr($name, 0, 5)) === 'HTTP_') {
            $name = substr($name, 5);
            $name = str_replace('_', '-', $name);
        }

        return implode('-', array_map(
            function ($part) {
                return ucfirst(strtolower($part));
            },
            explode('-', $name)
        ));
    }
}
