<?php

declare(strict_types=1);

namespace acme\webguard\tests\Support;

use acme\webguard\Support\Csv;
use PHPUnit\Framework\TestCase;

/**
 * Тесты разбора строк настроек.
 */
class CsvTest extends TestCase
{
    public function testParseCsvTrimsAndDropsEmpty(): void
    {
        self::assertSame(['RU', 'CN', 'IR'], Csv::parse(' RU, CN ,, IR '));
        self::assertSame([], Csv::parse(''));
        self::assertSame([], Csv::parse(null));
    }

    public function testMultilineHandlesBothLineEndings(): void
    {
        self::assertSame(['a', 'b', 'c'], Csv::multiline("a\r\nb\n\nc"));
        self::assertSame([], Csv::multiline('   '));
    }

    public function testKnownBotsParsesNameAndDomains(): void
    {
        $bots = Csv::knownBots("Googlebot:googlebot.com,google.com\nYandexBot:yandex.ru,yandex.net");

        self::assertSame(['googlebot.com', 'google.com'], $bots['Googlebot']);
        self::assertSame(['yandex.ru', 'yandex.net'], $bots['YandexBot']);
    }

    public function testKnownBotsSkipsMalformedLines(): void
    {
        $bots = Csv::knownBots("no-colon-here\nBad:\n:domain.com\nOk:example.com");

        self::assertSame(['Ok' => ['example.com']], $bots);
    }

    public function testStaticExtensionsNormalizesAndFallsBack(): void
    {
        self::assertSame(['css', 'js'], Csv::staticExtensions('CSS, js'));
        // Точка срезается — как в buildStaticMap() Joomla-плагина
        // (preg_replace('/[^a-z0-9]/', '', $ext)), иначе nginx-regex получит точку.
        self::assertSame(['css', 'js', 'map'], Csv::staticExtensions('css,js,.map'));
        self::assertSame(['fallback'], Csv::staticExtensions('', ['fallback']));
    }
}
