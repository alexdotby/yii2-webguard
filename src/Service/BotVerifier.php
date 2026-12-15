<?php

/**
 * DNS/WHOIS-проверка принадлежности IP поисковому роботу.
 *
 * Перенос dnsVerify()/whoisVerify()/extractDomainLines() из
 * AdvancedWebGuardBotdetect. Отличия от Joomla-версии:
 *   - вместо set_time_limit() и shell_exec('timeout 10 whois ...') —
 *     Symfony Process с явным таймаутом (без шелла, без внешнего timeout);
 *   - ошибки не «проглатываются» молча, а отдаются вызывающему коду
 *     как null (WHOIS недоступен), что соответствует поведению плагина.
 *
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use yii\base\Component;

class BotVerifier extends Component
{
    /** @var int Таймаут DNS-операции в секундах */
    public $dnsTimeout = 5;

    /** @var int Таймаут WHOIS-запроса в секундах */
    public $whoisTimeout = 10;

    /** @var string|null Путь к бинарю whois (null — искать в PATH) */
    public $whoisBinary;

    /** @var string[] Поля whois-вывода, содержащие доменную информацию */
    public $whoisDomainFields = [
        'domain:', 'org-name:', 'descr:', 'netname:', 'origin:', 'mnt-by:',
        'organization:', 'custname:', 'netrange:',
    ];

    /**
     * Этап 1: Reverse DNS + Forward DNS.
     *
     * Хост считается подтверждённым, если обратное разрешение дало имя,
     * прямое разрешение вернуло исходный IP, и имя содержит один из
     * разрешённых доменов поисковика.
     *
     * @param string   $ip
     * @param string[] $allowedDomains
     * @return bool
     */
    public function dnsVerify($ip, array $allowedDomains)
    {
        if ($ip === '' || $allowedDomains === []) {
            return false;
        }

        $hostname = $this->reverseLookup($ip);

        if ($hostname === null || $hostname === $ip) {
            return false;
        }

        $resolved = $this->forwardLookup($hostname);
        if ($resolved === null || $resolved !== $ip) {
            return false;
        }

        foreach ($allowedDomains as $domain) {
            if (stripos($hostname, (string) $domain) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Этап 2: WHOIS-фолбэк.
     *
     * @param string   $ip
     * @param string[] $allowedDomains
     * @return bool|null true — подтверждён, false — фейк, null — WHOIS недоступен
     */
    public function whoisVerify($ip, array $allowedDomains)
    {
        $output = $this->whois($ip);

        if ($output === null || trim($output) === '') {
            return null;
        }

        $domainLines = $this->extractDomainLines($output);
        if ($domainLines === []) {
            return false;
        }

        foreach ($allowedDomains as $domain) {
            $domainLower = strtolower(trim((string) $domain));

            foreach ($domainLines as $line) {
                if (strpos($line, $domainLower) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Обратное DNS-разрешение (gethostbyaddr с ограничением по времени).
     *
     * @param string $ip
     * @return string|null
     */
    public function reverseLookup($ip)
    {
        return $this->withTimeout(
            $this->dnsTimeout,
            function () use ($ip) {
                $hostname = @gethostbyaddr($ip);

                return is_string($hostname) && $hostname !== '' ? $hostname : null;
            }
        );
    }

    /**
     * Прямое DNS-разрешение имени (gethostbyname с ограничением по времени).
     *
     * @param string $hostname
     * @return string|null
     */
    public function forwardLookup($hostname)
    {
        return $this->withTimeout(
            $this->dnsTimeout,
            function () use ($hostname) {
                $resolved = @gethostbyname($hostname);

                return is_string($resolved) && $resolved !== '' && $resolved !== $hostname ? $resolved : null;
            }
        );
    }

    /**
     * Запускает whois и возвращает вывод (null — недоступен/ошибка/таймаут).
     *
     * @param string $ip
     * @return string|null
     */
    public function whois($ip)
    {
        // Проверяем доступность именно того бинаря, который будет запущен:
        // при whoisBinary = null это 'whois' из PATH.
        if (!self::isExecAvailable()) {
            return null;
        }

        $binary  = $this->whoisBinary !== null ? $this->whoisBinary : 'whois';
        $process = new Process([$binary, $ip]);
        $process->setTimeout((float) $this->whoisTimeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            return null;
        } catch (\Exception $e) {
            return null;
        }

        if (!$process->isSuccessful()) {
            return null;
        }

        return $process->getOutput();
    }

    /**
     * Извлекает из вывода whois строки с доменной информацией.
     *
     * @param string $output
     * @return string[] Строки в нижнем регистре
     */
    public function extractDomainLines($output)
    {
        $lines = [];

        $split = preg_split('/\r\n|\r|\n/', $output);
        if ($split === false) {
            return [];
        }

        foreach ($split as $line) {
            $low = strtolower(trim($line));
            if ($low === '') {
                continue;
            }

            $isDomainField = false;
            foreach ($this->whoisDomainFields as $field) {
                if (strpos($low, $field) !== false) {
                    $isDomainField = true;
                    break;
                }
            }

            // Строки с точкой — вероятный домен.
            if ($isDomainField || strpos($low, '.') !== false) {
                $lines[] = $low;
            }
        }

        return $lines;
    }

    /**
     * Доступен ли бинарь whois.
     *
     * @param string|null $binary Явный путь; null — искать 'whois' в PATH
     * @return bool
     */
    public static function isWhoisAvailable($binary = null)
    {
        if (!self::isExecAvailable()) {
            return false;
        }

        if ($binary !== null && $binary !== '') {
            return is_file($binary) && is_executable($binary);
        }

        return self::findInPath('whois') !== null;
    }

    /**
     * Проверяет, что exec() разрешён в конфигурации PHP.
     *
     * @return bool
     */
    public static function isExecAvailable()
    {
        if (!function_exists('exec')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('exec', $disabled, true);
    }

    /**
     * Ищет исполняемый файл в PATH.
     *
     * На Windows учитываются расширения из PATHEXT.
     *
     * @param string $name
     * @return string|null
     */
    protected static function findInPath($name)
    {
        $path = (string) getenv('PATH');
        if ($path === '') {
            return null;
        }

        $extensions = [''];
        if (DIRECTORY_SEPARATOR === '\\') {
            $pathext = (string) getenv('PATHEXT');
            $extensions = $pathext !== ''
                ? explode(';', $pathext)
                : ['.exe', '.bat', '.cmd'];
        }

        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $dir = trim($dir);
            if ($dir === '') {
                continue;
            }

            foreach ($extensions as $ext) {
                $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name . $ext;
                if (is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Выполняет callback с ограничением по времени.
     *
     * set_time_limit() не прерывает блокирующие DNS-вызовы, но исключает
     * ситуацию, когда guard исчерпает лимит всего запроса. Если PHP в
     * безопасном режиме и лимит не сбрасывается, вызов просто продолжается.
     *
     * @param int      $seconds
     * @param callable $callback
     * @return mixed
     */
    protected function withTimeout($seconds, callable $callback)
    {
        $previous = (int) ini_get('max_execution_time');
        @set_time_limit($seconds);

        try {
            return $callback();
        } finally {
            @set_time_limit($previous);
        }
    }
}
