<?php

/**
 * Прогон юнит-тестов WebGuard без composer install.
 *
 * Файлы тестов написаны как обычные PHPUnit-тесты; здесь подключается
 * минимальный шим (tests/manual/phpunit-shim.php), поэтому в CI те же файлы
 * запускаются штатным phpunit'ом.
 *
 * Запуск: php tests/manual/run-tests.php
 */

require __DIR__ . '/phpunit-shim.php';

// Часть сервисов наследует yii\base\Component, поэтому без установленного Yii
// подключаем минимальные заглушки. В CI с vendor/autoload.php они не нужны.
if (!class_exists('yii\base\Component')) {
    require __DIR__ . '/yii-stubs.php';
}

spl_autoload_register(function ($class) {
    $prefix = 'alexdotby\\webguard\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $base     = dirname(__DIR__, 2);

    foreach (['/src/', '/tests/'] as $dir) {
        $file = $base . $dir . $relative . '.php';
        if (is_file($file)) {
            require $file;

            return;
        }
    }
});

$files = array_merge(
    glob(__DIR__ . '/../Support/*Test.php'),
    glob(__DIR__ . '/../Service/*Test.php')
);

$passed = 0;
$failed = 0;

foreach ($files as $file) {
    require $file;

    // Namespace выводится из имени каталога: tests/Support → ...\tests\Support,
    // tests/Service → ...\tests\Service.
    $class = 'alexdotby\\webguard\\tests\\' . basename(dirname($file)) . '\\' . basename($file, '.php');

    if (!class_exists($class)) {
        echo "SKIP  {$class} (класс не найден)\n";
        continue;
    }

    $reflection = new ReflectionClass($class);
    $instance   = $reflection->newInstance();

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (strpos($method->getName(), 'test') !== 0) {
            continue;
        }

        try {
            // setUp() вызывается перед каждым тестом, как в PHPUnit.
            // Метод protected, поэтому в PHP 7.1 нужно открыть доступ явно
            // (setAccessible(true)) — без него ReflectionMethod::invoke падает.
            if ($reflection->hasMethod('setUp')) {
                $setUp = $reflection->getMethod('setUp');
                if (method_exists($setUp, 'setAccessible')) {
                    $setUp->setAccessible(true);
                }
                $setUp->invoke($instance);
            }

            $method->invoke($instance);
            $passed++;
            echo "ok    {$class}::{$method->getName()}\n";
        } catch (Throwable $e) {
            $failed++;
            echo "FAIL  {$class}::{$method->getName()}\n";
            echo '      ' . $e->getMessage() . "\n";
        }
    }
}

echo "\n========================================\n";
echo "Пройдено: {$passed}, провалено: {$failed}\n";
echo "========================================\n";

exit($failed === 0 ? 0 : 1);
