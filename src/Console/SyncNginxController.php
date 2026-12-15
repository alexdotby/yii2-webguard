<?php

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
 * @package alexdotby\webguard\Console
 */

namespace alexdotby\webguard\Console;

use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Nginx\NginxSync;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

class SyncNginxController extends Controller
{
    /** @var bool Только записать файлы, без nginx -t и reload */
    public $filesOnly = false;

    /** @var bool Показать содержимое конфигов и выйти, ничего не записывая */
    public $dryRun = false;

    /** @var bool Вывести сниппет include-директив */
    public $snippet = false;

    /**
     * {@inheritdoc}
     * @param string $actionID
     * @return string[]
     */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['filesOnly', 'dryRun', 'snippet']);
    }

    /**
     * {@inheritdoc}
     * @return array
     */
    public function optionAliases()
    {
        return array_merge(parent::optionAliases(), [
            'f' => 'filesOnly',
            'd' => 'dryRun',
            's' => 'snippet',
        ]);
    }

    /**
     * Основное действие.
     *
     * @return int
     */
    public function actionIndex()
    {
        $builder = Yii::$container->get(NginxConfigBuilder::class);

        if ($this->dryRun) {
            $this->stdout("=== maps config ===\n", Console::FG_YELLOW);
            $this->stdout($builder->mapsConfig() . "\n");
            $this->stdout("=== location config ===\n", Console::FG_YELLOW);
            $this->stdout($builder->locationConfig() . "\n");

            return ExitCode::OK;
        }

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
     *
     * @return int
     */
    public function actionSnippet()
    {
        $builder = Yii::$container->get(NginxConfigBuilder::class);
        $this->stdout($builder->manualSnippet() . "\n");

        return ExitCode::OK;
    }
}
