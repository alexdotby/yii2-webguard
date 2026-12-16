<?php

/**
 * Таблица оверрайдов настроек WebGuard (историческая).
 *
 * Админка удалена, и Settings больше НЕ читает эту таблицу: единственный
 * источник настроек — config/webguard.php. Миграция оставлена, чтобы
 * существующие базы не ломались при обновлении, и чтобы приложение могло
 * вернуть поведение, включив Settings::$dbOverrides.
 *
 * Раньше заменяла Joomla-механизм params (JRegistry + #__extensions.params):
 * хранила только ключи, отличающиеся от дефолтов config/webguard.php.
 *
 * Применение:
 *   yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
 *
 * Класс объявлен БЕЗ namespace намеренно — см. пояснение в первой миграции
 * (m260101_000001_create_webguard_log_table): при подключении через
 * `--migrationPath` Yii ищет класс в глобальном пространстве имён.
 *
 * @package alexdotby\webguard
 */

use yii\db\Migration;

class m260101_000002_create_webguard_setting_table extends Migration
{
    /**
     * Опции таблицы для MySQL/InnoDB.
     *
     * Локальный метод, а не $this->tableOptions: такого свойства у
     * yii\db\Migration нет ни в одной версии Yii (см. первую миграцию).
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
        // Первичный ключ объявляется прямо в определении колонки через
        // append('PRIMARY KEY'), а не через addPrimaryKey(): на SQLite
        // QueryBuilder::addPrimaryKey не поддерживается и миграция падает
        // (проверено на реальном yii2 2.0.18 + sqlite). Для MySQL результат
        // идентичен: 'key' VARCHAR(64) NOT NULL PRIMARY KEY.
        $this->createTable('{{%webguard_setting}}', [
            'key' => $this->withComment($this->string(64)->notNull()->append('PRIMARY KEY'), 'Имя параметра'),
            'value' => $this->withComment($this->text()->null(), 'Значение (строка или JSON)'),
            'updated_at' => $this->withComment($this->dateTime()->notNull(), 'Когда изменено'),
        ], $this->tableOptions());
    }

    /**
     * @return void
     */
    public function safeDown()
    {
        $this->dropTable('{{%webguard_setting}}');
    }
}
