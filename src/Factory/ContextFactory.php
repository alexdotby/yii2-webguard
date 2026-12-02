<?php

declare(strict_types=1);

namespace acme\webguard\Factory;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Service\Settings;
use acme\webguard\Support\Tracking;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\Request;

/**
 * Сборка RequestContext из запроса Yii.
 *
 * Заменяет приватный buildRequestContext() Joomla-плагина, который читал
 * $_SERVER/$_GET/$_COOKIE напрямую. Здесь используются штатные API Yii,
 * поэтому корректно работают прокси-заголовки при настроенном
 * Request::$trustedHosts и ipHeaders.
 *
 * @package acme\webguard\Factory
 */
final class ContextFactory
{
    /**
     * Собирает контекст текущего запроса.
     *
     * @throws InvalidConfigException
     */
    public static function create(?Request $request = null, ?Settings $settings = null): RequestContext
    {
        $request  = $request ?? Yii::$app->getRequest();
        $settings = $settings ?? Yii::$container->get(Settings::class);

        if (!$request instanceof Request) {
            throw new InvalidConfigException('ContextFactory поддерживает только yii\web\Request.');
        }

        $params = [];
        foreach (Tracking::allParamKeys() as $key) {
            $params[$key] = (string) $request->get($key, '');
        }

        return new RequestContext(
            ip: (string) $request->getUserIP(),
            userAgent: (string) $request->getUserAgent(),
            referrer: (string) $request->getReferrer(),
            requestUri: self::requestUri($request),
            country: strtoupper(trim(self::country($request, $settings))),
            bypassCookie: (string) $request->getCookies()->getValue(Tracking::BYPASS_COOKIE, ''),
            params: $params,
        );
    }

    /**
     * REQUEST_URI в виде пути и query string.
     *
     * В Joomla использовался $_SERVER['REQUEST_URI'] — то есть URL вместе с
     * query string, — именно по нему работают маски bl_url_list/wl_url_list.
     */
    public static function requestUri(Request $request): string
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
     */
    public static function country(Request $request, Settings $settings): string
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
     */
    public static function normalizeHeaderName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return 'X-Geoip-Country-Code';
        }

        if (str_starts_with(strtoupper($name), 'HTTP_')) {
            $name = substr($name, 5);
            $name = str_replace('_', '-', $name);
        }

        return implode('-', array_map(
            static fn(string $part): string => ucfirst(strtolower($part)),
            explode('-', $name)
        ));
    }
}
