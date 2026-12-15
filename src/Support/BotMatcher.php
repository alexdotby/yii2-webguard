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
     * Из общего списка исключаются слова-владельцы (`owner=`) и
     * IP/CIDR-диапазоны: домен и CIDR проверяются этапом DNS, а владелец
     * нужен только WHOIS-этапу.
     *
     * @param string                  $botName
     * @param array<string, string[]> $knownBots
     * @return string[]
     */
    public static function domainsOf($botName, array $knownBots)
    {
        $parts = isset($knownBots[$botName]) ? $knownBots[$botName] : [];
        $domains = [];

        foreach ($parts as $part) {
            $part = trim((string) $part);

            if ($part === '' || strpos($part, '=') !== false || strpos($part, '/') !== false) {
                continue;
            }

            $domains[] = $part;
        }

        return $domains;
    }

    /**
     * Слова-владельцы (`owner=meta,facebook`) для конкретного бота.
     *
     * Нужны WHOIS-этапу: сервисные домены бота в whois-выводе не
     * встречаются, а имя оператора-владельца сети — встречается.
     *
     * @param string                  $botName
     * @param array<string, string[]> $knownBots
     * @return string[]
     */
    public static function ownersOf($botName, array $knownBots)
    {
        $parts = isset($knownBots[$botName]) ? $knownBots[$botName] : [];
        $owners = [];

        foreach ($parts as $part) {
            $part = trim((string) $part);

            if (strncmp($part, 'owner=', 6) !== 0) {
                continue;
            }

            foreach (explode('|', substr($part, 6)) as $owner) {
                $owner = trim($owner);

                if ($owner !== '') {
                    $owners[] = $owner;
                }
            }
        }

        return $owners;
    }

    /**
     * IP/CIDR-диапазоны, закреплённые за ботом вручную.
     *
     * Нужны для роботов, которые не имеют обратной зоны: например, сети
     * Meta (57.141.6.0/24) не разворачиваются в meta.com, поэтому
     * FCrDNS для них не срабатывает в принципе.
     *
     * @param string                  $botName
     * @param array<string, string[]> $knownBots
     * @return string[]
     */
    public static function rangesOf($botName, array $knownBots)
    {
        $parts = isset($knownBots[$botName]) ? $knownBots[$botName] : [];
        $ranges = [];

        foreach ($parts as $part) {
            $part = trim((string) $part);

            if ($part === '') {
                continue;
            }

            // 'range=1.2.3.0/24,5.6.7.8' — префикс отбрасываем, иначе
            // ipInRanges() получит 'range=1.2.3.0/24' и не сработает.
            if (strncmp($part, 'range=', 6) === 0) {
                $part = substr($part, 6);
            } elseif (strpos($part, '=') !== false) {
                continue; // owner= и прочие необязательные части
            }

            foreach (explode(',', $part) as $range) {
                $range = trim($range);

                if ($range !== '') {
                    $ranges[] = $range;
                }
            }
        }

        return $ranges;
    }

    /**
     * Входит ли IP в один из диапазонов (IPv4, формат CIDR или точный IP).
     *
     * @param string   $ip
     * @param string[] $ranges
     * @return bool
     */
    public static function ipInRanges($ip, array $ranges)
    {
        $ipLong = ip2long($ip);

        if ($ipLong === false) {
            return false; // IPv6 и мусор сюда не попадают
        }

        foreach ($ranges as $range) {
            $range = trim((string) $range);

            if ($range === '') {
                continue;
            }

            if (strpos($range, '/') === false) {
                if (ip2long($range) === $ipLong) {
                    return true;
                }

                continue;
            }

            $parts = explode('/', $range, 2);
            $net   = ip2long($parts[0]);
            $bits  = (int) $parts[1];

            if ($net === false || $bits < 0 || $bits > 32) {
                continue;
            }

            $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));

            if (($ipLong & $mask) === ($net & $mask)) {
                return true;
            }
        }

        return false;
    }
}
