<?php

/**
 * Сопоставление URL с масками из белого/чёрного списка.
 *
 * Перенос AdvancedWebGuardUtils::matchUrl() с сохранением семантики,
 * согласованной с генератором nginx-конфига:
 *   - шаблон без '*' — совпадение по вхождению подстроки (регистронезависимо),
 *     что позволяет задавать пути вместе с query string;
 *   - шаблон с '*'  — полное совпадение маски (regex заякорен ^...$).
 *
 * @package alexdotby\webguard\Support
 */

namespace alexdotby\webguard\Support;

final class UrlMatcher
{
    /**
     * @param string $url     URI запроса (например '/catalog/item?utm_source=x')
     * @param string $pattern Шаблон-маска: /wp-login.php, /catalog/*, *?option=com_users*
     * @return bool
     */
    public static function match($url, $pattern)
    {
        $url     = trim($url);
        $pattern = trim($pattern);

        if ($url === '' || $pattern === '') {
            return false;
        }

        if (strpos($pattern, '*') === false) {
            return stripos($url, $pattern) !== false;
        }

        return (bool) preg_match('/^' . self::maskToRegex($pattern) . '$/i', $url);
    }

    /**
     * Проверяет URL по списку масок.
     *
     * @param string   $url
     * @param string[] $patterns
     * @return bool
     */
    public static function matchAny($url, array $patterns)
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
     * @param string $pattern
     * @return string
     */
    public static function maskToRegex($pattern)
    {
        return str_replace('\*', '.*', preg_quote($pattern, '/'));
    }

    /**
     * Экранирует маску для nginx-regex (~*), заменяя '*' на '.*'.
     *
     * Nginx использует PCRE, поэтому экранируются все спецсимволы,
     * кроме звёздочки, которая становится квантификатором.
     *
     * @param string $pattern
     * @return string
     */
    public static function maskToNginxRegex($pattern)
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
     *
     * @param string $pattern
     * @return bool
     */
    public static function hasWildcard($pattern)
    {
        return strpos($pattern, '*') !== false;
    }
}
