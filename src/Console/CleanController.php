<?php

declare(strict_types=1);

namespace acme\webguard\Console;

use acme\webguard\Service\BotCache;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Settings;
use Yii;
use yii\caching\TagDependency;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Обслуживание WebGuard: очистка журнала и кэшей.
 *
 * Заменяет вероятностную очистку mt_rand(1,100) из Joomla-плагина
 * (и в Logger, и в Cache) — чистка выполняется по расписанию, а не
 * «в среднем раз на сто запросов».
 *
 * Примеры:
 *   yii webguard/clean                    # журнал + кэши
 *   yii webguard/clean --logs-only
 *   yii webguard/clean --cache-only
 *   yii webguard/flush-bot-cache
 *
 * @package acme\webguard\Console
 */
class CleanController extends Controller
{
    /** @var bool Чистить только журнал */
    public bool $logsOnly = false;

    /** @var bool Чистить только кэши */
    public bool $cacheOnly = false;

    /**
     * {@inheritdoc}
     */
    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['logsOnly', 'cacheOnly']);
    }

    /**
     * {@inheritdoc}
     */
    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), [
            'l' => 'logsOnly',
            'c' => 'cacheOnly',
        ]);
    }

    /**
     * Очистка устаревших данных.
     */
    public function actionIndex(): int
    {
        if (!$this->cacheOnly) {
            /** @var Logger $logger */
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
     */
    public function actionFlushBotCache(): int
    {
        /** @var BotCache $cache */
        $cache = Yii::$container->get(BotCache::class);
        $cache->flush();

        $this->stdout("Кэш проверок ботов сброшен.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Инвалидирует теги настроек и ботов.
     */
    protected function flushCaches(): void
    {
        TagDependency::invalidate(Yii::$app->cache, [Settings::CACHE_TAG, BotCache::CACHE_TAG]);
        $this->stdout("Кэши настроек и ботов сброшены.\n", Console::FG_GREEN);
    }
}
