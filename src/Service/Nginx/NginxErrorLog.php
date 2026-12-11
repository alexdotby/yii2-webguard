<?php

/**
 * Чтение журнала ошибок nginx.
 *
 * Зачем отдельный класс. `nginx -s reload` возвращает КОД 0, даже когда новый
 * конфиг не применился: рабочий процесс пишет отказ в error.log и продолжает
 * работать по СТАРОЙ конфигурации. Проверено на nginx 1.27.4:
 *
 *     nginx -t                        -> код 1 (конфиг невалиден)
 *     nginx -s reload                 -> код 0 (успех!)
 *     error.log                       -> [emerg] CreateFile() ... failed
 *     старый процесс                  -> продолжает обслуживать запросы
 *
 * Поэтому судить об успехе reload по коду возврата нельзя — нужен взгляд в
 * error.log. Этим и занимается класс: запоминает размеры журналов до reload
 * и возвращает только ДОПИСАННЫЕ строки, чтобы старые ошибки не выдавались
 * за новые.
 *
 * Тот же поиск использует `yii webguard/doctor` (раздел 7b), поэтому логика
 * вынесена в одно место, а не продублирована.
 *
 * @package alexdotby\webguard\Service\Nginx
 */

namespace alexdotby\webguard\Service\Nginx;

class NginxErrorLog
{
    /**
     * Типовые места error.log на Plesk и Debian/Ubuntu.
     *
     * Пакет не знает, где лежит конфигурация сервера: он пишет только свои
     * фрагменты. Поэтому список — набор догадок, и отсутствие файлов не
     * считается ошибкой.
     *
     * @return string[]
     */
    public function candidates()
    {
        $files = [
            '/var/log/nginx/error.log',
            '/var/log/nginx/error_log',
        ];

        foreach ([
            '/var/log/nginx/*error*.log',
            '/var/www/vhosts/*/logs/error_log',
            '/var/www/vhosts/system/*/logs/error_log',
        ] as $pattern) {
            $found = @glob($pattern);
            if (is_array($found)) {
                $files = array_merge($files, $found);
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Запоминает текущие размеры журналов.
     *
     * @return array<string, int> путь => размер в байтах
     */
    public function marks()
    {
        // PHP кэширует результаты stat() на время запроса, поэтому без сброса
        // файл, дописанный после предыдущей проверки, покажет СТАРЫЙ размер.
        // Тогда метка окажется меньше реальной, и уже разобранные ошибки
        // прочитаются повторно — каждый reload объявлялся бы провалившимся.
        clearstatcache();

        $marks = [];

        foreach ($this->candidates() as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }

            $size = @filesize($file);
            if ($size !== false) {
                $marks[$file] = (int) $size;
            }
        }

        return $marks;
    }

    /**
     * Возвращает строки, дописанные в журналы ПОСЛЕ снятия меток.
     *
     * @param array<string, int> $marks
     * @return array<int, array{file: string, line: string}>
     */
    public function newEntries(array $marks)
    {
        $entries = [];

        foreach ($marks as $file => $offset) {
            // Тот же сброс, что и в marks(): иначе размер журнала, дописанного
            // после снятия метки, вернётся из кэша прежним, и новые строки
            // либо потеряются, либо прочитаются повторно.
            clearstatcache(true, $file);

            $size = @filesize($file);

            // Файл мог быть пересоздан при ротации — тогда читаем сначала.
            if ($size === false || $size < $offset) {
                $offset = 0;
            }

            $tail = $this->tailFrom($file, $offset);
            if ($tail === '') {
                continue;
            }

            foreach (preg_split('/\r\n|\r|\n/', $tail) as $line) {
                if (trim($line) === '') {
                    continue;
                }

                $entries[] = ['file' => $file, 'line' => trim($line)];
            }
        }

        return $entries;
    }

    /**
     * Отбирает строки-отказы, относящиеся к указанным путям.
     *
     * Проверяются только уровни emerg/alert: они означают, что рабочий
     * процесс отказался применять конфигурацию. Предупреждения (warn)
     * намеренно игнорируются, чтобы не выдавать их за провал reload.
     *
     * @param array<int, array{file: string, line: string}> $entries
     * @param string[]                                      $paths
     * @return array<int, array{file: string, line: string}>
     */
    public function rejections(array $entries, array $paths)
    {
        $needles = [];

        foreach ($paths as $path) {
            $path = (string) $path;
            if ($path !== '') {
                $needles[] = $path;
                $needles[] = basename($path);
            }
        }

        $result = [];

        foreach ($entries as $entry) {
            $line = $entry['line'];

            if (stripos($line, '[emerg]') === false && stripos($line, '[alert]') === false) {
                continue;
            }

            foreach ($needles as $needle) {
                if ($needle !== '' && strpos($line, $needle) !== false) {
                    $result[] = $entry;
                    continue 2;
                }
            }
        }

        return $result;
    }

    /**
     * Читает файл начиная со смещения.
     *
     * @param string $file
     * @param int    $offset
     * @return string
     */
    protected function tailFrom($file, $offset)
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return '';
        }

        if ($offset > 0) {
            @fseek($handle, $offset);
        }

        $data = @stream_get_contents($handle);
        @fclose($handle);

        return $data === false ? '' : $data;
    }
}
