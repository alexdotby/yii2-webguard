<?php

declare(strict_types=1);

namespace acme\webguard\Console;

use acme\webguard\Service\Logger;
use acme\webguard\Service\Nginx\NginxSync;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Синхронизация правил WebGuard с nginx.
 *
 * Заменяет вызов nginx -t / nginx -s reload из onExtensionAfterSave:
 * в Yii2 это консольная команда, которая ставится в cron или вызывается
 * вручную после изменения настроек.
 *
 * Примеры:
 *   yii webguard/sync-nginx            # записать конфиги; nginx -t + reload, если разрешено
 *   yii webguard/sync-nginx --files-only
 *   yii webguard/sync-nginx --dry-run  # показать конфиги, ничего не записывая
 *
 * @package acme\webguard\Console
 */
class SyncNginxController extends Controller
{
    /** @var bool Только записать файлы, без nginx -t и reload */
    public bool $filesOnly = false;

    /** @var bool Показать содержимое конфигов и выйти, ничего не записывая */
    public bool $dryRun = false;

    /** @var bool Вывести сниппет include-директив */
    public bool $snippet = false;

    /**
     * {@inheritdoc}
     */
    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['filesOnly', 'dryRun', 'snippet']);
    }

    /**
     * {@inheritdoc}
     */
    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), [
            'f' => 'filesOnly',
            'd' => 'dryRun',
            's' => 'snippet',
        ]);
    }

    /**
     * Основное действие.
     */
    public function actionIndex(): int
    {
        $builder = Yii::$container->get(\acme\webguard\Service\Nginx\NginxConfigBuilder::class);

        if ($this->dryRun) {
            $this->stdout("=== maps config ===\n", Console::FG_YELLOW);
            $this->stdout($builder->mapsConfig() . "\n");
            $this->stdout("=== location config ===\n", Console::FG_YELLOW);
            $this->stdout($builder->locationConfig() . "\n");

            return ExitCode::OK;
        }

        /** @var NginxSync $sync */
        $sync = Yii::$container->get(NginxSync::class);

        $allowExec = !$this->filesOnly && NginxSync::execAllowedInCurrentApp();

        if (!$this->filesOnly && !$allowExec) {
            $this->stdout("Внешние команды отключены: записываю только файлы.\n", Console::FG_YELLOW);
        }

        $result = $sync->sync($allowExec);

        if (!$result['executed']) {
            $this->stdout("Синхронизация выключена (geoblock_sync_server = 0).\n", Console::FG_YELLOW);

            return ExitCode::OK;
        }

        foreach ($result['written'] as $path) {
            $this->stdout("записан: {$path}\n", Console::FG_GREEN);
        }

        foreach ($result['errors'] as $error) {
            $this->stderr("ошибка: {$error}\n", Console::FG_RED);
        }

        if ($this->snippet || !$result['success']) {
            $this->stdout("\nДирективы include для nginx (Plesk → дополнительные директивы):\n", Console::FG_YELLOW);
            $this->stdout($result['snippet'] . "\n");
        }

        if (!$result['success']) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Синхронизация завершена успешно.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Показывает сниппет include-директив, ничего не записывая.
     */
    public function actionSnippet(): int
    {
        $builder = Yii::$container->get(\acme\webguard\Service\Nginx\NginxConfigBuilder::class);
        $this->stdout($builder->manualSnippet() . "\n");

        return ExitCode::OK;
    }
}
