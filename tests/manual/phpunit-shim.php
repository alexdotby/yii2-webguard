<?php

declare(strict_types=1);

/**
 * Минимальная замена PHPUnit для прогона тестов без composer install.
 *
 * Реализует только те assert-методы, которые используют тесты WebGuard,
 * поэтому файлы тестов остаются обычными PHPUnit-тестами и запускаются
 * штатным phpunit'ом в CI.
 *
 * Запуск: php tests/manual/run-tests.php
 */

namespace PHPUnit\Framework {

    class AssertionFailure extends \Exception
    {
    }

    class TestCase
    {
        protected function setUp(): void
        {
        }

        protected function tearDown(): void
        {
        }

        public static function assertSame($expected, $actual, string $message = ''): void
        {
            if ($expected !== $actual) {
                throw new AssertionFailure(
                    ($message !== '' ? $message . ' — ' : '')
                    . 'ожидалось ' . var_export($expected, true)
                    . ', получено ' . var_export($actual, true)
                );
            }
        }

        public static function assertTrue($actual, string $message = ''): void
        {
            if ($actual !== true) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось true, получено ' . var_export($actual, true));
            }
        }

        public static function assertFalse($actual, string $message = ''): void
        {
            if ($actual !== false) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось false, получено ' . var_export($actual, true));
            }
        }

        public static function assertNull($actual, string $message = ''): void
        {
            if ($actual !== null) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось null');
            }
        }

        public static function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
        {
            if (!str_contains($haystack, $needle)) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'строка не содержит ' . var_export($needle, true));
            }
        }
    }
}
