<?php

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
        protected function setUp()
        {
        }

        protected function tearDown()
        {
        }

        public static function assertSame($expected, $actual, $message = '')
        {
            if ($expected !== $actual) {
                throw new AssertionFailure(
                    ($message !== '' ? $message . ' — ' : '')
                    . 'ожидалось ' . var_export($expected, true)
                    . ', получено ' . var_export($actual, true)
                );
            }
        }

        public static function assertTrue($actual, $message = '')
        {
            if ($actual !== true) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось true, получено ' . var_export($actual, true));
            }
        }

        public static function assertFalse($actual, $message = '')
        {
            if ($actual !== false) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось false, получено ' . var_export($actual, true));
            }
        }

        public static function assertNull($actual, $message = '')
        {
            if ($actual !== null) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось null');
            }
        }

        public static function assertNotNull($actual, $message = '')
        {
            if ($actual === null) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'ожидалось не null');
            }
        }

        public static function assertStringContainsString($needle, $haystack, $message = '')
        {
            if (strpos($haystack, $needle) === false) {
                throw new AssertionFailure(($message !== '' ? $message . ' — ' : '') . 'строка не содержит ' . var_export($needle, true));
            }
        }
    }
}
