<?php

declare(strict_types=1);

namespace acme\webguard\Service\Nginx;

use acme\webguard\Service\CaptchaService;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Settings;
use Symfony\Component\Process\Process;
use Yii;
use yii\base\Component;

/**
 * Синхронизация правил WebGuard с nginx.
 *
 * Порт AdvancedWebGuardNginxSync, разделённый на генератор (NginxConfigBuilder)
 * и I/O. Ключевое отличие от Joomla-версии: запуск nginx -t и reload больше
 * НЕ выполняется из web-запроса. Синхронизация вызывается:
 *   - из консольной команды `yii webguard/sync-nginx` (рекомендуется, cron);
 *   - из админки — только запись файлов, без exec;
 *   - из события Settings::EVENT_AFTER_SAVE.
 *
 * @package acme\webguard\Service\Nginx
 */
class NginxSync extends Component
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly NginxConfigBuilder $builder,
        private readonly ?CaptchaService $captcha = null,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    /**
     * @var bool Разрешить выполнение nginx -t и reload (только CLI)
     */
    public bool $allowExec = false;

    /**
     * Записывает конфиги и (опционально) перезагружает nginx.
     *
     * @param bool|null $allowExec Явное разрешение exec (перебивает свойство)
     * @return array{executed: bool, success: bool, written: string[], errors: string[], snippet: string}
     */
    public function sync(?bool $allowExec = null): array
    {
        $exec    = $allowExec ?? $this->allowExec;
        $snippet = $this->builder->manualSnippet();

        $result = [
            'executed' => false,
            'success' => false,
            'written' => [],
            'errors' => [],
            'snippet' => $snippet,
        ];

        if (!$this->settings->bool('geoblock_sync_server')) {
            return $result;
        }

        $result['executed'] = true;
        $opts = $this->builder->options();

        // 1. maps-конфиг (уровень http{})
        if (!$this->writeFile($opts['mapsPath'], $this->builder->mapsConfig())) {
            $result['errors'][] = 'Cannot write maps config: ' . $opts['mapsPath'];
        } else {
            $result['written'][] = $opts['mapsPath'];
        }

        // 2. location-конфиг (Plesk / дополнительные директивы)
        if (!$this->writeFile($opts['confPath'], $this->builder->locationConfig())) {
            $result['errors'][] = 'Cannot write location config: ' . $opts['confPath'];
        } else {
            $result['written'][] = $opts['confPath'];
        }

        // 3. статический HTML страницы блокировки
        $widget = $opts['captchaEnabled'] && $this->captcha?->isConfigured()
            ? $this->captcha->widget(true)
            : '';

        if (!$this->writeFile($opts['blockHtmlPath'], $this->builder->blockHtml($widget))) {
            $result['errors'][] = 'Cannot write block HTML: ' . $opts['blockHtmlPath'];
        } else {
            $result['written'][] = $opts['blockHtmlPath'];
        }

        foreach ($result['errors'] as $error) {
            $this->logger->event('SYNC_ERROR', $error);
        }

        if ($result['errors'] !== []) {
            return $result;
        }

        if (!$exec) {
            $this->logger->event('SYNC_OK', 'Конфиги nginx записаны; проверка и reload пропущены (exec запрещён)');
            $result['success'] = true;

            return $result;
        }

        // 4. nginx -t
        $testCmd = trim((string) $opts['testCmd']);
        if ($testCmd !== '') {
            [$ok, $output] = $this->run($testCmd);

            if (!$ok) {
                $this->logger->event('SYNC_ERROR', 'nginx -t failed: ' . $output);
                $result['errors'][] = 'nginx -t failed: ' . $output;

                return $result;
            }

            $this->logger->event('SYNC_OK', 'nginx -t passed');
        }

        // 5. reload
        $reloadCmd = trim((string) $opts['reloadCmd']);
        if ($reloadCmd === '') {
            $this->logger->event('SYNC_OK', 'nginx config written, reload skipped (reloadCmd empty)');
            $result['success'] = true;

            return $result;
        }

        [$reloaded, $output] = $this->run($reloadCmd);
        $result['success'] = $reloaded;

        if (!$reloaded) {
            $result['errors'][] = 'nginx reload failed: ' . $output;
        }

        $this->logger->event($reloaded ? 'SYNC_OK' : 'SYNC_ERROR', 'nginx reload: ' . $output);

        return $result;
    }

    /**
     * Только запись файлов, без exec — безопасно вызывать из web-запроса
     * (например, из админки после сохранения настроек).
     *
     * @return array{executed: bool, success: bool, written: string[], errors: string[], snippet: string}
     */
    public function syncFiles(): array
    {
        return $this->sync(false);
    }

    /**
     * Пишет файл, создавая директорию при необходимости.
     */
    protected function writeFile(string $path, string $content): bool
    {
        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0o755, true) && !is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, $content) !== false;
    }

    /**
     * Выполняет команду без шелла и возвращает [успех, вывод].
     *
     * Команда разбивается на аргументы простым парсером: sudo в ней быть
     * не должно — права выдаются через sudoers-правило на конкретный бинарь.
     *
     * @return array{0: bool, 1: string}
     */
    protected function run(string $command): array
    {
        $parts = preg_split('/\s+/', trim($command)) ?: [];
        if ($parts === [] || $parts[0] === '') {
            return [false, 'empty command'];
        }

        try {
            $process = new Process($parts);
            $process->setTimeout(10.0);
            $process->run();

            $output = trim($process->getOutput() . "\n" . $process->getErrorOutput());

            return [$process->isSuccessful(), $output];
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }
    }

    /**
     * Разрешено ли выполнение внешних команд в текущем окружении.
     *
     * Reload nginx из web-запроса недопустим: либо PHP-FPM работает от
     * пользователя с правом управлять nginx (плохо), либо нужен sudo
     * (ещё хуже). Поэтому exec разрешён только в консольном приложении.
     */
    public static function execAllowedInCurrentApp(): bool
    {
        return Yii::$app !== null && Yii::$app->getRequest()->getIsConsoleRequest();
    }
}
