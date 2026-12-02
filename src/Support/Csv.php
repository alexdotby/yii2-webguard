<?php

declare(strict_types=1);

namespace acme\webguard\Support;

/**
 * Разбор строк настроек в массивы.
 *
 * Замена AdvancedWebGuardUtils::parseCsv()/parseMultiline()/parseKnownBots().
 * Все методы чистые и статические — легко тестируются.
 *
 * @package acme\webguard\Support
 */
final class Csv
{
    /**
     * Разбирает CSV-строку в массив непустых значений (пробелы обрезаются).
     *
     * @return string[]
     */
    public static function parse(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn(string $v): bool => $v !== ''
        ));
    }

    /**
     * Разбирает многострочный параметр в массив непустых строк.
     *
     * Поддерживает и \r\n, и \n (в Joomla-конфиге значения хранились с \n).
     *
     * @return string[]
     */
    public static function multiline(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        return array_values(array_filter(
            array_map('trim', $lines),
            static fn(string $v): bool => $v !== ''
        ));
    }

    /**
     * Разбирает параметр botdetect_known_bots.
     *
     * Формат строки:
     *   Googlebot:googlebot.com,google.com
     *   YandexBot:yandex.ru,yandex.com,yandex.net
     *
     * Строки без ':' или с пустым именем/доменами игнорируются.
     *
     * @return array<string, string[]> [имя_бота => [домен, ...]]
     */
    public static function knownBots(?string $raw): array
    {
        $bots = [];

        foreach (self::multiline($raw) as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }

            $name    = trim(substr($line, 0, $colonPos));
            $domains = trim(substr($line, $colonPos + 1));

            if ($name === '' || $domains === '') {
                continue;
            }

            $bots[$name] = self::parse($domains);
        }

        return $bots;
    }

    /**
     * Разбирает строку с расширениями статики и нормализует их для nginx/regex.
     *
     * @param string[] $fallback Значения, если список пуст
     * @return string[]
     */
    public static function staticExtensions(?string $raw, array $fallback = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif']): array
    {
        $safe = [];

        foreach (self::parse($raw) as $ext) {
            $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext)) ?? '';
            if ($ext !== '') {
                $safe[] = $ext;
            }
        }

        return $safe !== [] ? array_values(array_unique($safe)) : $fallback;
    }
}
