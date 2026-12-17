<?php

/**
 * Свойства запроса для кастомных правил.
 *
 * Плоский снимок контекста плюс результат уже выполненной проверки бота.
 * Отдаётся и декларативным правилам, и коллбекам — намеренно одинаково,
 * чтобы правило можно было перенести из конфига в код без переписывания.
 *
 * Почему не сам RequestContext: правилу нужен ещё и признак
 * `is_bot_verified`, которого в контексте нет — он появляется только после
 * проверки бота. Кроме того, плоский массив удобнее в JSON и в отладке.
 *
 * @package alexdotby\webguard\Dto
 */

namespace alexdotby\webguard\Dto;

class CustomRuleContext
{
    /** @var string IP клиента */
    public $ip = '';

    /** @var string User-Agent как есть */
    public $userAgent = '';

    /** @var string Код страны (верхний регистр) либо пусто */
    public $country = '';

    /** @var string Referer как есть */
    public $referrer = '';

    /** @var string Домен из referer (нижний регистр) либо пусто */
    public $referrerDomain = '';

    /** @var string Полный URI запроса вместе с query string */
    public $uri = '';

    /** @var string Путь без query string */
    public $path = '';

    /** @var string Расширение запрошенного файла (нижний регистр) */
    public $extension = '';

    /**
     * @var string Имя бота из User-Agent (нижний регистр) либо пусто.
     *
     * Пусто означает, что UA не похож ни на одного бота из knownBots —
     * это не то же самое, что «бот поддельный».
     */
    public $bot = '';

    /** @var bool UA опознан как поисковый бот из knownBots */
    public $isBot = false;

    /**
     * @var bool Бот подтверждён по range=, DNS или WHOIS.
     *
     * false при isBot = true означает подделку: клиент назвался ботом, но
     * проверку не прошёл. Именно этот признак нужен правилу «реферер
     * Google, а бот не подтверждён».
     */
    public $isBotVerified = false;

    /** @var bool Состояние бота неизвестно (WHOIS молчит) */
    public $isBotUnknown = false;

    /** @var bool Бот признан подделкой по WHOIS/DNS */
    public $isBotFake = false;

    /**
     * @var array<string, string> UTM-метки и клик-идентификаторы.
     *
     * Не весь GET: только ключи из Tracking::allParamKeys() плюс токен капчи.
     * Полный список параметров — в $query.
     */
    public $params = [];

    /**
     * @var array<string, string> ВСЕ GET-параметры запроса как есть.
     *
     * В отличие от $params, содержит любой параметр из query string, а не
     * только UTM и клик-идентификаторы. Нужен правилам, которые смотрят на
     * произвольные параметры приложения (например, на постраничность или
     * идентификатор товара).
     *
     * Значения приводятся к строке, параметры-массивы разворачиваются в
     * ключи с индексами: ?tag[0]=49 даёт 'tag[0]' => '49'.
     */
    public $query = [];

    /** @var string Источник данных о боте: range|dns|whois|cache|'' */
    public $botSource = '';

    /**
     * @var bool Гео-блокировка пропустила бы запрос.
     *
     * true — страна в разрешённых (при whitelist) либо не в запрещённых
     * (при blacklist). false — запрос был бы заблокирован по стране.
     */
    public $isGeoAllowed = true;

    /**
     * @var bool Выполнялась ли гео-блокировка на момент сборки контекста.
     *
     * false для ранних правил. Одно только is_geo_allowed = true ничего не
     * значит: это значение по умолчанию, а не результат проверки. Правило,
     * которому важна страна, должно убедиться, что geo_checked = true, —
     * иначе оно примет «не проверяли» за «проверили и пропустили».
     */
    public $geoChecked = true;

    /**
     * @var bool Гео-блокировка ВЫКЛЮЧЕНА (geoblock_enabled = 0).
     *
     * Отдельный признак: «пропущен» и «проверка не выполнялась» — разные
     * вещи. Правило, которое хочет блокировать не-РФ трафик самостоятельно,
     * должно уметь отличить выключенный геоблок от разрешённой страны.
     */
    public $isGeoDisabled = false;

    /**
     * @var bool Гео-блокировка обошла запрос, потому что это поисковый бот.
     *
     * GeoblockGuard пропускает ботов из knownBots без проверки страны.
     */
    public $isGeoBotBypass = false;

    /**
     * @var bool Страна не определена (геоблок писал GEOBLOCK_MISSING).
     */
    public $isGeoCountryMissing = false;

    /**
     * @var string Причина решения геоблока: allow|block|disabled|bot|missing|empty
     */
    public $geoReason = '';

    /**
     * @var bool Выполнена ли проверка бота на момент сборки контекста.
     *
     * false для ранних правил: они работают ДО BotdetectGuard, поэтому
     * is_bot_verified там всегда false — это «не проверяли», а не «не прошёл».
     * Без этого различия условие is_bot => 1 + is_bot_verified => 0
     * сработало бы на всех ботах без исключения.
     */
    public $botChecked = true;

    /**
     * @return array<string, mixed> Представление для коллбека и JSON
     */
    public function toArray()
    {
        return [
            'ip' => $this->ip,
            'user_agent' => $this->userAgent,
            'country' => $this->country,
            'referrer' => $this->referrer,
            'referrer_domain' => $this->referrerDomain,
            'uri' => $this->uri,
            'path' => $this->path,
            'extension' => $this->extension,
            'bot' => $this->bot,
            'is_bot' => $this->isBot,
            'is_bot_verified' => $this->isBotVerified,
            'is_bot_unknown' => $this->isBotUnknown,
            'is_bot_fake' => $this->isBotFake,
            'bot_source' => $this->botSource,
            'bot_checked' => $this->botChecked,
            'is_geo_allowed' => $this->isGeoAllowed,
            'geo_checked' => $this->geoChecked,
            'is_geo_disabled' => $this->isGeoDisabled,
            'is_geo_bot_bypass' => $this->isGeoBotBypass,
            'is_geo_country_missing' => $this->isGeoCountryMissing,
            'geo_reason' => $this->geoReason,
            'params' => $this->params,
            'query' => $this->query,
        ];
    }
}
