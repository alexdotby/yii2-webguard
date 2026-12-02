<?php

declare(strict_types=1);

namespace acme\webguard\tests\Support;

use acme\webguard\Support\UrlMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Тесты сопоставления URL с масками.
 *
 * Ключевой контракт: семантика должна совпадать с генератором nginx-конфига
 * (NginxConfigBuilder::urlMap), иначе PHP-guard и nginx будут блокировать
 * разные URL.
 */
class UrlMatcherTest extends TestCase
{
    public function testExactPathMatchesBySubstring(): void
    {
        // Без масок — совпадение по вхождению (учитывает query string).
        self::assertTrue(UrlMatcher::match('/wp-login.php?foo=1', '/wp-login.php'));
        self::assertTrue(UrlMatcher::match('/catalog/item', '/catalog'));
        self::assertFalse(UrlMatcher::match('/catalog', '/blog'));
    }

    public function testCaseInsensitive(): void
    {
        self::assertTrue(UrlMatcher::match('/WP-LOGIN.PHP', '/wp-login.php'));
    }

    public function testWildcardIsAnchored(): void
    {
        self::assertTrue(UrlMatcher::match('/catalog/123', '/catalog/*'));
        self::assertTrue(UrlMatcher::match('/catalog/123/edit', '/catalog/*'));

        // '*' соответствует любой последовательности, включая '/' — как в
        // original-плагине (str_replace('\*', '.*')). Заякоренность означает,
        // что строка должна совпасть ЦЕЛИКОМ, а не содержать шаблон:
        self::assertFalse(UrlMatcher::match('/catalog', '/catalog/*'));
        self::assertFalse(UrlMatcher::match('/other/catalog/1', '/catalog/*'));

        // Маска с точным сегментом в середине.
        self::assertTrue(UrlMatcher::match('/catalog/123/edit', '/catalog/*/edit'));
    }

    public function testWildcardAtBothEnds(): void
    {
        self::assertTrue(UrlMatcher::match('/shop/?option=com_foo&view=cart', '*?option=com_foo*'));
        self::assertTrue(UrlMatcher::match('/any/admin/panel', '*admin*'));
        self::assertFalse(UrlMatcher::match('/any/user/panel', '*admin*'));
    }

    public function testEmptyInputsReturnFalse(): void
    {
        self::assertFalse(UrlMatcher::match('', '/x'));
        self::assertFalse(UrlMatcher::match('/x', ''));
    }

    public function testRegexSpecialCharactersAreEscaped(): void
    {
        // Точка в маске не должна работать как «любой символ».
        self::assertTrue(UrlMatcher::match('/wp-login.php', '/wp-login.php'));
        self::assertFalse(UrlMatcher::match('/wp-loginXphp', '/wp-login.php'));
    }

    public function testMatchAny(): void
    {
        self::assertTrue(UrlMatcher::matchAny('/callback/payment', ['/webhook/*', '/callback/*']));
        self::assertFalse(UrlMatcher::matchAny('/other', ['/webhook/*', '/callback/*']));
        self::assertFalse(UrlMatcher::matchAny('/other', []));
    }

    public function testNginxRegexConversion(): void
    {
        // '*' → '.*', спецсимволы экранированы.
        self::assertSame('/catalog/.*', UrlMatcher::maskToNginxRegex('/catalog/*'));
        self::assertSame('/wp-login\\.php', UrlMatcher::maskToNginxRegex('/wp-login.php'));
        self::assertTrue(UrlMatcher::hasWildcard('*admin*'));
        self::assertFalse(UrlMatcher::hasWildcard('/admin'));
    }
}
