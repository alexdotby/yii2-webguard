<?php

/**
 * Обнаружение провалившегося reload nginx.
 *
 * Запуск: php tests/manual/probe-nginx-errorlog.php
 *
 * Зачем. `nginx -s reload` возвращает КОД 0, даже когда новая конфигурация
 * не применилась: рабочий процесс пишет отказ в error.log и продолжает
 * работать по СТАРОЙ конфигурации. Проверено на настоящем nginx 1.27.4
 * (tests/manual/nginx-lab/probe-nginx-log.py, секция 3):
 *
 *     nginx -t        -> код 1
 *     nginx -s reload -> код 0
 *     error.log       -> [emerg] ... failed
 *     старый процесс  -> продолжает обслуживать запросы
 *
 * До этой правки `NginxSync` считал такой reload успешным, и владелец видел
 * «Синхронизация выполнена», хотя nginx продолжал работать по прежним
 * правилам — в частности, файл журнала блокировок не создавался.
 *
 * Проба работает на НАСТОЯЩЕМ классе NginxErrorLog и проверяет, что:
 *   - дописанные строки отличаются от уже бывших (старые ошибки не выдаются
 *     за новые — иначе после первой же ошибки каждый reload «падал» бы);
 *   - отказ по нашему пути распознаётся;
 *   - отказы по чужим путям игнорируются;
 *   - предупреждения (warn) не считаются провалом.
 */

require __DIR__ . '/yii-stubs.php';

spl_autoload_register(function ($class) {
    $prefix = 'alexdotby\\webguard\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $rel  = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__, 2) . '/src/' . $rel . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use alexdotby\webguard\Service\Nginx\NginxErrorLog;

$fails = 0;

function fail(&$fails, $msg)
{
    $fails++;
    echo "  FAIL: $msg\n";
}

$tmp = sys_get_temp_dir() . '/wg-errorlog-probe-' . getmypid();
@mkdir($tmp, 0777, true);

$log = $tmp . '/error.log';
file_put_contents($log, '');

/**
 * Класс с подменённым списком журналов: настоящий сканирует /var/log/nginx,
 * которого на этой машине нет.
 */
class ProbeErrorLog extends NginxErrorLog
{
    public $file = '';

    public function candidates()
    {
        return [$this->file];
    }
}

$reader = new ProbeErrorLog();
$reader->file = $log;

$ourPath = '/etc/nginx/webguard/webguard-blocked.auto.conf';

// ===============================================================
echo "### 1. Старые записи не выдаются за новые\n\n";

file_put_contents(
    $log,
    "2026/01/01 10:00:00 [emerg] 1#1: CreateFile() \"" . $ourPath . "\" failed (2: No such file)\n"
);

$marks = $reader->marks();
echo "  метка снята, размер журнала: " . $marks[$log] . " байт\n";

// Ничего не дописывалось — новых ошибок быть не должно.
$entries = $reader->newEntries($marks);
echo "  новых записей: " . count($entries) . "\n";

if ($entries !== []) {
    fail($fails, 'в журнале нет новых строк, а проба их нашла');
} else {
    echo "  → старая ошибка повторно не всплывает\n";
}
echo "\n";

// ===============================================================
echo "### 2. Отказ по нашему пути распознаётся\n\n";

file_put_contents(
    $log,
    "2026/01/01 10:05:00 [emerg] 2#2: CreateFile() \"" . $ourPath . "\" failed (13: Permission denied)\n",
    FILE_APPEND
);

$entries    = $reader->newEntries($marks);
$rejections = $reader->rejections($entries, [$ourPath, '/etc/nginx/conf.d/webguard-maps.auto.conf']);

echo "  новых записей  : " . count($entries) . "\n";
echo "  отказов найдено: " . count($rejections) . "\n";
foreach ($rejections as $r) {
    echo "    " . substr($r['line'], 0, 88) . "\n";
}

if (count($rejections) !== 1) {
    fail($fails, 'ожидался ровно один отказ, найдено ' . count($rejections));
} else {
    echo "  → отказ обнаружен: sync-nginx отметит reload провалившимся\n";
}
echo "\n";

// ===============================================================
echo "### 3. Отказ по чужому пути игнорируется\n\n";

// Метку снимаем ДО дописывания: иначе в «новые» попадёт и запись из секции 2.
$marks2 = $reader->marks();

file_put_contents(
    $log,
    "2026/01/01 10:10:00 [emerg] 3#3: CreateFile() \"/etc/nginx/other-site/conf\" failed (2: No such file)\n",
    FILE_APPEND
);

$entries2    = $reader->newEntries($marks2);
$rejections2 = $reader->rejections($entries2, [$ourPath]);

echo "  новых записей  : " . count($entries2) . "\n";
echo "  наших отказов  : " . count($rejections2) . "\n";

if ($rejections2 !== []) {
    fail($fails, 'отказ чужого сайта принят за наш: ложное срабатывание');
} else {
    echo "  → чужие отказы не влияют на наш результат\n";
}
echo "\n";

// ===============================================================
echo "### 4. Предупреждения не считаются провалом\n\n";

$marks3 = $reader->marks();

file_put_contents(
    $log,
    "2026/01/01 10:15:00 [warn] 4#4: conflicting server name \"" . $ourPath . "\" on 0.0.0.0:80\n",
    FILE_APPEND
);

$entries3    = $reader->newEntries($marks3);
$rejections3 = $reader->rejections($entries3, [$ourPath]);

echo "  новых записей  : " . count($entries3) . "\n";
echo "  наших отказов  : " . count($rejections3) . "\n";

if ($rejections3 !== []) {
    fail($fails, '[warn] принят за провал reload');
} else {
    echo "  → предупреждение не считается провалом\n";
}
echo "\n";

// ===============================================================
echo "### 5. Ротация журнала не ломает проверку\n\n";

// Метку снимаем на БОЛЬШОМ журнале, затем пересоздаём его коротким —
// именно так выглядит logrotate.
file_put_contents($log, str_repeat("padding line\n", 200));
$marks4 = $reader->marks();

file_put_contents(
    $log,
    "2026/01/01 11:00:00 [emerg] 5#5: CreateFile() \"" . $ourPath . "\" failed (13: Permission denied)\n"
);

$entries4    = $reader->newEntries($marks4);
$rejections4 = $reader->rejections($entries4, [$ourPath]);

echo "  метка была на размере : " . $marks4[$log] . " байт\n";
echo "  новых записей         : " . count($entries4) . "\n";
echo "  наших отказов         : " . count($rejections4) . "\n";

if (count($rejections4) !== 1) {
    fail($fails, 'после ротации журнала отказ не найден (смещение читается неверно)');
} else {
    echo "  → журнал пересоздан, отказ всё равно найден\n";
}
echo "\n";

// Уборка.
@unlink($log);
@rmdir($tmp);

echo $fails === 0 ? "ВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n" : "ПРОВАЛЕНО: $fails\n";
exit($fails === 0 ? 0 : 1);
