<?php

declare(strict_types=1);

namespace acme\webguard\migrations;

use yii\db\Migration;

/**
 * Оверрайды настроек WebGuard, изменённые в админке.
 *
 * Заменяет Joomla-механизм params (JRegistry + таблица #__extensions.params):
 * здесь хранятся только те ключи, которые реально отличаются от дефолтов
 * из config/webguard.php.
 *
 * Применение:
 *   yii migrate --migrationPath=@vendor/acme/yii2-webguard/src/migrations
 */
class m260101_000002_create_webguard_setting_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%webguard_setting}}', [
            'key' => $this->string(64)->notNull()->comment('Имя параметра'),
            'value' => $this->text()->null()->comment('Значение (строка или JSON)'),
            'updated_at' => $this->dateTime()->notNull()->comment('Когда изменено'),
        ], $this->tableOptions . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        $this->addPrimaryKey('pk-webguard_setting', '{{%webguard_setting}}', 'key');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%webguard_setting}}');
    }
}
