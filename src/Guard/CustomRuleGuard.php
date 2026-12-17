<?php

/**
 * Кастомные правила блокировки, задаваемые в config/webguard.php.
 *
 * Два вида правил, оба описаны в одном месте — ключе `custom_rules`:
 *
 *   1. Декларативные массивы условий (см. self::$conditions). Работают без
 *      PHP-кода, читаются из файла настроек и пригодны к сериализации.
 *
 *   2. Коллбеки 'имя' => function (array $props) { return bool; } в ключе
 *      custom_rules_callbacks. Для логики, которую условиями не выразить.
 *
 * ⚠️ Коллбеки живут ТОЛЬКО в файле конфига: в params['webguard'] приложения
 * или в config/webguard.php пакета. Замыкание нельзя ни сохранить в БД
 * (json_encode его не сериализует), ни править через какой-либо интерфейс —
 * это осознанное ограничение, а не недоделка.
 *
 * Правило сработало → blockOrCaptcha с событием CUSTOM_<ИМЯ> в верхнем
 * регистре. Имя правила обязано быть латиницей: код события уходит в
 * колонку event (30 символов, верхний регистр) и в разбор журнала.
 *
 * Проверяется последним шагом конвейера: к этому моменту известно,
 * подтверждён ли бот, — а это главный признак для отлова подделки
 * реферера («Referer: google.com», но бот проверку не прошёл).
 *
 * @package alexdotby\webguard\Guard
 */

namespace alexdotby\webguard\Guard;

use alexdotby\webguard\Dto\CustomRuleContext;
use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Guard\GeoblockGuard;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\BotCache;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\BotMatcher;
use alexdotby\webguard\Support\Csv;
use Yii;

class CustomRuleGuard extends BaseGuard
{
    /**
     * Поддерживаемые условия декларативных правил.
     *
     * Значение — список; внутри списка условия объединяются по OR, между
     * разными условиями — по AND. Ключи с суффиксом _not инвертируют
     * результат всего условия.
     *
     * @var string[]
     */
    public static $conditions = [
        'referrer_domain_in',
        'referrer_domain_not_in',
        'referrer_empty',
        'bot_in',
        'bot_not_in',
        'is_bot',
        'is_bot_verified',
        'is_bot_fake',
        'country_in',
        'country_not_in',
        'is_geo_allowed',
        'is_geo_disabled',
        'is_geo_bot_bypass',
        'is_geo_country_missing',
        'ip_in',
        'ip_not_in',
        'ua_contains',
        'ua_not_contains',
        'ua_matches',
        'path_contains',
        'path_not_contains',
        'extension_in',
        'query_key_exists',
        'query_key_absent',
        'query_value_contains',
    ];

    /**
     * @var BotCache
     */
    protected $cache;

    /**
     * @var bool Ранний режим: правила проверяются ДО белого списка.
     *
     * В этом режиме не собираются данные о боте (BotdetectGuard ещё не
     * отработал) и берётся другой набор правил — custom_rules_early.
     */
    protected $early = false;

    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param Blocker             $blocker
     * @param BotCache            $cache
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        BotCache $cache,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        $this->cache = $cache;

        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Проверяет запрос по всем кастомным правилам.
     *
     * @param RequestContext $ctx
     * @return bool всегда false: блокировка не возвращает управление
     */
    /**
     * Проверяет запрос по ранним правилам — до белого списка.
     *
     * Отличия от обычного check():
     *   - берётся набор custom_rules_early;
     *   - данные о боте не собираются: обработчик ботов ещё не работал,
     *     поэтому is_bot_verified был бы false у всех подряд;
     *   - коллбеки не вызываются: они получают полный $props, а здесь его
     *     часть недоступна.
     *
     * @param RequestContext $ctx
     * @return bool всегда false
     */
    public function checkEarly(RequestContext $ctx)
    {
        $this->early = true;

        try {
            return $this->check($ctx);
        } finally {
            $this->early = false;
        }
    }

    /**
     * Возвращает имена ранних правил, которые сработали бы на этом запросе.
     *
     * Для dry-run: наблюдатель обязан показать то же, что сделал бы реальный
     * конвейер, но НЕ блокировать и не писать события срабатывания.
     *
     * @param RequestContext $ctx
     * @return string[]
     */
    public function earlyMatches(RequestContext $ctx)
    {
        $this->early = true;

        try {
            $prop  = $this->buildContext($ctx);
            $names = [];

            foreach ($this->rules() as $rule) {
                if ($this->ruleMatches($rule, $prop)) {
                    $names[] = $rule['name'];
                }
            }

            return $names;
        } finally {
            $this->early = false;
        }
    }

    public function check(RequestContext $ctx)
    {
        $prop = $this->buildContext($ctx);
        $props = $prop->toArray();

        // Коллбеки в раннем режиме НЕ вызываются: они получают полный $props,
        // а на этом этапе данных о боте и геоблоке ещё нет. Коллбек, который
        // смотрит на is_bot_verified, принял бы «не проверяли» за «не прошёл»
        // и заблокировал бы весь поисковый трафик.
        foreach ($this->early ? [] : $this->callbacks() as $name => $callback) {
            if (call_user_func($callback, $props) === true) {
                $this->blockOrCaptcha('CUSTOM_' . strtoupper($name), $this->logData($props, $name));

                return false;
            }
        }

        foreach ($this->rules() as $rule) {
            if (!$this->ruleMatches($rule, $prop)) {
                continue;
            }

            $event = isset($rule['event']) && $rule['event'] !== ''
                ? (string) $rule['event']
                : strtoupper($rule['name']);

            $action = isset($rule['action']) ? (string) $rule['action'] : 'block';

            if ($action === 'log') {
                // Правило-наблюдатель: пишем событие, но не мешаем запросу.
                // Нужно, чтобы обкатать условие на живом трафике.
                $this->logger->event(
                    'CUSTOM_' . strtoupper($rule['name']),
                    'Custom rule matched (log only): ' . $this->describe($rule, $prop),
                    $this->logData($props, $rule['name'])
                );

                continue;
            }

            // 'captcha' — показать капчу (если настроена, иначе жёсткий блок);
            // 'block' и всё остальное — ЖЁСТКИЙ блок, без капчи. Иначе
            // action=block показывал бы капчу, когда captcha_enabled=1,
            // и «жёсткое» правило переставало бы быть жёстким.
            if ($action === 'captcha') {
                $this->blockOrCaptcha($this->eventCode($event), $this->logData($props, $rule['name']));

                return false;
            }

            $this->blocker->block($this->eventCode($event), null, $this->logData($props, $rule['name']));

            return false;
        }

        // Режим 'always': пишем дамп даже когда ни одно правило не совпало.
        // Отдельным событием, чтобы не путать со срабатыванием.
        if ($this->logEnabledFor('') && strtolower(trim((string) $this->settings->get('custom_rules_log_props', ''))) === 'always') {
            $this->logger->event(
                'CUSTOM_NO_MATCH',
                'Custom rules did not match',
                $this->logData($props)
            );
        }

        return false;
    }

    /**
     * Нужно ли писать свойства запроса для конкретного правила.
     *
     * Значение custom_rules_log_props понимает такие формы:
     *
     *   1 / true / 'matched'   — при срабатывании ЛЮБОГО правила;
     *   'always'               — всегда, даже если ни одно не совпало;
     *   0 / '' / false         — никогда;
     *   ['rule_a', 'rule_b']   — только при срабатывании этих правил;
     *   'rule_a,rule_b'        — то же строкой через запятую (или пробел).
     *
     * Список удобен тем, что дамп пишется точечно: одно правило под
     * разбор, остальные не засоряют журнал.
     *
     * ⚠️ Одиночное имя правила БЕЗ запятой не поддерживается намеренно:
     * его нельзя отличить от флага '1', и опечатка в имени молча
     * выключила бы запись. Для одного правила используйте список из
     * одного элемента: ['ref_fake'].
     *
     * @param string $ruleName Имя сработавшего правила ('' — ни одно не совпало)
     * @return bool
     */
    protected function logEnabledFor($ruleName)
    {
        $mode = $this->settings->get('custom_rules_log_props', 'matched');

        if (is_bool($mode)) {
            return $mode;
        }

        // Список имён: массив либо строка с разделителем.
        if (is_array($mode)) {
            $names = $mode;
        } elseif (is_string($mode) && (strpos($mode, ',') !== false || strpos($mode, ' ') !== false)) {
            $names = preg_split('/[\s,]+/', trim($mode), -1, PREG_SPLIT_NO_EMPTY);
        } else {
            $names = null;
        }

        if ($names !== null) {
            return $ruleName !== '' && in_array($ruleName, array_map('strval', $names), true);
        }

        $mode = strtolower(trim((string) $mode));

        if ($mode === 'always') {
            return true;
        }

        // 'matched', '1', 'true', 'yes', 'on' — включено для любого правила.
        if (in_array($mode, ['matched', '1', 'true', 'yes', 'on'], true)) {
            return $ruleName !== '';
        }

        // '0', '', 'false', 'no', 'off' и всё прочее — выключено.
        return false;
    }

    /**
     * Готовит данные для журнала.
     *
     * Возвращает [] когда запись выключена или правило не сработало (режим
     * matched). Иначе — очищенный дамп: без пустых значений и без того, что
     * уже лежит в отдельных колонках журнала (ip, страна, user_agent, url,
     * referrer). Иначе каждая запись дублировала бы половину строки и весила
     * вдвое больше.
     *
     * @param array<string, mixed> $props
     * @param string               $ruleName Имя сработавшего правила
     * @return array<string, mixed>
     */
    protected function logData(array $props, $ruleName = '')
    {
        if (!$this->logEnabledFor($ruleName)) {
            return [];
        }

        // В раннем режиме is_geo_allowed — значение по умолчанию, а не
        // вердикт гео-блокировки: она выполняется ниже по конвейеру.
        // Показывать его в дампе нельзя — «не проверяли» выглядело бы как
        // «проверили и пропустили», и по этому дампу принимали бы решения.
        if (isset($props['geo_checked']) && $props['geo_checked'] === false) {
            unset($props['is_geo_allowed'], $props['geo_reason'],
                $props['is_geo_disabled'], $props['is_geo_bot_bypass'],
                $props['is_geo_country_missing']);
        }

        // Ключи, которые уже есть в колонках webguard_log.
        foreach (['ip', 'user_agent', 'country', 'referrer', 'uri'] as $dupe) {
            unset($props[$dupe]);
        }

        // Флаги «проверка выполнена» сохраняем до очистки: dropEmpty()
        // вырезает false, а именно значение false здесь и несёт смысл —
        // «данных нет». Без них дамп не отличить от полного.
        $markers = [];

        foreach (['bot_checked', 'geo_checked'] as $marker) {
            if (array_key_exists($marker, $props)) {
                $markers[$marker] = (bool) $props[$marker];
                unset($props[$marker]);
            }
        }

        $props = $this->dropEmpty($props);

        return $props === [] && $markers === []
            ? []
            : ['props' => $markers + $props];
    }

    /**
     * Убирает пустые значения рекурсивно.
     *
     * Пустыми считаются '', null, [], false. Ноль и '0' СОХРАНЯЮТСЯ: это
     * осмысленные значения (например, is_geo_allowed = false несёт смысл,
     * но false отбрасывается как «нет данных» — для флагов это верно,
     * так как все флаги здесь по умолчанию false).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected function dropEmpty(array $values)
    {
        $result = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $value = $this->dropEmpty($value);

                if ($value === []) {
                    continue;
                }
            } elseif ($value === '' || $value === null || $value === false) {
                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * Декларативные правила из конфига.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rules()
    {
        $key   = $this->early ? 'custom_rules_early' : 'custom_rules';
        $rules = $this->settings->array($key, []);
        $result = [];

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            if (isset($rule['enabled']) && !$this->toBool($rule['enabled'])) {
                continue;
            }

            // Имя обязательно: без него нельзя построить код события, и
            // правило молча не сработает в журнале.
            if (!isset($rule['name']) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,22}$/', (string) $rule['name'])) {
                continue;
            }

            if (!isset($rule['when']) || !is_array($rule['when']) || $rule['when'] === []) {
                continue;
            }

            $result[] = $rule;
        }

        return $result;
    }

    /**
     * Коллбеки из конфига.
     *
     * Ключ — имя правила, значение — callable. Некорректные значения
     * отбрасываются: исключение в середине конвейера отдало бы 500
     * посетителю вместо страницы блокировки.
     *
     * @return array<string, callable>
     */
    public function callbacks()
    {
        $callbacks = $this->settings->array('custom_rules_callbacks', []);
        $result = [];

        foreach ($callbacks as $name => $callback) {
            if (!is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,22}$/', $name)) {
                continue;
            }

            if (!is_callable($callback)) {
                continue;
            }

            $result[$name] = $callback;
        }

        return $result;
    }

    /**
     * Проблемы конфигурации кастомных правил (для webguard/doctor).
     *
     * Молча проигнорированное правило — худший вид ошибки: настройка есть,
     * а защиты нет. Поэтому обо всех отброшенных правилах сообщаем отдельно.
     *
     * @return string[]
     */
    public function problems()
    {
        $problems = [];

        // Проверяются ОБА набора: ранние правила раньше не попадали сюда,
        // и отброшенное правило молчало — в конфиге оно есть, защиты нет,
        // и узнать об этом было неоткуда. Так, имя длиннее 23 символов
        // (колонка event вмещает 30, префикс CUSTOM_ занимает 7) тихо
        // выключало правило.
        foreach (['custom_rules', 'custom_rules_early'] as $key) {
            foreach ($this->settings->array($key, []) as $i => $rule) {
                $problems = array_merge($problems, $this->ruleProblems($rule, $key . '[' . $i . ']'));
            }
        }

        foreach ($this->settings->array('custom_rules_callbacks', []) as $name => $callback) {
            if (!is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,22}$/', $name)) {
                $problems[] = 'custom_rules_callbacks: некорректное имя правила — пропущено';
                continue;
            }

            if (!is_callable($callback)) {
                $problems[] = 'custom_rules_callbacks[\'' . $name . '\']: не callable — пропущено';
            }
        }

        return $problems;
    }

    /**
     * Проверяет одно правило и возвращает найденные проблемы.
     *
     * @param mixed  $rule
     * @param string $where Обозначение для сообщения: custom_rules[0]
     * @return string[]
     */
    protected function ruleProblems($rule, $where)
    {
        $problems = [];

        if (!is_array($rule)) {
            return [$where . ': правило не массив — пропущено'];
        }

        if (!isset($rule['name']) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,22}$/', (string) $rule['name'])) {
            $problems[] = $where . ': имя отсутствует, не латиница или длиннее 23 символов — пропущено';
        }

        if (!isset($rule['when']) || !is_array($rule['when']) || $rule['when'] === []) {
            $problems[] = $where . ': нет непустого блока when — пропущено';

            return $problems;
        }

        foreach ($rule['when'] as $condition => $expected) {
            if (!in_array($condition, self::$conditions, true)) {
                $problems[] = $where . ': неизвестное условие \'' . $condition
                    . '\' — правило пропущено';
                continue;
            }

            // Страны: опечатка в имени пресета дала бы пустой список, и условие
            // молча не сработало бы (или сработало бы всегда, если бы не
            // защита в conditionMatches).
            if ($condition === 'country_in' || $condition === 'country_not_in') {
                if (GeoblockGuard::resolveCountries($expected) === []) {
                    $problems[] = $where . ': ' . $condition . ' — пустой список стран. '
                        . 'Проверьте значение ' . json_encode($expected, JSON_UNESCAPED_UNICODE)
                        . '; известные пресеты: ' . implode(', ', array_keys(GeoblockGuard::PRESETS));
                }
            }
        }

        return $problems;
    }

    /**
     * Собирает свойства запроса для правил.
     *
     * @param RequestContext $ctx
     * @return CustomRuleContext
     */
    protected function buildContext(RequestContext $ctx)
    {
        $prop = new CustomRuleContext();

        $prop->ip = $ctx->getIp();
        $prop->userAgent = $ctx->getUserAgent();
        $prop->country = strtoupper($ctx->getCountry());
        $prop->referrer = $ctx->getReferrer();
        $prop->referrerDomain = $this->referrerDomain($ctx->getReferrer());
        $prop->uri = $ctx->getRequestUri();
        $prop->path = $ctx->path();
        $prop->extension = $ctx->extension();
        $prop->params = $ctx->getParams();
        $prop->query = $ctx->getQuery();

        // В раннем режиме проверка бота ещё не выполнялась: BotdetectGuard
        // идёт ниже по конвейеру. Заполнить поля можно, но is_bot_verified
        // окажется false у ВСЕХ — включая настоящих ботов, поэтому правило
        // вида is_bot => 1 + is_bot_verified => 0 поймало бы весь поисковый
        // трафик. Честнее не заполнять вовсе: bot_checked = false скажет
        // правилу, что данных нет.
        $knownBots = Csv::knownBots($this->settings->string('botdetect_known_bots', ''));

        if ($this->early) {
            $prop->botChecked = false;
            $prop->geoChecked = false;

            // Гео-блокировка в раннем режиме ещё не выполнялась: она идёт
            // ниже. Значение isGeoAllowed остаётся как есть (true) только
            // ради обратной совместимости условий — но geo_checked = false
            // прямо говорит, что это «не проверяли», а не вердикт.
            $prop->geoReason = '';

            return $prop;
        }

        $bot = BotMatcher::detectBot($ctx->getUserAgent(), $knownBots);

        if ($bot !== null) {
            $prop->bot = strtolower($bot);
            $prop->isBot = BotMatcher::isSearchBot($ctx->getUserAgent(), $knownBots);
            $this->applyBotState($prop, $ctx, $bot, $knownBots);
        }

        $this->applyGeoState($prop, $ctx, $knownBots);

        return $prop;
    }

    /**
     * Повторяет решение гео-блокировки, не прерывая запрос.
     *
     * Спросить GeoblockGuard напрямую нельзя: он возвращает false всегда, а
     * блокирует через Yii::$app->end(), то есть после его вызова управление
     * не возвращается. Поэтому решение вычисляется здесь по тем же настройкам
     * и в том же порядке, что и в GeoblockGuard::check().
     *
     * Порядок важен и повторяет оригинал:
     *   1. геоблок выключен            → проверки нет;
     *   2. поисковый бот из knownBots  → пропуск без проверки страны;
     *   3. пустая страна               → GEOBLOCK_MISSING;
     *   4. пустой список стран         → блокировать нечего;
     *   5. blacklist/whitelist         → решение по списку.
     *
     * @param CustomRuleContext    $prop
     * @param RequestContext       $ctx
     * @param array<string, mixed> $knownBots
     * @return void
     */
    protected function applyGeoState(CustomRuleContext $prop, RequestContext $ctx, array $knownBots)
    {
        $prop->isGeoAllowed = true;

        if (!$this->settings->bool('geoblock_enabled')) {
            $prop->isGeoDisabled = true;
            $prop->geoReason = 'disabled';

            return;
        }

        if (BotMatcher::isSearchBot($ctx->getUserAgent(), $knownBots)) {
            $prop->isGeoBotBypass = true;
            $prop->geoReason = 'bot';

            return;
        }

        if ($ctx->getCountry() === '') {
            $prop->isGeoCountryMissing = true;
            // geoblock_missing_action = deny означает блокировку, но это
            // отдельный случай: страны нет, решать по списку нечего.
            $prop->isGeoAllowed = $this->settings->string('geoblock_missing_action', 'allow') !== 'deny';
            $prop->geoReason = 'missing';

            return;
        }

        $countries = RequestContext::countries($this->settings->string('geoblock_countries', ''));

        if ($countries === []) {
            $prop->geoReason = 'empty';

            return;
        }

        $mode   = $this->settings->string('geoblock_mode', 'blacklist');
        $inList = in_array($ctx->getCountry(), $countries, true);

        $shouldBlock = ($mode === 'blacklist' && $inList)
            || ($mode === 'whitelist' && !$inList);

        $prop->isGeoAllowed = !$shouldBlock;
        $prop->geoReason = $shouldBlock ? 'block' : 'allow';
    }

    /**
     * Подставляет результат уже выполненной проверки бота из кэша.
     *
     * Отдельно проверять не нужно: BotdetectGuard идёт раньше и уже
     * положил вердикт в кэш. Читаем его, чтобы не делать DNS/WHOIS дважды.
     *
     * @param CustomRuleContext     $prop
     * @param RequestContext        $ctx
     * @param string                $bot
     * @param array<string, mixed>  $knownBots
     * @return void
     */
    protected function applyBotState(CustomRuleContext $prop, RequestContext $ctx, $bot, array $knownBots)
    {
        $state = $this->cache->get($ctx->getIp(), $bot);

        // Диапазоны проверяются здесь же: BotdetectGuard мог пропустить
        // бота из-за отключённой DNS-проверки, а правило должно видеть
        // картину независимо от её настроек.
        if (BotMatcher::ipInRanges($ctx->getIp(), BotMatcher::rangesOf($bot, $knownBots))) {
            $prop->isBotVerified = true;
            $prop->botSource = 'range';

            return;
        }

        if ($state === BotCache::STATE_VALID) {
            $prop->isBotVerified = true;
            $prop->botSource = 'cache';
        } elseif ($state === BotCache::STATE_UNKNOWN) {
            $prop->isBotUnknown = true;
        } elseif ($state === BotCache::STATE_FAKE) {
            $prop->isBotFake = true;
        }
    }

    /**
     * Проверяет одно декларативное правило.
     *
     * @param array<string, mixed> $rule
     * @param CustomRuleContext    $prop
     * @return bool
     */
    protected function ruleMatches(array $rule, CustomRuleContext $prop)
    {
        foreach ($rule['when'] as $condition => $expected) {
            if (!$this->conditionMatches($condition, $expected, $prop)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Проверяет одно условие.
     *
     * Неизвестное условие считается НЕвыполненным: правило пропускает
     * запрос, а не блокирует его по опечатке в конфиге.
     *
     * @param string $condition
     * @param mixed  $expected
     * @param CustomRuleContext $prop
     * @return bool
     */
    protected function conditionMatches($condition, $expected, CustomRuleContext $prop)
    {
        switch ($condition) {
            case 'referrer_domain_in':
                return $this->inList($prop->referrerDomain, $expected, true);

            case 'referrer_domain_not_in':
                return !$this->inList($prop->referrerDomain, $expected, true);

            case 'referrer_empty':
                return $this->toBool($expected) === ($prop->referrer === '');

            case 'bot_in':
                return $this->inList($prop->bot, $expected, false);

            case 'bot_not_in':
                return !$this->inList($prop->bot, $expected, false);

            case 'is_bot':
                return $this->toBool($expected) === $prop->isBot;

            case 'is_bot_verified':
                return $this->toBool($expected) === $prop->isBotVerified;

            case 'is_bot_fake':
                return $this->toBool($expected) === $prop->isBotFake;

            // Значение может быть списком кодов, именем пресета
            // ('cis_border') или 'preset:cis_border'. Разворачивает
            // GeoblockGuard::resolveCountries() — единый источник пресетов.
            //
            // Пустой результат (опечатка в имени пресета) считается
            // НЕвыполненным условием в обе стороны. Иначе country_not_in
            // с опечаткой 'cis_bordr' давал бы !false = true и блокировал
            // весь трафик: правило выглядело бы настроенным, а на деле
            // рубило бы всех подряд.
            case 'country_in':
            case 'country_not_in':
                $list = GeoblockGuard::resolveCountries($expected);

                if ($list === []) {
                    return false;
                }

                $hit = $this->inList($prop->country, $list, true);

                return $condition === 'country_in' ? $hit : !$hit;

            case 'is_geo_allowed':
                return $this->toBool($expected) === $prop->isGeoAllowed;

            case 'is_geo_disabled':
                return $this->toBool($expected) === $prop->isGeoDisabled;

            case 'is_geo_bot_bypass':
                return $this->toBool($expected) === $prop->isGeoBotBypass;

            case 'is_geo_country_missing':
                return $this->toBool($expected) === $prop->isGeoCountryMissing;

            case 'ip_in':
                return $this->ipMatches($prop->ip, $expected);

            case 'ip_not_in':
                return !$this->ipMatches($prop->ip, $expected);

            case 'ua_contains':
                return $this->containsAny($prop->userAgent, $expected);

            case 'ua_not_contains':
                return !$this->containsAny($prop->userAgent, $expected);

            case 'ua_matches':
                return $this->matchesAnyRegex($prop->userAgent, $expected);

            case 'path_contains':
                return $this->containsAny($prop->path, $expected);

            case 'path_not_contains':
                return !$this->containsAny($prop->path, $expected);

            case 'extension_in':
                return $this->inList($prop->extension, $expected, false);

            // Параметры-массивы разворачиваются в ключи с индексами, поэтому
            // теговый фильтр ?tag[0]=49 проверяется ключом 'tag[0]'.
            case 'query_key_exists':
                return $this->queryKeyAny($prop->query, $expected, true);

            case 'query_key_absent':
                return $this->queryKeyAny($prop->query, $expected, false);

            case 'query_value_contains':
                return $this->queryValueAny($prop->query, $expected);

            default:
                return false;
        }
    }

    /**
     * Есть ли в query хотя бы один из перечисленных ключей.
     *
     * Проверяется наличие КЛЮЧА, а не значения: пустой параметр
     * (?tag=) считается присутствующим — он всё равно часть фильтра.
     *
     * @param array<string, string> $query
     * @param mixed                 $keys
     * @param bool                  $exists true — ищем наличие, false — отсутствие
     * @return bool
     */
    protected function queryKeyAny(array $query, $keys, $exists)
    {
        if (!is_array($keys) || $keys === []) {
            return false;
        }

        foreach ($keys as $key) {
            $key = (string) $key;

            if ($key !== '' && array_key_exists($key, $query) === $exists) {
                return true;
            }
        }

        return false;
    }

    /**
     * Содержит ли значение какого-либо query-параметра подстроку из списка.
     *
     * @param array<string, string> $query
     * @param mixed                 $needles
     * @return bool
     */
    protected function queryValueAny(array $query, $needles)
    {
        if (!is_array($needles) || $needles === []) {
            return false;
        }

        foreach ($query as $value) {
            foreach ($needles as $needle) {
                $needle = (string) $needle;

                if ($needle !== '' && stripos((string) $value, $needle) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Значение входит в список (без учёта регистра).
     *
     * Пустое значение не проходит проверку никогда: иначе правило вида
     * referrer_domain_in срабатывало бы на запросах вообще без Referer.
     *
     * @param string $value
     * @param mixed  $list
     * @param bool   $upper
     * @return bool
     */
    protected function inList($value, $list, $upper)
    {
        if ($value === '' || !is_array($list)) {
            return false;
        }

        $needle = $upper ? strtoupper($value) : strtolower($value);

        foreach ($list as $item) {
            $item = $upper ? strtoupper((string) $item) : strtolower((string) $item);

            if ($item !== '' && $item === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * IP входит в один из IP/CIDR списка.
     *
     * @param string $ip
     * @param mixed  $list
     * @return bool
     */
    protected function ipMatches($ip, $list)
    {
        if ($ip === '' || !is_array($list)) {
            return false;
        }

        $ranges = [];

        foreach ($list as $item) {
            if (is_string($item) && trim($item) !== '') {
                $ranges[] = trim($item);
            }
        }

        return $ranges !== [] && BotMatcher::ipInRanges($ip, $ranges);
    }

    /**
     * Строка содержит одну из подстрок (без учёта регистра).
     *
     * @param string $haystack
     * @param mixed  $needles
     * @return bool
     */
    protected function containsAny($haystack, $needles)
    {
        if ($haystack === '' || !is_array($needles)) {
            return false;
        }

        foreach ($needles as $needle) {
            $needle = (string) $needle;

            if ($needle !== '' && stripos($haystack, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Строка подходит хотя бы под одну регулярку.
     *
     * Битый шаблон игнорируется: ошибка в конфиге не должна валить запрос.
     *
     * @param string $value
     * @param mixed  $patterns
     * @return bool
     */
    protected function matchesAnyRegex($value, $patterns)
    {
        if ($value === '' || !is_array($patterns)) {
            return false;
        }

        foreach ($patterns as $pattern) {
            $pattern = (string) $pattern;

            if ($pattern === '') {
                continue;
            }

            if (@preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Домен из URL реферера, без www.
     *
     * @param string $referrer
     * @return string
     */
    protected function referrerDomain($referrer)
    {
        if ($referrer === '') {
            return '';
        }

        $host = @parse_url($referrer, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return '';
        }

        $host = strtolower($host);

        return strncmp($host, 'www.', 4) === 0 ? substr($host, 4) : $host;
    }

    /**
     * Нормализует код события: верхний регистр, префикс CUSTOM_.
     *
     * Имя правила уже проверено по длине (до 23 символов), поэтому обрезка
     * здесь не нужна: молчаливое усечение кода разошлось бы с настройкой
     * и сломало бы разбор журнала.
     *
     * @param string $event
     * @return string
     */
    protected function eventCode($event)
    {
        $event = strtoupper($event);

        if (strncmp($event, 'CUSTOM_', 7) !== 0) {
            $event = 'CUSTOM_' . $event;
        }

        return substr($event, 0, 30);
    }

    /**
     * Человекочитаемое объяснение срабатывания для журнала.
     *
     * @param array<string, mixed> $rule
     * @param CustomRuleContext    $prop
     * @return string
     */
    protected function describe(array $rule, CustomRuleContext $prop)
    {
        return 'rule ' . $rule['name']
            . ', ip ' . $prop->ip
            . ', country ' . ($prop->country !== '' ? $prop->country : '--')
            . ', bot ' . ($prop->bot !== '' ? $prop->bot : 'none')
            . ($prop->isBot && !$prop->isBotVerified ? ' (unverified)' : '')
            . ', referrer ' . ($prop->referrerDomain !== '' ? $prop->referrerDomain : '--');
    }

    /**
     * Приводит значение из конфига к bool.
     *
     * @param mixed $value
     * @return bool
     */
    protected function toBool($value)
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array($value, [1, '1', 'true', 'yes', 'on'], true);
    }
}
