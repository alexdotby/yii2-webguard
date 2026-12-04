<?php

/**
 * Определение поисковых роботов по User-Agent.
 *
 * Перенос AdvancedWebGuardUtils::isSearchBot() плюс выделенный метод
 * detectBot(), который возвращает имя совпавшего бота — он нужен
 * BotdetectGuard и Logger'у (в Joomla это было реализовано дважды:
 * цикл в Geoblock и отдельный цикл в Botdetect).
 *
 * @package alexdotby\webguard\Support
 */

namespace alexdotby\webguard\Support;

final class BotMatcher
{
    /**
     * Является ли User-Agent известным поисковым роботом.
     *
     * @param string                  $userAgent
     * @param array<string, string[]> $knownBots Результат Csv::knownBots()
     * @return bool
     */
    public static function isSearchBot($userAgent, array $knownBots)
    {
        return self::detectBot($userAgent, $knownBots) !== null;
    }

    /**
     * Возвращает имя первого совпавшего бота или null.
     *
     * Совпадение — регистронезависимое вхождение имени бота в User-Agent.
     * Порядок перебора — порядок объявления в настройке.
     *
     * @param string                  $userAgent
     * @param array<string, string[]> $knownBots
     * @return string|null
     */
    public static function detectBot($userAgent, array $knownBots)
    {
        if ($userAgent === '' || $knownBots === []) {
            return null;
        }

        foreach (array_keys($knownBots) as $botName) {
            if (stripos($userAgent, (string) $botName) !== false) {
                return (string) $botName;
            }
        }

        return null;
    }

    /**
     * Разрешённые домены для конкретного бота.
     *
     * @param string                  $botName
     * @param array<string, string[]> $knownBots
     * @return string[]
     */
    public static function domainsOf($botName, array $knownBots)
    {
        return isset($knownBots[$botName]) ? $knownBots[$botName] : [];
    }
}
