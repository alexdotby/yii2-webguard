<?php

/**
 * Обслуживание WebGuard: очистка журнала и кэшей.
 *
 * Заменяет вероятностную очистку mt_rand(1,100) из Joomla-плагина
 * (и в Logger, и в Cache) — чистка выполняется по расписанию, а не
 * «в среднем раз на сто запросов».
 *
 * Примеры:
 *   yii webguard/clean                          # журнал + кэши
 *   yii webguard/clean --logs-only
 *   yii webguard/clean --cache-only
 *   yii webguard/clean/flush-bot-cache          # только кэш проверок ботов
 *
 *   yii webguard/clean --all-logs               # ВСЁ: БД целиком, файлы, кэши
 *   yii webguard/clean --all-logs --files-only  # только файлы журналов
 *
 * @package alexdotby\webguard\Console
 */

namespace alexdotby\webguard\Console;

use alexdotby\webguard\Model\WebguardLog;
use alexdotby\webguard\Service\BotCache;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use Yii;
use yii\caching\TagDependency;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

class CleanController extends Controller
{
    /** @var bool Чистить только журнал */
    public $logsOnly = false;

    /** @var bool Чистить только кэши */
    public $cacheOnly = false;

    /**
     * @var bool Полная очистка: вся таблица журнала (без TTL), файлы журналов
     *           из настройки logger_files и кэши.
     *
     * Обычный запуск чистит БД по logger_db_ttl (записи старше N дней).
     * Этот флаг стирает журнал ЦЕЛИКОМ — для сброса перед отладкой или
     * после инцидента.
     */
    public $allLogs = false;

    /** @var bool Чистить только файлы журналов (работает вместе с --all-logs) */
    public $filesOnly = false;

    /**
     * {@inheritdoc}
     * @param string $actionID
     * @return string[]
     */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), [
            'logsOnly', 'cacheOnly', 'allLogs', 'filesOnly',
        ]);
    }

    /**
     * {@inheritdoc}
     * @return array
     */
    public function optionAliases()
    {
        return array_merge(parent::optionAliases(), [
            'l' => 'logsOnly',
            'c' => 'cacheOnly',
            'a' => 'allLogs',
        ]);
    }

    /**
     * Очистка устаревших данных.
     *
     * @return int
     */
    public function actionIndex()
    {
        if ($this->allLogs) {
            return $this->actionAllLogs();
        }

        if (!$this->cacheOnly) {
            $logger = Yii::$container->get(Logger::class);
            $logger->dbTtl = Yii::$container->get(Settings::class)->int('logger_db_ttl', 30);

            $removed = $logger->purge();
            $this->stdout("Удалено записей журнала: {$removed}\n", Console::FG_GREEN);
        }

        if (!$this->logsOnly) {
            $this->flushCaches();
        }

        return ExitCode::OK;
    }

    /**
     * Полная очистка: вся таблица журнала, файлы журналов, кэши.
     *
     * Отличие от обычного запуска в том, что таблица чистится ЦЕЛИКОМ,
     * без оглядки на logger_db_ttl. Поэтому запускать осознанно.
     *
     * @return int
     */
    protected function actionAllLogs()
    {
        $settings = Yii::$container->get(Settings::class);

        if (!$this->filesOnly) {
            $total = (int) WebguardLog::find()->count();
            $removed = (int) WebguardLog::deleteAll();

            $this->stdout(
                "Журнал в БД: удалено {$removed} из {$total} записей.\n",
                Console::FG_GREEN
            );
        }

        if (!$this->logsOnly && !$this->filesOnly) {
            $this->purgeLogFiles($settings);
            $this->flushCaches();
        } elseif ($this->filesOnly) {
            $this->purgeLogFiles($settings);
        }

        return ExitCode::OK;
    }

    /**
     * Обнуляет файлы журналов из настройки logger_files.
     *
     * @param Settings $settings
     * @return void
     */
    protected function purgeLogFiles(Settings $settings)
    {
        $files = $settings->array('logger_files', []);

        if ($files === []) {
            $this->stdout(
                "Файлы журналов не заданы: настройте logger_files в params['webguard'].\n",
                Console::FG_YELLOW
            );

            return;
        }

        $logger = Yii::$container->get(Logger::class);
        $rows   = $logger->purgeFiles($files);

        foreach ($rows as $row) {
            $note = $row['status'];

            if ($note === 'очищен' && $row['before'] > 0) {
                $note .= ' (' . self::humanSize($row['before']) . ')';
            }

            $this->stdout(sprintf(
                "  %-52s %s\n",
                $row['path'],
                $note
            ), $note === 'очищен' ? Console::FG_GREEN : Console::FG_YELLOW);
        }
    }

    /**
     * Размер в человекочитаемом виде.
     *
     * @param int $bytes
     * @return string
     */
    protected static function humanSize($bytes)
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' МБ';
        }

        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' КБ';
        }

        return $bytes . ' Б';
    }

    /**
     * Сбрасывает все кэши WebGuard.
     *
     * @return int
     */
    public function actionFlushBotCache()
    {
        $cache = Yii::$container->get(BotCache::class);
        $cache->flush();

        $this->stdout("Кэш проверок ботов сброшен.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Инвалидирует теги настроек и ботов.
     *
     * @return void
     */
    protected function flushCaches()
    {
        TagDependency::invalidate(Yii::$app->cache, [Settings::CACHE_TAG, BotCache::CACHE_TAG]);
        $this->stdout("Кэши настроек и ботов сброшены.\n", Console::FG_GREEN);
    }
}
