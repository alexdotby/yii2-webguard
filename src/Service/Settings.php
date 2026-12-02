<?php

declare(strict_types=1);

namespace acme\webguard\Service;

use acme\webguard\Guard\GeoblockGuard;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\caching\TagDependency;

/**
 * Типизированный доступ к настройкам WebGuard.
 *
 * Заменяет JRegistry ($this->params) из Joomla-плагина. Источники значений,
 * в порядке приоритета:
 *   1. оверрайды из таблицы webguard_setting (правились в админке);
 *   2. `defaults` — массив из config/webguard.php (единый источник правды);
 *
 * Результат объединения кэшируется под тегом self::CACHE_TAG, поэтому
 * сохранение настроек одной инвалидацией сбрасывает и значения, и все
 * производные кэши (боты, гео).
 *
 * @package acme\webguard\Service
 */
class Settings extends Component
{
    public const CACHE_TAG = 'webguard.settings';

    /** @var string Событие: настройки сохранены (вместо Joomla onExtensionAfterSave) */
    public const EVENT_AFTER_SAVE = 'afterSave';

    /** @var array<string, mixed> Дефолты из config/webguard.php */
    public array $defaults = [];

    /** @var bool Читать ли оверрайды из БД */
    public bool $dbOverrides = true;

    /** @var string|null Имя компонента БД, null — компонент приложения по умолчанию */
    public ?string $db = null;

    /** @var string Имя таблицы с оверрайдами (без префикса) */
    public string $tableName = '{{%webguard_setting}}';

    /** @var array<string, mixed>|null Разрешённые значения */
    private ?array $values = null;

    /**
     * {@inheritdoc}
     * @throws InvalidConfigException
     */
    public function init(): void
    {
        parent::init();

        if ($this->defaults === []) {
            throw new InvalidConfigException('Settings::$defaults не заполнен: подключите config/webguard.php в params.');
        }
    }

    /**
     * Значение настройки без приведения типа.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $values = $this->all();

        return $values[$key] ?? $default;
    }

    /**
     * Значение как bool (Joomla хранила флаги строками '0'/'1').
     */
    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);

        if ($value === null) {
            return $default;
        }

        return is_bool($value) ? $value : (bool) (int) $value;
    }

    /**
     * Значение как int.
     */
    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    /**
     * Значение как string.
     */
    public function string(string $key, string $default = ''): string
    {
        $value = $this->get($key);

        if ($value === null) {
            return $default;
        }

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * Значение как массив (для блоков конфига вроде except).
     *
     * @return array<int|string, mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->get($key);

        return is_array($value) ? $value : $default;
    }

    /**
     * Все настройки: дефолты, поверх — оверрайды из БД.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        $values = $this->defaults;

        foreach ($this->loadOverrides() as $key => $value) {
            $values[$key] = $value;
        }

        // Пресет стран переопределяет geoblock_countries (логика из конструктора плагина).
        $preset = (string) ($values['geoblock_preset'] ?? '');
        if ($preset !== '' && isset(GeoblockGuard::PRESETS[$preset])) {
            $values['geoblock_countries'] = GeoblockGuard::PRESETS[$preset];
        }

        return $this->values = $values;
    }

    /**
     * Сохраняет оверрайды настроек и инвалидирует кэш.
     *
     * @param array<string, mixed> $values Пары ключ => значение
     */
    public function save(array $values): void
    {
        $db      = $this->db();
        $now     = date('Y-m-d H:i:s');
        $changed = false;

        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->defaults)) {
                continue; // принимаем только известные ключи
            }

            $encoded = is_array($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE)
                : (string) $value;

            $exists = (new \yii\db\Query())
                ->from($this->tableName)
                ->where(['key' => (string) $key])
                ->exists($db);

            if ($exists) {
                $db->createCommand()
                    ->update($this->tableName, ['value' => $encoded, 'updated_at' => $now], ['key' => (string) $key])
                    ->execute();
            } else {
                $db->createCommand()
                    ->insert($this->tableName, ['key' => (string) $key, 'value' => $encoded, 'updated_at' => $now])
                    ->execute();
            }

            $changed = true;
        }

        if ($changed) {
            $this->reset();
        }

        $this->trigger(self::EVENT_AFTER_SAVE);
    }

    /**
     * Сбрасывает кэш настроек, побочно — производные кэши (боты).
     *
     * В плагине это делалось через cache->purgeNamespace('bot_') при изменении
     * botdetect_known_bots; здесь тег инвалидируется целиком вместе с настройками.
     */
    public function reset(): void
    {
        $this->values = null;

        if (Yii::$app?->getCache() !== null) {
            TagDependency::invalidate(Yii::$app->cache, [self::CACHE_TAG, BotCache::CACHE_TAG]);
        }
    }

    /**
     * Загружает оверрайды из БД (с кэшированием).
     *
     * @return array<string, mixed>
     */
    protected function loadOverrides(): array
    {
        if (!$this->dbOverrides) {
            return [];
        }

        $cache = Yii::$app?->getCache();
        if ($cache === null) {
            return $this->queryOverrides();
        }

        $key = 'webguard:settings:overrides';

        /** @var array<string, mixed>|false $cached */
        $cached = $cache->get($key);
        if ($cached !== false) {
            return $cached;
        }

        $overrides = $this->queryOverrides();
        $cache->set($key, $overrides, 0, new TagDependency(['tags' => [self::CACHE_TAG]]));

        return $overrides;
    }

    /**
     * @return array<string, mixed>
     */
    protected function queryOverrides(): array
    {
        try {
            $rows = (new \yii\db\Query())
                ->select(['key', 'value'])
                ->from($this->tableName)
                ->all($this->db());
        } catch (\Throwable $e) {
            // Таблицы ещё нет (до миграции) — работаем на дефолтах, но не роняем сайт.
            Yii::warning('WebGuard: не удалось прочитать настройки из БД: ' . $e->getMessage(), 'webguard');

            return [];
        }

        $overrides = [];
        foreach ($rows as $row) {
            $value = $row['value'];
            $decoded = is_string($value) ? json_decode($value, true) : null;

            $overrides[(string) $row['key']] = json_last_error() === JSON_ERROR_NONE && $decoded !== null
                ? $decoded
                : $value;
        }

        return $overrides;
    }

    /**
     * @throws InvalidConfigException
     */
    protected function db(): \yii\db\Connection
    {
        $db = $this->db === null ? Yii::$app->getDb() : Yii::$app->get($this->db);

        if (!$db instanceof \yii\db\Connection) {
            throw new InvalidConfigException('Settings::$db должен указывать на yii\db\Connection.');
        }

        return $db;
    }
}
