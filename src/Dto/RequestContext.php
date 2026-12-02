<?php

declare(strict_types=1);

namespace acme\webguard\Dto;

use acme\webguard\Support\Csv;

/**
 * Иммутабельный контекст запроса.
 *
 * Заменяет массив `$this->ctx` из Joomla-плагина (buildRequestContext()),
 * который собирался из $_SERVER/$_GET/$_COOKIE вручную. Собирается один раз
 * в ContextFactory и передаётся во все guard'ы.
 *
 * @package acme\webguard\Dto
 */
final class RequestContext
{
    /**
     * @param array<string, string> $params GET-параметры (UTM, клик-идентификаторы, токен капчи)
     */
    public function __construct(
        public readonly string $ip,
        public readonly string $userAgent,
        public readonly string $referrer,
        public readonly string $requestUri,
        public readonly string $country,
        public readonly string $bypassCookie,
        public readonly array $params = [],
    ) {
    }

    /**
     * Значение GET-параметра ('' если отсутствует). Аналог Utils::getParam().
     */
    public function param(string $key): string
    {
        $value = $this->params[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Есть ли непустое значение хотя бы у одного из переданных ключей.
     *
     * @param string[] $keys
     */
    public function hasAnyParam(array $keys): bool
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
     */
    public function countryCode(): string
    {
        return $this->country !== '' && strlen($this->country) >= 2
            ? substr($this->country, 0, 2)
            : '--';
    }

    /**
     * Путь запроса без query string (для правил статики).
     */
    public function path(): string
    {
        $path = @parse_url($this->requestUri, PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }

    /**
     * Расширение запрошенного файла в нижнем регистре ('' если нет).
     */
    public function extension(): string
    {
        return strtolower(pathinfo($this->path(), PATHINFO_EXTENSION));
    }

    /**
     * Установлена ли кука _bypass со значением '1'.
     */
    public function hasBypassCookie(): bool
    {
        return $this->bypassCookie === '1';
    }

    /**
     * Список стран из настройки в верхнем регистре.
     *
     * @return string[]
     */
    public static function countries(?string $raw): array
    {
        return array_map('strtoupper', Csv::parse($raw));
    }
}
