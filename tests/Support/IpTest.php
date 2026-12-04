<?php

/**
 * Тесты проверки IP/CIDR — семантика 1:1 с AdvancedWebGuardUtils::ipInCidr().
 *
 * @package alexdotby\webguard\tests\Support
 */

namespace alexdotby\webguard\tests\Support;

use alexdotby\webguard\Support\Ip;
use PHPUnit\Framework\TestCase;

class IpTest extends TestCase
{
    public function testExactMatchWithoutMask()
    {
        self::assertTrue(Ip::inCidr('192.168.1.1', '192.168.1.1'));
        self::assertFalse(Ip::inCidr('192.168.1.1', '192.168.1.2'));
    }

    public function testIpv4Cidr()
    {
        self::assertTrue(Ip::inCidr('10.1.2.3', '10.0.0.0/8'));
        self::assertTrue(Ip::inCidr('192.168.1.255', '192.168.1.0/24'));
        self::assertFalse(Ip::inCidr('192.168.2.1', '192.168.1.0/24'));
    }

    public function testPartialByteMask()
    {
        // /25 — половина последнего байта
        self::assertTrue(Ip::inCidr('192.168.1.127', '192.168.1.0/25'));
        self::assertFalse(Ip::inCidr('192.168.1.128', '192.168.1.0/25'));
    }

    public function testIpv6Cidr()
    {
        self::assertTrue(Ip::inCidr('2001:db8::1', '2001:db8::/32'));
        self::assertFalse(Ip::inCidr('2001:db9::1', '2001:db8::/32'));
    }

    public function testFamilyMismatchReturnsFalse()
    {
        self::assertFalse(Ip::inCidr('192.168.1.1', '2001:db8::/32'));
        self::assertFalse(Ip::inCidr('2001:db8::1', '192.168.1.0/24'));
    }

    public function testInvalidInputReturnsFalseWithoutWarning()
    {
        self::assertFalse(Ip::inCidr('not-an-ip', '10.0.0.0/8'));
        self::assertFalse(Ip::inCidr('10.0.0.1', 'garbage/8'));
        self::assertFalse(Ip::inCidr('', '10.0.0.0/8'));
        self::assertFalse(Ip::inCidr('10.0.0.1', ''));
    }

    public function testOutOfRangeMaskReturnsFalse()
    {
        self::assertFalse(Ip::inCidr('10.0.0.1', '10.0.0.0/33'));
        self::assertFalse(Ip::inCidr('10.0.0.1', '10.0.0.0/-1'));
    }

    public function testInAny()
    {
        self::assertTrue(Ip::inAny('8.8.8.8', ['1.1.1.1', '8.8.8.0/24']));
        self::assertFalse(Ip::inAny('9.9.9.9', ['1.1.1.1', '8.8.8.0/24']));
        self::assertFalse(Ip::inAny('8.8.8.8', []));
    }
}
