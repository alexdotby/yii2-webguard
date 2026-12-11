<?php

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
 * @package alexdotby\webguard\Service\Nginx
 */

namespace alexdotby\webguard\Service\Nginx;

use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use Symfony\Component\Process\Process;
use Yii;
use yii\base\Component;

class NginxSync extends Component
{
    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var NginxConfigBuilder */
    private $builder;

    /** @var CaptchaService|null */
    private $captcha;

    /** @var bool Разрешить выполнение nginx -t и reload (только CLI) */
    public $allowExec = false;

    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param NginxConfigBuilder  $builder
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        NginxConfigBuilder $builder,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        $this->settings = $settings;
        $this->logger   = $logger;
        $this->builder  = $builder;
        $this->captcha  = $captcha;

        parent::__construct($config);
    }

    /**
     * Записывает конфиги и (опционально) перезагружает nginx.
     *
     * @param bool|null $allowExec Явное разрешение exec (перебивает свойство)
     * @return array{executed: bool, success: bool, written: string[], errors: string[], snippet: string}
     */
    public function sync($allowExec = null)
    {
        $exec    = $allowExec !== null ? $allowExec : $this->allowExec;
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
        $widget = '';
        if ($opts['captchaEnabled'] && $this->captcha !== null && $this->captcha->isConfigured()) {
            $widget = $this->captcha->widget(true);
        }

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
            $test = $this->run($testCmd);

            if (!$test[0]) {
                $this->logger->event('SYNC_ERROR', 'nginx -t failed: ' . $test[1]);
                $result['errors'][] = 'nginx -t failed: ' . $test[1];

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

        // Метки в error.log снимаются ДО reload: `nginx -s reload` возвращает
        // код 0, даже когда конфигурация не применилась, поэтому об успехе
        // судить по коду возврата нельзя — нужен взгляд в журнал.
        $errorLog = new NginxErrorLog();
        $marks    = $errorLog->marks();

        $reload = $this->run($reloadCmd);
        $result['success'] = $reload[0];

        if (!$reload[0]) {
            $result['errors'][] = 'nginx reload failed: ' . $reload[1];
        }

        $this->logger->event($reload[0] ? 'SYNC_OK' : 'SYNC_ERROR', 'nginx reload: ' . $reload[1]);

        // Проверяем, не отказался ли рабочий процесс применить конфигурацию.
        $rejections = $errorLog->rejections(
            $errorLog->newEntries($marks),
            [$opts['confPath'], $opts['mapsPath'], $opts['logPath'], $opts['blockHtmlPath']]
        );

        if ($rejections !== []) {
            $result['success'] = false;

            foreach ($rejections as $rejection) {
                $message = 'nginx не применил конфигурацию: ' . $rejection['line']
                    . ' (' . $rejection['file'] . ')';
                $result['errors'][] = $message;
                $this->logger->event('SYNC_ERROR', $message);
            }
        }

        return $result;
    }

    /**
     * Только запись файлов, без exec — безопасно вызывать из web-запроса
     * (например, из админки после сохранения настроек).
     *
     * @return array{executed: bool, success: bool, written: string[], errors: string[], snippet: string}
     */
    public function syncFiles()
    {
        return $this->sync(false);
    }

    /**
     * Пишет файл, создавая директорию при необходимости.
     *
     * @param string $path
     * @param string $content
     * @return bool
     */
    protected function writeFile($path, $content)
    {
        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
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
     * @param string $command
     * @return array{0: bool, 1: string}
     */
    protected function run($command)
    {
        $parts = preg_split('/\s+/', trim($command));
        if ($parts === false || $parts === [] || $parts[0] === '') {
            return [false, 'empty command'];
        }

        try {
            $process = new Process($parts);
            $process->setTimeout(10.0);
            $process->run();

            $output = trim($process->getOutput() . "\n" . $process->getErrorOutput());

            return [$process->isSuccessful(), $output];
        } catch (\Exception $e) {
            return [false, $e->getMessage()];
        }
    }

    /**
     * Разрешено ли выполнение внешних команд в текущем окружении.
     *
     * Reload nginx из web-запроса недопустим: либо PHP-FPM работает от
     * пользователя с правом управлять nginx (плохо), либо нужен sudo
     * (ещё хуже). Поэтому exec разрешён только в консольном приложении.
     *
     * @return bool
     */
    public static function execAllowedInCurrentApp()
    {
        return Yii::$app !== null && Yii::$app->getRequest()->getIsConsoleRequest();
    }
}
