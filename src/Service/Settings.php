<?php

/**
 * Типизированный доступ к настройкам WebGuard.
 *
 * Заменяет JRegistry ($this->params) из Joomla-плагина. Источник значений —
 * `defaults`: config/webguard.php пакета плюс params['webguard'] приложения.
 *
 * Админка удалена, поэтому оверрайды из таблицы webguard_setting больше НЕ
 * читаются: $dbOverrides по умолчанию false. Значения, сохранённые в ней
 * ранее, не действуют — правьте config/webguard.php.
 *
 * Результат кэшируется под тегом self::CACHE_TAG, поэтому сброс кэша
 * инвалидирует и значения, и все производные кэши (боты, гео).
 *
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use alexdotby\webguard\Guard\GeoblockGuard;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\caching\TagDependency;
use yii\db\Connection;

class Settings extends Component
{
    const CACHE_TAG = 'webguard.settings';

    /**
     * @var string Ключ кэша оверрайдов из версий до 1.0.1 — БЕЗ отпечатка params.
     *
     * Из-за него правка params-local.php не действовала: запись в кэше имела
     * бесконечный TTL, а ключ не зависел от params. Оставлен только для
     * диагностики (см. diagnoseOverrides) — больше не читается.
     */
    const LEGACY_OVERRIDES_CACHE_KEY = 'webguard:settings:overrides';

    /** @var string Событие: настройки сохранены (вместо Joomla onExtensionAfterSave) */
    const EVENT_AFTER_SAVE = 'afterSave';

    /** @var array<string, mixed> Дефолты из config/webguard.php */
    public $defaults = [];

    /**
     * @var bool Читать ли оверрайды из таблицы webguard_setting.
     *
     * false по умолчанию: админка удалена, единственный источник настроек —
     * config/webguard.php. Свойство оставлено, чтобы приложение могло вернуть
     * поведение, если хранит настройки в БД само.
     */
    public $dbOverrides = false;

    /** @var string|null Имя компонента БД, null — компонент приложения по умолчанию */
    public $db;

    /** @var string Имя таблицы с оверрайдами (без префикса) */
    public $tableName = '{{%webguard_setting}}';

    /** @var array<string, mixed>|null Разрешённые значения */
    private $values;

    /**
     * {@inheritdoc}
     *
     * Если defaults не переданы (например, Settings получен из контейнера
     * раньше, чем отработал Webguard::bootstrap(), или приложение подключило
     * пакет без компонента 'webguard' в конфиге), собираем их так же, как
     * Webguard::resolveDefaults(): база пакета + переопределения из params.
     *
     * Раньше здесь бросалось InvalidConfigException — из-за этого падала
     * любая консольная команда с невнятным стеком, хотя дефолты лежат
     * внутри пакета и вполне доступны.
     *
     * @return void
     */
    public function init()
    {
        parent::init();

        if ($this->defaults === []) {
            $this->defaults = $this->loadFallbackDefaults();
        }
    }

    /**
     * Собирает настройки: config/webguard.php пакета + params['webguard'].
     *
     * @return array<string, mixed>
     */
    protected function loadFallbackDefaults()
    {
        $base = [];

        // dirname(__DIR__, 2) — корень пакета (src/Service -> src -> корень).
        $file = dirname(__DIR__, 2) . '/config/webguard.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $base = $loaded;
            }
        }

        $fromParams = isset(Yii::$app->params['webguard']) ? Yii::$app->params['webguard'] : null;
        if (!is_array($fromParams)) {
            return $base;
        }

        return self::mergeDefaults($base, $fromParams);
    }

    /**
     * Сливает базовые дефолты с переопределениями из params.
     *
     * Ключи, которых нет в базе, ИГНОРИРУЮТСЯ и пишутся в warning-лог.
     * Это согласовано с save(), который тоже «принимает только известные
     * ключи»: иначе опечатка вида geoblok_enabled создавала новый ключ,
     * он попадал в Settings::all() (68 ключей вместо 67) и навсегда
     * сохранялся в БД как мёртвый мусор.
     *
     * Если база пуста (config/webguard.php недоступен), фильтровать нечем —
     * возвращаем переопределения целиком, чтобы настройки не пропали.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function mergeDefaults(array $base, array $overrides)
    {
        if ($base === [] || $overrides === []) {
            return $overrides === [] ? $base : $overrides;
        }

        $unknown = array_diff(array_keys($overrides), array_keys($base));
        if ($unknown !== []) {
            Yii::warning(
                'WebGuard: неизвестные ключи в params[\'webguard\'] проигнорированы: '
                . implode(', ', $unknown),
                'webguard'
            );
        }

        return array_merge($base, array_intersect_key($overrides, $base));
    }

    /**
     * Значение настройки без приведения типа.
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public function get($key, $default = null)
    {
        $values = $this->all();

        return isset($values[$key]) || array_key_exists($key, $values) ? $values[$key] : $default;
    }

    /**
     * Значение как bool (Joomla хранила флаги строками '0'/'1').
     *
     * @param string $key
     * @param bool   $default
     * @return bool
     */
    public function bool($key, $default = false)
    {
        $value = $this->get($key);

        if ($value === null) {
            return (bool) $default;
        }

        return is_bool($value) ? $value : (bool) (int) $value;
    }

    /**
     * Значение как int.
     *
     * @param string $key
     * @param int    $default
     * @return int
     */
    public function int($key, $default = 0)
    {
        $value = $this->get($key);

        return $value === null || $value === '' ? (int) $default : (int) $value;
    }

    /**
     * Значение как string.
     *
     * @param string $key
     * @param string $default
     * @return string
     */
    public function string($key, $default = '')
    {
        $value = $this->get($key);

        if ($value === null) {
            return (string) $default;
        }

        return is_scalar($value) ? (string) $value : (string) $default;
    }

    /**
     * Значение как массив (для блоков конфига вроде except).
     *
     * @param string $key
     * @param array  $default
     * @return array
     */
    public function array($key, array $default = [])
    {
        $value = $this->get($key);

        return is_array($value) ? $value : $default;
    }

    /**
     * Все настройки: дефолты, поверх — оверрайды из БД.
     *
     * @return array<string, mixed>
     */
    public function all()
    {
        if ($this->values !== null) {
            return $this->values;
        }

        $values = $this->defaults;

        foreach ($this->loadOverrides() as $key => $value) {
            $values[$key] = $value;
        }

        // Пресет стран переопределяет geoblock_countries (логика из конструктора плагина).
        $preset = isset($values['geoblock_preset']) ? (string) $values['geoblock_preset'] : '';
        if ($preset !== '' && isset(GeoblockGuard::PRESETS[$preset])) {
            $values['geoblock_countries'] = GeoblockGuard::PRESETS[$preset];
        }

        $this->values = $values;

        return $this->values;
    }

    /**
     * Сохраняет оверрайды настроек и инвалидирует кэш.
     *
     * @param array<string, mixed> $values Пары ключ => значение
     * @return void
     */
    public function save(array $values)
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

            if ($encoded === false) {
                $encoded = '';
            }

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
     *
     * @return void
     */
    public function reset()
    {
        $this->values = null;

        if (Yii::$app !== null && Yii::$app->getCache() !== null) {
            TagDependency::invalidate(Yii::$app->cache, [self::CACHE_TAG, BotCache::CACHE_TAG]);
        }
    }

    /**
     * Загружает оверрайды из БД (с кэшированием).
     *
     * Ключ кэша включает отпечаток defaults, то есть и params['webguard'].
     * Без этого правка params-local.php не давала эффекта: запись лежала
     * в кэше с бесконечным TTL и ключом-константой, поэтому Settings
     * продолжал отдавать старые значения (проверено: params=1, БД пуста,
     * а Settings::bool() возвращал false — из-за кэша с '0').
     *
     * @return array<string, mixed>
     */
    protected function loadOverrides()
    {
        if (!$this->dbOverrides) {
            return [];
        }

        $cache = Yii::$app !== null ? Yii::$app->getCache() : null;
        if ($cache === null) {
            return $this->queryOverrides();
        }

        $key = $this->overridesCacheKey();

        $cached = $cache->get($key);
        if ($cached !== false) {
            return $cached;
        }

        $overrides = $this->queryOverrides();
        $cache->set($key, $overrides, 0, new TagDependency(['tags' => [self::CACHE_TAG]]));

        return $overrides;
    }

    /**
     * Ключ кэша оверрайдов, зависящий от defaults (включая params).
     *
     * serialize() здесь непригоден: в настройках могут лежать замыкания
     * (custom_rules_callbacks), а попытка их сериализовать бросает
     * «Serialization of 'Closure' is not allowed» и роняет команду.
     * Поэтому значения нормализуются: замыкания заменяются меткой,
     * зависящей от места объявления, — ключ остаётся стабильным между
     * запросами и меняется, если правило переписали.
     *
     * @return string
     */
    public function overridesCacheKey()
    {
        return self::LEGACY_OVERRIDES_CACHE_KEY . ':' . md5($this->fingerprint($this->defaults));
    }

    /**
     * Строит отпечаток настроек, устойчивый к несериализуемым значениям.
     *
     * @param mixed $value
     * @return string
     */
    protected function fingerprint($value)
    {
        if (is_array($value)) {
            $parts = [];

            foreach ($value as $key => $item) {
                $parts[] = $key . '=' . $this->fingerprint($item);
            }

            return '[' . implode(',', $parts) . ']';
        }

        if ($value instanceof \Closure) {
            // Файл и строка объявления отличают одно правило от другого.
            // Содержимое замыкания прочитать нельзя, но при правке файла
            // обычно меняется и строка — этого достаточно для инвалидации.
            $ref = new \ReflectionFunction($value);

            return 'closure:' . $ref->getFileName() . ':' . $ref->getStartLine();
        }

        if (is_object($value)) {
            return 'object:' . get_class($value);
        }

        if (is_scalar($value) || $value === null) {
            return var_export($value, true);
        }

        return gettype($value);
    }

    /**
     * Диагностика расхождения между БД, кэшем и params.
     *
     * Нужна, чтобы отличить «в БД есть оверрайд» от «в кэше лежит устаревшая
     * запись»: doctor читает БД напрямую, а Settings — через кэш, поэтому
     * картина может расходиться, и это выглядит как «params не действует».
     *
     * Отдельно проверяется запись под СТАРЫМ ключом (без отпечатка params):
     * она уже не читается, но именно она была причиной «настройка из params
     * не применяется» в версиях до 1.0.1, поэтому о ней стоит сообщить —
     * чтобы человек понял, откуда взялся симптом, и почистил кэш.
     *
     * @return array{db: array<string,string>, cached: mixed, stale: bool, legacy: mixed}
     */
    public function diagnoseOverrides()
    {
        $db = [];
        try {
            $rows = (new \yii\db\Query())
                ->select(['key', 'value'])
                ->from($this->tableName)
                ->all($this->db());
            foreach ($rows as $row) {
                $db[(string) $row['key']] = (string) $row['value'];
            }
        } catch (\Exception $e) {
            // Таблицы нет — считаем пустой.
        }

        $cached = false;
        $legacy = false;

        if (Yii::$app !== null && Yii::$app->getCache() !== null) {
            $cached = Yii::$app->getCache()->get($this->overridesCacheKey());
            $legacy = Yii::$app->getCache()->get(self::LEGACY_OVERRIDES_CACHE_KEY);

            if ($cached === false) {
                $cached = null;
            }
            if ($legacy === false) {
                $legacy = null;
            }
        }

        // Устаревшей считаем запись, чьи значения расходятся с БД.
        $stale = false;
        if (is_array($cached)) {
            foreach ($cached as $k => $v) {
                $inDb = array_key_exists($k, $db);
                if (!$inDb || $db[$k] !== (string) $v) {
                    $stale = true;
                    break;
                }
            }
        }

        return ['db' => $db, 'cached' => $cached, 'stale' => $stale, 'legacy' => $legacy];
    }

    /**
     * @return array<string, mixed>
     */
    protected function queryOverrides()
    {
        try {
            $rows = (new \yii\db\Query())
                ->select(['key', 'value'])
                ->from($this->tableName)
                ->all($this->db());
        } catch (\Exception $e) {
            // Таблицы ещё нет (до миграции) — работаем на дефолтах, но не роняем сайт.
            Yii::warning('WebGuard: не удалось прочитать настройки из БД: ' . $e->getMessage(), 'webguard');

            return [];
        }

        $overrides = [];
        foreach ($rows as $row) {
            $value   = $row['value'];
            $decoded = is_string($value) ? json_decode($value, true) : null;

            $overrides[(string) $row['key']] = json_last_error() === JSON_ERROR_NONE && $decoded !== null
                ? $decoded
                : $value;
        }

        return $overrides;
    }

    /**
     * @throws InvalidConfigException
     * @return Connection
     */
    protected function db()
    {
        $db = $this->db === null ? Yii::$app->getDb() : Yii::$app->get($this->db);

        if (!$db instanceof Connection) {
            throw new InvalidConfigException('Settings::$db должен указывать на yii\db\Connection.');
        }

        return $db;
    }
}
