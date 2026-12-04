<?php

/**
 * Bootstrap для PHPUnit.
 *
 * Тесты уровня Support/* и Service/* проверяют чистые функции и не требуют
 * приложения, поэтому здесь подключается только автозагрузчик Composer.
 *
 * Для интеграционных тестов (конвейер проверок, генерация nginx) нужен
 * загруженный Yii-контейнер — такие тесты подключают его самостоятельно
 * через tests/manual/yii-stubs.php или полноценное приложение.
 */

$autoload = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;

    return;
}

// Fallback: PSR-4 автозагрузка без Composer (php tests/manual/run-tests.php).
spl_autoload_register(function ($class) {
    $prefix = 'alexdotby\\webguard\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file     = dirname(__DIR__) . '/src/' . $relative . '.php';

    if (is_file($file)) {
        require $file;
    }
});
