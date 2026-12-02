<?php

declare(strict_types=1);

namespace acme\webguard\Support;

/**
 * Сопоставление URL с масками из белого/чёрного списка.
 *
 * Перенос AdvancedWebGuardUtils::matchUrl() с сохранением семантики,
 * согласованной с генератором nginx-конфига:
 *   - шаблон без '*' — совпадение по вхождению подстроки (регистронезависимо),
 *     что позволяет задавать пути вместе с query string;
 *   - шаблон с '*'  — полное совпадение маски (regex заякорен ^...$).
 *
 * @package acme\webguard\Support
 */
final class UrlMatcher
{
    /**
     * @param string $url     URI запроса (например '/catalog/item?utm_source=x')
     * @param string $pattern Шаблон-маска: /wp-login.php, /catalog/*, *?option=com_users*
     */
    public static function match(string $url, string $pattern): bool
    {
        $url     = trim($url);
        $pattern = trim($pattern);

        if ($url === '' || $pattern === '') {
            return false;
        }

        if (!str_contains($pattern, '*')) {
            return stripos($url, $pattern) !== false;
        }

        return (bool) preg_match('/^' . self::maskToRegex($pattern) . '$/i', $url);
    }

    /**
     * Проверяет URL по списку масок.
     *
     * @param string[] $patterns
     */
    public static function matchAny(string $url, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (self::match($url, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Превращает маску с '*' в тело регулярного выражения (без якорей).
     *
     * @internal используется также NginxConfigBuilder для согласованной генерации
     */
    public static function maskToRegex(string $pattern): string
    {
        return str_replace('\*', '.*', preg_quote($pattern, '/'));
    }

    /**
     * Экранирует маску для nginx-regex (~*), заменяя '*' на '.*'.
     *
     * Nginx использует PCRE, поэтому экранируются все спецсимволы,
     * кроме звёздочки, которая становится квантификатором.
     */
    public static function maskToNginxRegex(string $pattern): string
    {
        $placeholder = "\x00WILDCARD\x00";

        $escaped = str_replace('*', $placeholder, $pattern);
        foreach (['\\', '.', '+', '?', '[', ']', '(', ')', '{', '}', '^', '$', '|'] as $char) {
            $escaped = str_replace($char, '\\' . $char, $escaped);
        }

        return str_replace($placeholder, '.*', $escaped);
    }

    /**
     * Проверяет, содержит ли маска wildcard.
     */
    public static function hasWildcard(string $pattern): bool
    {
        return str_contains($pattern, '*');
    }
}
