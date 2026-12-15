<?php

/**
 * Сопоставление хоста с шаблоном домена.
 *
 * Перенос AdvancedWebGuardUtils::matchDomain(). Поддерживаются:
 *   - точный домен:      example.com
 *   - wildcard:          *.example.com (только поддомены, сам домен — нет)
 *   - частичный домен:   yandex → yandex.ru, yandex.com, sub.yandex.kz
 *
 * @package alexdotby\webguard\Support
 */

namespace alexdotby\webguard\Support;

final class DomainMatcher
{
    /**
     * @param string $host    Хост (регистр не важен, приводится к нижнему)
     * @param string $pattern Шаблон из настройки
     * @return bool
     */
    public static function match($host, $pattern)
    {
        $host    = strtolower(trim($host));
        $pattern = strtolower(trim($pattern));

        if ($host === '' || $pattern === '') {
            return false;
        }

        // Wildcard: *.example.com → ожидаем суффикс .example.com
        if (strpos($pattern, '*.') === 0) {
            $suffix    = substr($pattern, 1); // убираем '*', оставляем '.example.com'
            $suffixLen = strlen($suffix);

            return $suffixLen > 1
                && substr($host, -$suffixLen) === $suffix
                && strlen($host) >= $suffixLen + 1; // минимум 'x.example.com'
        }

        // Частичный домен (без точки — без доменной зоны)
        if (strpos($pattern, '.') === false) {
            $escaped = preg_quote($pattern, '/');

            return (bool) preg_match('/^(.*\.)?' . $escaped . '\./', $host);
        }

        return $host === $pattern;
    }

    /**
     * Проверяет хост по списку шаблонов.
     *
     * @param string   $host
     * @param string[] $patterns
     * @return bool
     */
    public static function matchAny($host, array $patterns)
    {
        foreach ($patterns as $pattern) {
            if (self::match($host, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Извлекает хост из URL referrer'а.
     *
     * @param string $url
     * @return string Хост в нижнем регистре или '' если разобрать не удалось
     */
    public static function hostFromUrl($url)
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $host = @parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }
}
