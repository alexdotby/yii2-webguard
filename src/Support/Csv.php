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
     *   Имя:домен1,домен2[;owner=слово1|слово2][;range=CIDR1,CIDR2]
     *
     * Например:
     *   Googlebot:googlebot.com,google.com;owner=google|gogl;range=66.249.64.0/19
     *   Meta:fb.com;owner=meta platforms|facebook|fb-block;range=57.141.6.0/24
     *
     * Домены нужны для обратного DNS, owner — слова-владельцы для WHOIS,
     * range — сети робота (нужны тем, у кого нет обратной зоны: проверка
     * по PTR для них не срабатывает никогда). Необязательные части
     * попадают в тот же массив значений: разбирать их — дело
     * BotMatcher::domainsOf()/ownersOf()/rangesOf().
     *
     * Строки без ':' или с пустым именем игнорируются.
     *
     * @param string|null $raw
     * @return array<string, string[]> [имя_бота => [значение, ...]]
     */
    public static function knownBots($raw)
    {
        $bots = [];

        foreach (self::multiline($raw) as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }

            $name  = trim(substr($line, 0, $colonPos));
            $value = trim(substr($line, $colonPos + 1));

            if ($name === '' || $value === '') {
                continue;
            }

            // ';' отделяет необязательные части от списка доменов.
            // Разделитель ';' выбран потому, что ',' занята внутри
            // списков, а '|' — внутри owner.
            $parts = explode(';', $value);

            $domains = self::parse(array_shift($parts));
            $values  = $domains;

            foreach ($parts as $part) {
                $part = trim($part);

                if ($part !== '') {
                    $values[] = $part;
                }
            }

            // Строка без единого домена, но с owner/range тоже осмысленна
            // (робот опознаётся только по сети), поэтому проверяем итог,
            // а не исходный список.
            if ($values === []) {
                continue;
            }

            $bots[$name] = $values;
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
