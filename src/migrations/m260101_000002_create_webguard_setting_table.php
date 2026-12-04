<?php

/**
 * Оверрайды настроек WebGuard, изменённые в админке.
 *
 * Заменяет Joomla-механизм params (JRegistry + таблица #__extensions.params):
 * здесь хранятся только те ключи, которые реально отличаются от дефолтов
 * из config/webguard.php.
 *
 * Применение:
 *   yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
 *
 * @package alexdotby\webguard\migrations
 */

namespace alexdotby\webguard\migrations;

use yii\db\Migration;

class m260101_000002_create_webguard_setting_table extends Migration
{
    /**
     * @return void
     */
    public function safeUp()
    {
        $this->createTable('{{%webguard_setting}}', [
            'key' => $this->string(64)->notNull()->comment('Имя параметра'),
            'value' => $this->text()->null()->comment('Значение (строка или JSON)'),
            'updated_at' => $this->dateTime()->notNull()->comment('Когда изменено'),
        ], $this->tableOptions . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        $this->addPrimaryKey('pk-webguard_setting', '{{%webguard_setting}}', 'key');
    }

    /**
     * @return void
     */
    public function safeDown()
    {
        $this->dropTable('{{%webguard_setting}}');
    }
}
