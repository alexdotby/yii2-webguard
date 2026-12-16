<?php

/**
 * Иммутабельный контекст запроса.
 *
 * Заменяет массив `$this->ctx` из Joomla-плагина (buildRequestContext()),
 * который собирался из $_SERVER/$_GET/$_COOKIE вручную. Собирается один раз
 * в ContextFactory и передаётся во все guard'ы.
 *
 * В PHP 7.1 нет readonly-свойств, поэтому иммутабельность обеспечивается
 * приватными полями и геттерами: объект заполняется в конструкторе и больше
 * не меняется.
 *
 * @package alexdotby\webguard\Dto
 */

namespace alexdotby\webguard\Dto;

use alexdotby\webguard\Support\Csv;

final class RequestContext
{
    /** @var string */
    private $ip;

    /** @var string */
    private $userAgent;

    /** @var string */
    private $referrer;

    /** @var string */
    private $requestUri;

    /** @var string */
    private $country;

    /** @var string */
    private $bypassCookie;

    /** @var array<string, string> GET-параметры (UTM, клик-идентификаторы, токен капчи) */
    private $params;

    /** @var array<string, string> ВСЕ GET-параметры запроса */
    private $query;

    /**
     * @param string                $ip
     * @param string                $userAgent
     * @param string                $referrer
     * @param string                $requestUri
     * @param string                $country
     * @param string                $bypassCookie
     * @param array<string, string> $params
     * @param array<string, string> $query  Все GET-параметры запроса
     */
    public function __construct(
        $ip,
        $userAgent,
        $referrer,
        $requestUri,
        $country,
        $bypassCookie,
        array $params = [],
        array $query = []
    ) {
        $this->ip           = (string) $ip;
        $this->userAgent    = (string) $userAgent;
        $this->referrer     = (string) $referrer;
        $this->requestUri   = (string) $requestUri;
        $this->country      = (string) $country;
        $this->bypassCookie = (string) $bypassCookie;
        $this->params       = $params;
        $this->query        = $query;
    }

    /** @return string */
    public function getIp()
    {
        return $this->ip;
    }

    /** @return string */
    public function getUserAgent()
    {
        return $this->userAgent;
    }

    /** @return string */
    public function getReferrer()
    {
        return $this->referrer;
    }

    /** @return string */
    public function getRequestUri()
    {
        return $this->requestUri;
    }

    /** @return string */
    public function getCountry()
    {
        return $this->country;
    }

    /** @return string */
    public function getBypassCookie()
    {
        return $this->bypassCookie;
    }

    /**
     * @return array<string, string>
     */
    public function getParams()
    {
        return $this->params;
    }

    /**
     * Все GET-параметры запроса как есть.
     *
     * В отличие от getParams(), содержит любой параметр из query string,
     * а не только UTM и клик-идентификаторы.
     *
     * @return array<string, string>
     */
    public function getQuery()
    {
        return $this->query;
    }

    /**
     * Значение GET-параметра ('' если отсутствует). Аналог Utils::getParam().
     *
     * @param string $key
     * @return string
     */
    public function param($key)
    {
        $value = isset($this->params[$key]) ? $this->params[$key] : '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Есть ли непустое значение хотя бы у одного из переданных ключей.
     *
     * @param string[] $keys
     * @return bool
     */
    public function hasAnyParam(array $keys)
    {
        foreach ($keys as $key) {
            if ($this->param((string) $key) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Двухбуквенный код страны для журнала ('--' если заголовок отсутствовал).
     *
     * @return string
     */
    public function countryCode()
    {
        return $this->country !== '' && strlen($this->country) >= 2
            ? substr($this->country, 0, 2)
            : '--';
    }

    /**
     * Путь запроса без query string (для правил статики).
     *
     * @return string
     */
    public function path()
    {
        $path = @parse_url($this->requestUri, PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }

    /**
     * Расширение запрошенного файла в нижнем регистре ('' если нет).
     *
     * @return string
     */
    public function extension()
    {
        return strtolower(pathinfo($this->path(), PATHINFO_EXTENSION));
    }

    /**
     * Установлена ли кука _bypass со значением '1'.
     *
     * @return bool
     */
    public function hasBypassCookie()
    {
        return $this->bypassCookie === '1';
    }

    /**
     * Список стран из настройки в верхнем регистре.
     *
     * @param string|null $raw
     * @return string[]
     */
    public static function countries($raw)
    {
        return array_map('strtoupper', Csv::parse($raw));
    }
}
