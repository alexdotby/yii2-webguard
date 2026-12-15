<?php

/**
 * Журнал событий безопасности WebGuard.
 *
 * Соответствует install.sql Joomla-плагина (#__advanced_webguard_log).
 * Кэш в таблице больше не нужен — он переехал в Yii::$app->cache.
 *
 * Применение:
 *   yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
 *
 * Класс объявлен БЕЗ namespace намеренно: миграции подключаются через
 * `yii migrate --migrationPath=...`, а BaseMigrateController ищет класс
 * в глобальном пространстве имён (проверено на реальном yii2 2.0.18:
 * с namespace файл отрабатывает, но класс не находится и миграция падает
 * с InvalidConfigException "Failed to instantiate component or class").
 * Вариант с `migrationNamespaces` в конфиге приложения поддержан не был
 * сознательно — команда из README должна работать как есть.
 *
 * @package alexdotby\webguard
 */

use yii\db\Migration;

class m260101_000001_create_webguard_log_table extends Migration
{
    /**
     * Опции таблицы для MySQL/InnoDB.
     *
     * ВАЖНО: это ЛОКАЛЬНЫЙ метод, а не $this->tableOptions.
     * Свойства tableOptions у yii\db\Migration не существует ни в одной
     * версии Yii — так называются локальные переменные в собственных
     * миграциях фреймворка (rbac, cache, log). Обращение к $this->tableOptions
     * бросает UnknownPropertyException из yii\base\Component::__get()
     * (проверено на реальном yii2 2.0.18).
     *
     * @return string
     */
    protected function tableOptions()
    {
        return $this->db->driverName === 'mysql'
            ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB'
            : '';
    }

    /**
     * Поддерживает ли СУБД комментарии к колонкам.
     *
     * `->comment()` реализован только для MySQL/PostgreSQL: на SQLite
     * QueryBuilder::addCommentOnColumn бросает NotSupportedException, и
     * миграция падает целиком (проверено на реальном yii2 2.0.18 + sqlite).
     * Комментарии — удобство для администратора, поэтому на остальных СУБД
     * они просто опускаются.
     *
     * @return bool
     */
    protected function supportsColumnComments()
    {
        return in_array($this->db->driverName, ['mysql', 'pgsql'], true);
    }

    /**
     * Добавляет комментарий к колонке, если СУБД его поддерживает.
     *
     * @param \yii\db\ColumnSchemaBuilder $builder
     * @param string                      $comment
     * @return \yii\db\ColumnSchemaBuilder
     */
    protected function withComment($builder, $comment)
    {
        return $this->supportsColumnComments() ? $builder->comment($comment) : $builder;
    }

    /**
     * @return void
     */
    public function safeUp()
    {
        $this->createTable('{{%webguard_log}}', [
            'id' => $this->primaryKey(),
            'event' => $this->withComment($this->string(30)->notNull(), 'Тип события: GEOBLOCK, FAKEBOT, WHITELIST_UTM и т.д.'),
            'message' => $this->withComment($this->string(255)->notNull()->defaultValue(''), 'Текстовое описание события'),
            'ip' => $this->withComment($this->string(45)->notNull()->defaultValue(''), 'IP-адрес посетителя'),
            'country' => $this->withComment($this->char(2)->notNull()->defaultValue(''), 'Код страны из заголовка GEOIP'),
            'user_agent' => $this->withComment($this->string(255)->notNull()->defaultValue(''), 'Первые 255 символов User-Agent'),
            'url' => $this->withComment($this->string(1024)->notNull()->defaultValue(''), 'URL запроса'),
            'referrer' => $this->withComment($this->string(1024)->notNull()->defaultValue(''), 'HTTP_REFERER'),
            'data' => $this->withComment($this->text()->null(), 'Дополнительные данные в JSON'),
            'created_at' => $this->withComment($this->dateTime()->notNull(), 'Дата/время события'),
        ], $this->tableOptions());

        $this->createIndex('idx-webguard_log-event', '{{%webguard_log}}', 'event');
        $this->createIndex('idx-webguard_log-ip', '{{%webguard_log}}', 'ip');
        $this->createIndex('idx-webguard_log-created', '{{%webguard_log}}', 'created_at');
    }

    /**
     * @return void
     */
    public function safeDown()
    {
        $this->dropTable('{{%webguard_log}}');
    }
}
