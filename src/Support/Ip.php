<?php

/**
 * Проверка IP-адресов и CIDR-подсетей.
 *
 * Перенос AdvancedWebGuardUtils::ipInCidr() без изменения семантики:
 * поддерживаются IPv4 и IPv6, несовпадение семейств адресов → false,
 * битые значения → false (без исключений и warning'ов).
 *
 * @package alexdotby\webguard\Support
 */

namespace alexdotby\webguard\Support;

final class Ip
{
    /**
     * Проверяет вхождение IP в одиночный адрес или CIDR-подсеть.
     *
     * @param string $ip   IP-адрес клиента (192.168.1.1, 2001:db8::1)
     * @param string $cidr Одиночный IP или подсеть (10.0.0.0/8, 2001:db8::/32)
     * @return bool
     */
    public static function inCidr($ip, $cidr)
    {
        $ip   = trim($ip);
        $cidr = trim($cidr);

        if ($ip === '' || $cidr === '') {
            return false;
        }

        // Точное совпадение (без маски)
        if (strpos($cidr, '/') === false) {
            return $ip === $cidr;
        }

        $parts  = explode('/', $cidr, 2);
        $subnet = $parts[0];
        $bits   = isset($parts[1]) ? $parts[1] : '';

        if (!ctype_digit($bits)) {
            return false;
        }
        $bits = (int) $bits;

        $ipBin     = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false) {
            return false;
        }

        $ipLen = strlen($ipBin);
        if ($ipLen !== strlen($subnetBin)) {
            return false; // несовпадение IPv4/IPv6
        }

        $totalBits = $ipLen * 8;
        if ($bits < 0 || $bits > $totalBits) {
            return false;
        }

        // Сравнение целых байт
        $fullBytes = intdiv($bits, 8);
        for ($i = 0; $i < $fullBytes; $i++) {
            if ($ipBin[$i] !== $subnetBin[$i]) {
                return false;
            }
        }

        // Побитовое сравнение остатка
        $remainingBits = $bits % 8;
        if ($remainingBits > 0 && $fullBytes < $ipLen) {
            $mask = 0xFF << (8 - $remainingBits);
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Проверяет IP по списку записей (одиночные адреса и CIDR).
     *
     * @param string   $ip
     * @param string[] $entries
     * @return bool
     */
    public static function inAny($ip, array $entries)
    {
        foreach ($entries as $entry) {
            if (self::inCidr($ip, (string) $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверяет, что строка — валидный IPv4/IPv6 адрес.
     *
     * @param string $ip
     * @return bool
     */
    public static function isValid($ip)
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }
}
