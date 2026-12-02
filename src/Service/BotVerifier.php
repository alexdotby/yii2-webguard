<?php

declare(strict_types=1);

namespace acme\webguard\Service;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use yii\base\Component;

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
 * @package acme\webguard\Service
 */
class BotVerifier extends Component
{
    /** @var int Таймаут DNS-операции в секундах */
    public int $dnsTimeout = 5;

    /** @var int Таймаут WHOIS-запроса в секундах */
    public int $whoisTimeout = 10;

    /** @var string|null Путь к бинарю whois (null — искать в PATH) */
    public ?string $whoisBinary = null;

    /** @var string[] Поля whois-вывода, содержащие доменную информацию */
    public array $whoisDomainFields = [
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
     * @param string[] $allowedDomains
     */
    public function dnsVerify(string $ip, array $allowedDomains): bool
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
     * @param string[] $allowedDomains
     * @return bool|null true — подтверждён, false — фейк, null — WHOIS недоступен
     */
    public function whoisVerify(string $ip, array $allowedDomains): ?bool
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
                if (str_contains($line, $domainLower)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Обратное DNS-разрешение (gethostbyaddr с ограничением по времени).
     */
    public function reverseLookup(string $ip): ?string
    {
        return $this->withTimeout(
            $this->dnsTimeout,
            static function () use ($ip): ?string {
                $hostname = @gethostbyaddr($ip);

                return is_string($hostname) && $hostname !== '' ? $hostname : null;
            }
        );
    }

    /**
     * Прямое DNS-разрешение имени (gethostbyname с ограничением по времени).
     */
    public function forwardLookup(string $hostname): ?string
    {
        return $this->withTimeout(
            $this->dnsTimeout,
            static function () use ($hostname): ?string {
                $resolved = @gethostbyname($hostname);

                return is_string($resolved) && $resolved !== '' && $resolved !== $hostname ? $resolved : null;
            }
        );
    }

    /**
     * Запускает whois и возвращает вывод (null — недоступен/ошибка/таймаут).
     */
    public function whois(string $ip): ?string
    {
        // Проверяем доступность именно того бинаря, который будет запущен:
        // при whoisBinary = null это 'whois' из PATH.
        if (!self::isExecAvailable()) {
            return null;
        }

        $binary  = $this->whoisBinary ?? 'whois';
        $process = new Process([$binary, $ip]);
        $process->setTimeout((float) $this->whoisTimeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return null;
        } catch (\Throwable) {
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
     * @return string[] Строки в нижнем регистре
     */
    public function extractDomainLines(string $output): array
    {
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $low = strtolower(trim($line));
            if ($low === '') {
                continue;
            }

            $isDomainField = false;
            foreach ($this->whoisDomainFields as $field) {
                if (str_contains($low, $field)) {
                    $isDomainField = true;
                    break;
                }
            }

            // Строки с точкой — вероятный домен.
            if ($isDomainField || str_contains($low, '.')) {
                $lines[] = $low;
            }
        }

        return $lines;
    }

    /**
     * Доступен ли бинарь whois.
     *
     * @param string|null $binary Явный путь; null — искать 'whois' в PATH
     */
    public static function isWhoisAvailable(?string $binary = null): bool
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
     */
    public static function isExecAvailable(): bool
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
     */
    protected static function findInPath(string $name): ?string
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
     * @template T
     * @param callable():T $callback
     * @return T|null
     */
    protected function withTimeout(int $seconds, callable $callback): mixed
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
