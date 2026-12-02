<?php

declare(strict_types=1);

namespace acme\webguard\Support;

/**
 * Сопоставление хоста с шаблоном домена.
 *
 * Перенос AdvancedWebGuardUtils::matchDomain(). Поддерживаются:
 *   - точный домен:      example.com
 *   - wildcard:          *.example.com (только поддомены, сам домен — нет)
 *   - частичный домен:   yandex → yandex.ru, yandex.com, sub.yandex.kz
 *
 * @package acme\webguard\Support
 */
final class DomainMatcher
{
    /**
     * @param string $host    Хост (регистр не важен, приводится к нижнему)
     * @param string $pattern Шаблон из настройки
     */
    public static function match(string $host, string $pattern): bool
    {
        $host    = strtolower(trim($host));
        $pattern = strtolower(trim($pattern));

        if ($host === '' || $pattern === '') {
            return false;
        }

        // Wildcard: *.example.com → ожидаем суффикс .example.com
        if (str_starts_with($pattern, '*.')) {
            $suffix    = substr($pattern, 1); // убираем '*', оставляем '.example.com'
            $suffixLen = strlen($suffix);

            return $suffixLen > 1
                && str_ends_with($host, $suffix)
                && strlen($host) >= $suffixLen + 1; // минимум 'x.example.com'
        }

        // Частичный домен (без точки — без доменной зоны)
        if (!str_contains($pattern, '.')) {
            $escaped = preg_quote($pattern, '/');

            return (bool) preg_match('/^(.*\.)?' . $escaped . '\./', $host);
        }

        return $host === $pattern;
    }

    /**
     * Проверяет хост по списку шаблонов.
     *
     * @param string[] $patterns
     */
    public static function matchAny(string $host, array $patterns): bool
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
     * @return string Хост в нижнем регистре или '' если разобрать не удалось
     */
    public static function hostFromUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $host = @parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }
}
