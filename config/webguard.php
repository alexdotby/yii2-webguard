<?php

/**
 * Единый источник правды по параметрам Advanced WebGuard для Yii2.
 *
 * Значения перенесены 1:1 из `<config><fields>` манифеста Joomla-плагина
 * (advanced_webguard.xml) — именно они были действующими дефолтами, так как
 * Joomla всегда передавала параметр в `$params->get()`, и «запасные» значения
 * из кода (`get('geoblock_enabled', 1)` при XML default=0) никогда не срабатывали.
 * Рассинхрон XML ↔ код устранён: дефолт теперь один.
 *
 * Подключается в конфиг приложения:
 *
 *   'params' => ['webguard' => require __DIR__ . '/webguard.php'],
 *
 * Значения можно переопределять в админке (таблица webguard_setting) —
 * см. alexdotby\webguard\Service\Settings::$dbOverrides.
 *
 * ВАЖНО (PHP 7.1): многострочные значения заданы heredoc-синтаксисом, а
 * закрывающий маркер не может стоять в одной строке с запятой — поэтому
 * значения сначала присваиваются переменным, а уже они попадают в массив.
 * Гибкий heredoc (с отступом у маркера) и запятая после маркера — PHP 7.3+.
 *
 * @package alexdotby\webguard
 */

$blockPageTemplate = <<<'HTML'
<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="robots" content="noindex, nofollow">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Доступ ограничен</title>
  <style>
    body { font-family: Arial, sans-serif; max-width: 500px; margin: 80px auto; text-align: center; }
    p { color: #666; margin-bottom: 30px; }
  </style>
</head>
<body>
  <h1>Доступ ограничен</h1>
  <p>Запрос отклонён автоматической защитой сайта. Если вы обычный
     посетитель — это займёт несколько секунд.</p>
  {{captcha_widget}}
</body>
</html>
HTML;

$knownBots = <<<'BOTS'
360spider:360.cn,so.com
adidxbot:search.msn.com,bing.com;owner=microsoft|msft|bing
amazonbot:amazon.com;owner=amazon|aws|at-88-z
apis-google:googlebot.com,google.com;owner=google|gogl
applebot:apple.com
archive.org_bot:archive.org
baiduspider:baidu.com,baidu.jp
bingbot:search.msn.com,bing.com;owner=microsoft|msft|bing
bingpreview:search.msn.com,bing.com;owner=microsoft|msft|bing
bitlybot:bit.ly
bytespider:bytedance.com
ccbot:commoncrawl.org
chatgpt-user:openai.com;owner=openai|open ai|amazon|microsoft
claudebot:anthropic.com
coccocbot:coccoc.com
daumoa:daum.net
discordbot:discord.com
duckduckbot:duckduckgo.com
duplexweb-google:googlebot.com,google.com;owner=google|gogl
embedly:embed.ly
exabot:exalead.com
feedfetcher-google:googlebot.com,google.com;owner=google|gogl
ips/1.0:microsoft.com
google-inspectiontool:googlebot.com,google.com;owner=google|gogl
google-read-aloud:googlebot.com,google.com;owner=google|gogl
googlebot:googlebot.com,google.com;owner=google|gogl
googleimageproxy:googlebot.com,google.com;owner=google|gogl
googleother:googlebot.com,google.com;owner=google|gogl
gptbot:openai.com;owner=openai|open ai|amazon|microsoft
ia_archiver:archive.org
letsencrypt.org:letsencrypt.org
linkedinbot:linkedin.com
mail.ru_bot:mail.ru
mediapartners-google:googlebot.com,google.com;owner=google|gogl
meta-externalagent:facebook.com,fb.com,meta.com;owner=meta platforms|facebook|fb-block;range=57.141.6.0/24
meta-externalfetcher:facebook.com,fb.com,meta.com;owner=meta platforms|facebook|fb-block;range=57.141.6.0/24
meta-webindexer:meta.com,facebook.com,fb.com;owner=meta platforms|facebook|fb-block;range=57.141.6.0/24
microsoftpreview:search.msn.com,bing.com;owner=microsoft|msft|bing
mojeekbot:mojeek.com
oai-searchbot:openai.com;owner=openai|open ai|amazon|microsoft
openai:microsoft.com
perplexitybot:perplexity.ai;owner=perplexity|amazon
petalbot:petalsearch.com,huawei.com
pinterestbot:pinterest.com
qwantify:qwant.com
redditbot:reddit.com
seznambot:seznam.cz
schema.org:schema.org,validator.schema.org,google.com
skypeuripreview:skype.com,microsoft.com
slack-imgproxy:slack.com
slackbot-linkexpanding:slack.com
slurp:yahoo.com,crawl.yahoo.net
sogou:sogou.com
storebot-google:googlebot.com,google.com;owner=google|gogl
telegrambot:telegram.org
viber:viber.com
vkshare:vk.com,vk.ru,di-net.ru
whatsapp:whatsapp.com,facebook.com,fb.com
yandexaccessibilitybot:yandex.ru,yandex.com,yandex.net
yandexblogs:yandex.ru,yandex.com,yandex.net
yandexbot:yandex.ru,yandex.com,yandex.net;owner=yandex
yandexfavicons:yandex.ru,yandex.com,yandex.net
yandeximageresizer:yandex.ru,yandex.com,yandex.net
yandeximages:yandex.ru,yandex.com,yandex.net
yandexmedia:yandex.ru,yandex.com,yandex.net
yandexmetrika:yandex.ru,yandex.com,yandex.net
yandexmobilebot:yandex.ru,yandex.com,yandex.net
yandexrenderresourcesbot:yandex.ru,yandex.com,yandex.net
yandexturbo:yandex.ru,yandex.com,yandex.net
yandexvideo:yandex.ru,yandex.com,yandex.net
yeti:naver.com
yisouspider:yisou.com
BOTS;

return [

    // -----------------------------------------------------------------
    //  Общие
    // -----------------------------------------------------------------

    /** @var int TTL кэша в секундах (кеш ботов/гео/служебных ключей) */
    'cache_ttl' => 86400,

    /** @var string HTML-шаблон страницы блокировки. {{captcha_widget}} — точка вставки капчи */
    'block_page_template' => $blockPageTemplate,

    /** @var int HTTP-статус страницы блокировки: 403 | 404 | 503 */
    'block_http_status' => 403,

    // -----------------------------------------------------------------
    //  Гео-блокировка
    // -----------------------------------------------------------------

    'geoblock_enabled' => 0,
    'geoblock_mode' => 'blacklist',              // blacklist | whitelist
    'geoblock_preset' => '',                     // '' | cis | cis_border | all
    'geoblock_countries' => 'RU,CN,KP,IR',
    /**
     * @var string Имя HTTP-заголовка с кодом страны ISO 3166-1 alpha-2.
     * Для совместимости с Joomla-конфигом допускается запись в стиле $_SERVER
     * (HTTP_GEOIP_COUNTRY_CODE) — ContextFactory её нормализует.
     */
    'geoblock_header_key' => 'X-Geoip-Country-Code',
    'geoblock_missing_action' => 'allow',        // allow | deny

    // -----------------------------------------------------------------
    //  Белый список
    // -----------------------------------------------------------------

    'whitelist_enabled' => 0,
    'whitelist_log' => 1,

    // Правило 1: UTM и клик-идентификаторы
    'wl_utm_enabled' => 1,
    'wl_utm_mode' => 'any',                      // any | strict
    'wl_utm_sources' => "yandex_direct\ngoogle_ads\nemail\nvk_ads",
    'wl_utm_case_sensitive' => 0,
    'wl_utm_cookie_ttl' => 2592000,              // 30 дней
    'wl_utm_cookie_secure' => 1,
    'wl_utm_detect_gclid' => 1,
    'wl_utm_detect_yclid' => 1,
    'wl_utm_detect_fbclid' => 1,
    'wl_utm_detect_other' => 1,

    // Правило 2: IP / CIDR
    'wl_ip_enabled' => 0,
    'wl_ip_list' => '',

    // Правило 3: Referrer
    'wl_ref_enabled' => 0,
    'wl_ref_domains' => '',

    // Правило 4: URL / маски
    'wl_url_enabled' => 0,
    'wl_url_list' => '',

    // -----------------------------------------------------------------
    //  Чёрный список
    // -----------------------------------------------------------------

    'blacklist_enabled' => 0,
    'bl_ip_enabled' => 0,
    'bl_ip_list' => '',
    'bl_url_enabled' => 0,
    'bl_url_list' => '',

    // -----------------------------------------------------------------
    //  Яндекс SmartCaptcha
    // -----------------------------------------------------------------

    'captcha_enabled' => 0,
    'captcha_server_key' => '',
    'captcha_client_key' => '',
    'captcha_lang' => 'ru',
    'captcha_invisible' => 0,
    'captcha_verify_timeout' => 5,

    // -----------------------------------------------------------------
    //  Обнаружение поддельных роботов
    // -----------------------------------------------------------------

    'botdetect_enabled' => 0,
    'botdetect_dns_verify' => 1,
    'botdetect_whois_fallback' => 1,
    'botdetect_known_bots' => $knownBots,
    'botdetect_country_bypass' => '',

    // -----------------------------------------------------------------
    //  Кастомные правила блокировки
    // -----------------------------------------------------------------
    //
    // По умолчанию СПИСОК ПУСТ: правила ничего не блокируют, пока вы их не
    // добавите. Проверяются последним шагом конвейера — после проверки
    // ботов, когда уже известно, подтверждён ли бот по DNS/WHOIS/range.
    //
    // Правило — массив:
    //
    //   'name'    => 'ref_google_fake',
    //       Латиница, до 23 символов. Уходит в код события как
    //       CUSTOM_REF_GOOGLE_FAKE. Предел 23 = 30 (длина колонки event)
    //       минус 7 (префикс CUSTOM_). Длиннее — правило отбрасывается,
    //       doctor сообщает об этом. Делайте имя говорящим: в журнале
    //       видно ТОЛЬКО код события, не имя правила.
    //
    //   'enabled' => 1,
    //       0 — выключить правило, не удаляя его. Можно не указывать,
    //       тогда правило включено.
    //
    //   'action'  => 'block',
    //       'block'   — жёсткая блокировка, БЕЗ капчи;
    //       'captcha' — показать капчу (если настроена, иначе жёсткий блок);
    //       'log'     — ТОЛЬКО запись в журнал, запрос пропускается.
    //       ⚠️ block и captcha — РАЗНОЕ: block капчу не предлагает.
    //       Начинайте с 'log': посмотрите в журнале, что попадает под
    //       правило, и лишь потом ставьте 'block'.
    //
    //   'when'    => [ ... ],
    //       Условия. Между собой — AND (все должны выполниться),
    //       внутри списка значений — OR (достаточно одного).
    //
    // Условия и что они проверяют:
    //
    //   'referrer_domain_in'     => ['google.com', 'google.ru']
    //       Домен из Referer. 'www.' отбрасывается, регистр не важен.
    //       Пустой Referer условие НЕ проходит — прямые заходы не попадут.
    //   'referrer_domain_not_in' => ['example.com']
    //       Обратное к предыдущему.
    //   'referrer_empty'         => 1
    //       1 — Referer пуст, 0 — непуст.
    //   'bot_in' / 'bot_not_in'  => ['googlebot', 'bingbot']
    //       Имя бота, извлечённое из User-Agent. Пусто у обычных браузеров.
    //   'is_bot'                 => 1
    //       UA опознан как поисковый бот из botdetect_known_bots.
    //       Отличается от 'bot_in': здесь проверка по списку knownBots.
    //   'is_bot_verified'        => 0
    //       Бот подтверждён по range= / DNS / WHOIS. Ключевой признак:
    //       'is_bot' => 1 вместе с 'is_bot_verified' => 0 означает, что
    //       клиент НАЗВАЛСЯ ботом, но проверку не прошёл — подделка.
    //   'is_bot_fake'            => 1
    //       WHOIS прямо сказал, что сеть принадлежит другому оператору.
    //   'country_in' / 'country_not_in' => ['RU', 'BY']
    //       Код страны из geoip, верхний регистр. Вместо списка можно
    //       указать ПРЕСЕТ — те же, что у гео-блокировки:
    //         'country_not_in' => 'cis'          // 15 стран СНГ
    //         'country_not_in' => 'cis_border'   // 31 страна с приграничьем
    //         'country_in'     => 'preset:cis'   // явная форма
    //       Пресет — имя без запятой и не из двух букв. Одна страна ('RU')
    //       остаётся кодом страны, а не именем пресета.
    //       ⚠️ Опечатка в имени пресета ('cis_bordr') даёт пустой список:
    //       условие считается НЕвыполненным в обе стороны, правило не
    //       сработает. doctor назовёт опечатку.
    //   'is_geo_allowed'         => 0
    //       Решение гео-блокировки: пропустила бы (1) или нет (0).
    //       Учитывает режим blacklist/whitelist и пресет стран.
    //   'is_geo_disabled'        => 1
    //       Гео-блокировка выключена — проверки не было вовсе.
    //   'is_geo_bot_bypass'      => 1
    //       Бот из knownBots обошёл гео-блокировку.
    //   'is_geo_country_missing' => 1
    //       Страна не определена (GEOBLOCK_MISSING).
    //   'ip_in' / 'ip_not_in'    => ['1.2.3.4', '10.0.0.0/8']
    //       Отдельный IP или CIDR. IPv4.
    //   'ua_contains' / 'ua_not_contains' => ['curl', 'python-requests']
    //       Подстрока в User-Agent, регистр не важен.
    //   'ua_matches'             => ['#^Mozilla/5\.0 \(compatible;#i']
    //       Регулярка (можно список). Битый шаблон игнорируется.
    //   'path_contains' / 'path_not_contains' => ['/catalog/']
    //       Подстрока в пути запроса без query string.
    //   'extension_in'           => ['php', 'xml']
    //       Расширение запрошенного файла, без точки.
    //   'query_key_exists'       => ['tag[0]', 'page']
    //       Есть ли в query такой ключ. Параметры-массивы разворачиваются
    //       в ключи с индексами, поэтому ?tag[0]=49 проверяется ключом
    //       'tag[0]'. Пустое значение (?tag[0]=) считается присутствующим.
    //   'query_key_absent'       => ['page']
    //       Ключа в query НЕТ.
    //   'query_value_contains'   => ['promo']
    //       Значение любого query-параметра содержит подстроку.
    //
    // Неизвестное условие считается НЕвыполненным: правило пропустит
    // запрос. Ошибка в конфиге не должна блокировать живых посетителей,
    // но doctor назовёт её дословно — проверяйте после правки.
    //
    // Пример (раскомментируйте, предварительно поставив 'action' => 'log'):
    // закрывает подделку реферера — клиент пришёл якобы из Google, но
    // проверку бота не прошёл.
    //
    // [
    //     'name' => 'ref_google_fake',
    //     'enabled' => 1,
    //     'action' => 'log',
    //     'when' => [
    //         'referrer_domain_in' => ['google.com', 'google.ru', 'google.by'],
    //         'is_bot' => 1,
    //         'is_bot_verified' => 0,
    //     ],
    // ],
    'custom_rules' => [],

    /**
     * Ранние правила: проверяются ВЫШЕ белого списка.
     *
     * Зачем: белый список (UTM, IP, Referer, URL) пропускает запрос и
     * прерывает конвейер — обычные правила его уже не видят. Если нужно
     * заблокировать того, кто подделывает Referer на google.com или ходит
     * с белого IP, правило должно стоять выше.
     *
     * Формат — тот же, что у custom_rules (name/enabled/action/when).
     * Пример: блокировать заходы по тегам не из России.
     *
     *   [
     *       'name' => 'tags_not_ru',
     *       'enabled' => 1,
     *       'action' => 'log',
     *       'when' => [
     *           'path_contains' => ['/articles/', '/catalog/'],
     *           'query_key_exists' => ['tag[0]'],
     *           'country_not_in' => ['RU', 'BY', 'KZ'],
     *       ],
     *   ],
     *
     * ⚠️ ЧТО НЕДОСТУПНО в ранних правилах:
     *   - is_bot, is_bot_verified, is_bot_unknown, is_bot_fake, bot_source —
     *     проверка ботов идёт НИЖЕ, данные ещё не собраны;
     *   - is_geo_allowed, is_geo_*, geo_reason — гео-блокировка тоже ниже.
     * Флаги bot_checked = false и geo_checked = false говорят правилу, что
     * соответствующих данных нет. is_geo_allowed при этом может быть true —
     * это значение по умолчанию, а НЕ вердикт: не полагайтесь на него.
     * В дамп журнала geo-поля в раннем режиме не попадают вовсе.
     * Условие is_bot => 1 + is_bot_verified => 0 здесь сработало бы на
     * ВСЕХ ботах подряд, поэтому такие правила надо писать по стране,
     * пути и UA, а не по результатам проверки.
     *
     * ⚠️ Коллбеки (custom_rules_callbacks) здесь НЕ вызываются: они
     * получают полный $props, а часть его на этом этапе недоступна.
     *
     * ⚠️ Место в конвейере — сразу после капчи. Прошедший капчу посетитель
     * получает куку _bypass, и она проверяется ВЫШЕ: цикла «капча -> блок ->
     * капча» не будет.
     */
    'custom_rules_early' => [],

    /**
     * Коллбеки для логики, которую условиями не выразить.
     *
     * ВНИМАНИЕ: работают ТОЛЬКО из файла конфига. Замыкание не сериализуется
     * в JSON, поэтому в БД такие правила не сохранить.
     *
     * Сигнатура: function (array $props) { return bool; }
     *
     * $props: ip, user_agent, country, referrer, referrer_domain, uri,
     *         path, extension, bot, is_bot, is_bot_verified, is_bot_unknown,
     *         is_bot_fake, bot_source, is_geo_allowed, is_geo_disabled,
     *         is_geo_bot_bypass, is_geo_country_missing, geo_reason,
     *         params, query.
     *
     * params — только UTM и клик-идентификаторы (фиксированный набор).
     * query  — ВСЕ GET-параметры запроса строками, любые ключи приложения.
     *          Параметры-массивы разворачиваются в ключи с индексами:
     *          ?tag[0]=49 -> 'tag[0]' => '49'.
     *
     * Возврат true — блокировать с событием CUSTOM_<ИМЯ>.
     * Имя ключа — то же ограничение, до 23 символов латиницы.
     *
     * Пример:
     * 'slow_scanner' => function (array $props) {
     *     return $props['bot'] === 'curl' && $props['country'] !== 'RU';
     * },
     */
    'custom_rules_callbacks' => [],

    /**
     * Писать в журнал свойства запроса, переданные правилу.
     *
     * Формы значения:
     *   1 (по умолчанию)        — при срабатывании ЛЮБОГО правила;
     *   'always'                — при каждом запросе, где правила
     *                             выполнялись, даже если ни одно не совпало;
     *   0 / ''                  — не писать;
     *   ['rule_a', 'rule_b']    — только при срабатывании ЭТИХ правил;
     *   'rule_a,rule_b'         — то же строкой через запятую или пробел.
     *
     * Список имён — точечный режим: одно правило под разбор, остальные не
     * засоряют журнал. Пример:
     *
     *   'custom_rules_log_props' => ['ref_google_fake'],
     *
     * ⚠️ Одиночное имя БЕЗ запятой ('ref_google_fake') не поддерживается:
     * его нельзя отличить от флага '1', и опечатка молча выключила бы
     * запись. Для одного правила пишите список: ['ref_google_fake'].
     *
     * ⚠️ 'always' пишет запись на КАЖДЫЙ запрос к сайту, где правила
     * выполнялись: при живом трафике это миллионы строк по ~0.5 КБ за
     * месяц. Включайте только на время разбора, потом возвращайте 1.
     *
     * Данные ложатся в колонку data (JSON), рядом с событием CUSTOM_<ИМЯ>.
     * Пустые значения и то, что уже есть в отдельных колонках (ip, страна,
     * user_agent, url, referrer), из дампа вырезаются.
     */
    'custom_rules_log_props' => 1,

    // -----------------------------------------------------------------
    //  Логирование
    // -----------------------------------------------------------------

    'logger_enabled' => 1,
    'logger_db_ttl' => 30,                       // 0 = не удалять
    'logger_log_geoblock' => 1,
    'logger_log_fakebot' => 1,
    'logger_log_whitelist' => 1,
    'logger_log_blacklist' => 1,
    'logger_log_info' => 0,
    'logger_skip_static' => 1,
    'logger_static_ext' => 'css,js,map,jpg,jpeg,png,gif,webp,svg,ico,woff,woff2,ttf,eot,mp4,webm,avi,mov,mp3,wav,pdf,txt,xml,zip,rar,7z',
    /**
     * Файлы журналов WebGuard: их чистит webguard/clean --all-logs,
     * а webguard/log читает их по флагу --from-config (или автоматически,
     * когда пути в командной строке не заданы).
     *
     * Формат определяется сам: PHP-лог Yii и access-лог nginx различаются
     * по первой содержательной строке, указывать тип не нужно.
     *
     * Пути к файлам пакету не известны: PHP-лог пишет yii\log\FileTarget
     * приложения, nginx-лог создаёт сам nginx. Поэтому список задаётся здесь,
     * и в него нужно вписать то, что реально настроено у вас.
     *
     * Команда ОЧИЩАЕТ СОДЕРЖИМОЕ (файл остаётся на месте) и печатает объём
     * до и после. Несуществующие пути пропускаются без ошибки.
     *
     * Пример:
     *   'logger_files' => [
     *       '@frontend/runtime/logs/webguard-php.log',
     *       '@frontend/runtime/logs/webguard-nginx.log',
     *   ],
     */
    'logger_files' => [],

    // -----------------------------------------------------------------
    //  Синхронизация с nginx
    // -----------------------------------------------------------------

    'geoblock_sync_server' => 0,
    /**
     * @var string Путь к конфигу уровня server{} (set/if/rewrite).
     * НЕ кладите его в /etc/nginx/conf.d: nginx подключает этот каталог
     * внутрь http{}, где директивы set/if/rewrite запрещены — `nginx -t`
     * завершится ошибкой «"set" directive is not allowed here».
     * Подключение — в «Дополнительные директивы nginx» Plesk (server{})
     * или через include внутри блока server{} (см. webguard/sync-nginx --snippet).
     */
    'geoblock_sync_conf_path' => '/etc/nginx/webguard/webguard-blocked.auto.conf',
    /**
     * @var string Путь к maps-конфигу уровня http{} (map/geo/log_format).
     * Его, наоборот, удобно держать в /etc/nginx/conf.d — этот каталог
     * целиком подключается в http{}.
     */
    'geoblock_sync_maps_path' => '/etc/nginx/conf.d/webguard-maps.auto.conf',
    /**
     * @var string Команда проверки синтаксиса nginx. `sudo` из web-запроса недопустим:
     * синхронизация выполняется только из CLI (yii webguard/sync-nginx), поэтому
     * команда задаётся без sudo, а права выдаются через sudoers-правило.
     */
    'geoblock_sync_test_cmd' => 'nginx -t',
    'geoblock_sync_reload_cmd' => 'nginx -s reload',
    'geoblock_sync_bypass' => 1,
    'geoblock_sync_bots' => 1,
    'geoblock_sync_block_page' => 1,
    'geoblock_sync_log_blocks' => 1,
    'geoblock_sync_log_path' => '/var/log/nginx/webguard-block.log',
    'geoblock_sync_log_skip_static' => 1,
    'geoblock_sync_show_hint' => 1,

    /**
     * @var string Переменная nginx с кодом страны (в Joomla-плагине была захардкожена
     * как $geoip2_data_country_code). Меняется под конкретную сборку: geoip2, geoip_country и т.п.
     */
    'geoip_var' => '$geoip2_data_country_code',

    /**
     * @var string Каталог, в который кладётся статическая страница блокировки.
     *
     * Пусто (по умолчанию) — рядом с conf-файлом, то есть
     * dirname(geoblock_sync_conf_path). Иначе — ровно указанный каталог,
     * без добавления каких-либо сегментов: файл будет <webroot>/webguard-blocked.html.
     *
     * Отдаётся страница в любом случае: в сгенерированном конфиге есть
     * `location = <uri> { root <каталог>; }`, поэтому root сайта на это не
     * влияет и задавать ключ НЕ обязательно.
     *
     * ⚠️ Алиас @webroot здесь НАМЕРЕННО не используется: его ставит только
     * yii\web\Application, поэтому в CLI он пуст. Если бы путь зависел от него,
     * админка (web) и cron (CLI) писали бы файл в разные места — именно это
     * и было причиной 404 на странице блокировки.
     */
    'webroot' => '',

    // -----------------------------------------------------------------
    //  Исключения (заменяет isAdmin() из Joomla)
    // -----------------------------------------------------------------

    /**
     * @var string[] Префиксы pathInfo, которые guard не проверяет.
     * ВАЖНО: на EVENT_BEFORE_REQUEST маршрут ещё не разрешён, поэтому
     * исключения задаются по pathInfo, а не по route.
     */
    'except' => [
        '/admin',
        '/gii',
        '/debug',
    ],
];
