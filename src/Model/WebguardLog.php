<?php

declare(strict_types=1);

namespace acme\webguard\Model;

use yii\db\ActiveRecord;

/**
 * Запись журнала событий безопасности.
 *
 * Заменяет ручной insertObject() в #__advanced_webguard_log.
 * Поля и их длины соответствуют install.sql Joomla-плагина.
 *
 * @property int         $id
 * @property string      $event
 * @property string      $message
 * @property string      $ip
 * @property string      $country
 * @property string      $user_agent
 * @property string      $url
 * @property string      $referrer
 * @property string|null $data
 * @property string      $created_at
 *
 * @package acme\webguard\Model
 */
class WebguardLog extends ActiveRecord
{
    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return '{{%webguard_log}}';
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            [['event'], 'required'],
            [['data'], 'safe'],
            [['message'], 'string', 'max' => 255],
            [['country'], 'string', 'max' => 2],
            [['user_agent'], 'string', 'max' => 255],
            [['url', 'referrer'], 'string', 'max' => 1024],
            [['event'], 'string', 'max' => 30],
            [['ip'], 'string', 'max' => 45],
            [['created_at'], 'safe'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'event' => 'Событие',
            'message' => 'Описание',
            'ip' => 'IP',
            'country' => 'Страна',
            'user_agent' => 'User-Agent',
            'url' => 'URL',
            'referrer' => 'Referrer',
            'data' => 'Данные',
            'created_at' => 'Дата',
        ];
    }

    /**
     * Расшифрованные дополнительные данные события.
     *
     * @return array<string, mixed>
     */
    public function decodedData(): array
    {
        if ($this->data === null || $this->data === '') {
            return [];
        }

        $decoded = json_decode($this->data, true);

        return is_array($decoded) ? $decoded : [];
    }
}
