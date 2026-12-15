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
 * @package alexdotby\webguard\Console
 */

namespace alexdotby\webguard\Console;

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
     * {@inheritdoc}
     * @param string $actionID
     * @return string[]
     */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['logsOnly', 'cacheOnly']);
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
        ]);
    }

    /**
     * Очистка устаревших данных.
     *
     * @return int
     */
    public function actionIndex()
    {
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
