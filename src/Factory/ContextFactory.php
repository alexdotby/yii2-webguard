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
            $params
        );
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
     * Настройка geoblock_header_key может быть записана и как имя HTTP-заголовка
     * (X-Geoip-Country-Code), и в стиле $_SERVER (HTTP_GEOIP_COUNTRY_CODE) —
     * как это было в Joomla. Оба варианта нормализуются к виду X-Geoip-Country-Code.
     *
     * @param Request  $request
     * @param Settings $settings
     * @return string
     */
    public static function country(Request $request, Settings $settings)
    {
        $headerKey = $settings->string('geoblock_header_key', 'X-Geoip-Country-Code');

        return (string) $request->headers->get(self::normalizeHeaderName($headerKey), '');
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
