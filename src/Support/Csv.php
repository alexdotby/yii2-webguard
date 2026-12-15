<?php

/**
 * Разбор строк настроек в массивы.
 *
 * Замена AdvancedWebGuardUtils::parseCsv()/parseMultiline()/parseKnownBots().
 * Все методы чистые и статические — легко тестируются.
 *
 * @package alexdotby\webguard\Support
 */

namespace alexdotby\webguard\Support;

final class Csv
{
    /**
     * Разбирает CSV-строку в массив непустых значений (пробелы обрезаются).
     *
     * @param string|null $raw
     * @return string[]
     */
    public static function parse($raw)
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            function ($value) {
                return $value !== '';
            }
        ));
    }

    /**
     * Разбирает многострочный параметр в массив непустых строк.
     *
     * Поддерживает и \r\n, и \n (в Joomla-конфиге значения хранились с \n).
     *
     * @param string|null $raw
     * @return string[]
     */
    public static function multiline($raw)
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        if ($lines === false) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', $lines),
            function ($value) {
                return $value !== '';
            }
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
     * @param string|null $raw
     * @return array<string, string[]> [имя_бота => [домен, ...]]
     */
    public static function knownBots($raw)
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
     * @param string|null $raw
     * @param string[]    $fallback Значения, если список пуст
     * @return string[]
     */
    public static function staticExtensions($raw, array $fallback = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif'])
    {
        $safe = [];

        foreach (self::parse($raw) as $ext) {
            $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext));
            if ($ext !== '' && $ext !== null) {
                $safe[] = $ext;
            }
        }

        return $safe !== [] ? array_values(array_unique($safe)) : $fallback;
    }
}
