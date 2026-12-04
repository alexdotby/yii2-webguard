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
 * @package alexdotby\webguard\migrations
 */

namespace alexdotby\webguard\migrations;

use yii\db\Migration;

class m260101_000001_create_webguard_log_table extends Migration
{
    /**
     * @return void
     */
    public function safeUp()
    {
        $this->createTable('{{%webguard_log}}', [
            'id' => $this->primaryKey(),
            'event' => $this->string(30)->notNull()->comment('Тип события: GEOBLOCK, FAKEBOT, WHITELIST_UTM и т.д.'),
            'message' => $this->string(255)->notNull()->defaultValue('')->comment('Текстовое описание события'),
            'ip' => $this->string(45)->notNull()->defaultValue('')->comment('IP-адрес посетителя'),
            'country' => $this->char(2)->notNull()->defaultValue('')->comment('Код страны из заголовка GEOIP'),
            'user_agent' => $this->string(255)->notNull()->defaultValue('')->comment('Первые 255 символов User-Agent'),
            'url' => $this->string(1024)->notNull()->defaultValue('')->comment('URL запроса'),
            'referrer' => $this->string(1024)->notNull()->defaultValue('')->comment('HTTP_REFERER'),
            'data' => $this->text()->null()->comment('Дополнительные данные в JSON'),
            'created_at' => $this->dateTime()->notNull()->comment('Дата/время события'),
        ], $this->tableOptions . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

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
