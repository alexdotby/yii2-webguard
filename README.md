# acme/yii2-webguard

Комплексная защита Yii2-приложения: гео-блокировка, белый список
(UTM / click-id / IP / Referrer / URL), чёрный список, обнаружение поддельных
поисковых роботов, Яндекс SmartCaptcha и генерация правил для nginx.

Расширение — порт Joomla-плагина `plg_system_advanced_webguard` (Joomla 2.5).
Порядок проверок, семантика масок и логика обхода блокировок сохранены 1:1;
переработана только реализация (DI, типизация, штатные механизмы Yii2).

---

## 1. Установка

```bash
composer require acme/yii2-webguard
```

Миграции:

```bash
yii migrate --migrationPath=@vendor/acme/yii2-webguard/src/migrations
```

Создаются две таблицы:

| Таблица | Назначение |
|---|---|
| `webguard_log` | журнал событий безопасности |
| `webguard_setting` | оверрайды настроек из админки |

Самописная таблица кэша из Joomla-версии (`#__advanced_webguard_cache`)
не нужна — её роль выполняет `Yii::$app->cache`.

---

## 2. Подключение

```php
// config/web.php
$webguard = require __DIR__ . '/../../vendor/acme/yii2-webguard/config/webguard.php';

return [
    'bootstrap' => ['webguard'],

    'components' => [
        'webguard' => [
            'class' => \acme\webguard\Webguard::class,
            'enabled' => true,
            'dryRun' => true,          // первый шаг выкатки: только логирование
        ],

        // Обязательно за прокси: иначе IP и заголовок страны подделываются.
        'request' => [
            'trustedHosts' => ['10.0.0.0/8', '192.168.0.0/16'],
            'ipHeaders' => ['X-Forwarded-For'],
        ],
    ],

    'modules' => [
        'webguard' => [
            'class' => \acme\webguard\Module\WebguardAdminModule::class,
            'allowedRoles' => ['admin'],
        ],
    ],

    'params' => ['webguard' => $webguard],
];
```

Консольное приложение — та же конфигурация (нужна для команд ниже).

Сервисы (`Settings`, `Logger`, `Blocker`, guard'ы, генератор nginx)
регистрируются как singleton'ы автоматически в `Webguard::bootstrap()`.
Если сервис уже определён приложением, он не переопределяется — можно
точечно подменять реализации через `container.definitions`.

---

## 3. Порядок проверок

Порядок критичен: он отличает URL-блокировку от белого списка IP.

| # | Проверка | Действие |
|---|---|---|
| 1 | кука `_bypass` | пропуск (не зависит от `whitelist_enabled`) |
| 2 | токен SmartCaptcha | верификация → кука `_bypass` → очистка URL |
| 3 | URL-чёрный список | block / капча (URL из белого списка — исключение) |
| 4 | белый список: UTM → IP → Referrer → URL | пропуск |
| 5 | IP-чёрный список | жёсткий блок, без капчи |
| 6 | гео-блокировка | block / капча; поисковые боты пропускаются |
| 7 | поддельные роботы | DNS → WHOIS → block / капча |

Точка входа — `Application::EVENT_BEFORE_REQUEST`: маршрут ещё не разрешён,
поэтому исключения задаются **по pathInfo** (`except` в конфиге), а не по route.

---

## 4. Выкатка

1. `dryRun => true`, все правила выключены — убедиться, что guard не мешает.
2. Включить список IP/URL и `logger_*` — собрать статистику блокировок.
3. Выключить `dryRun`, включить гео-блокировку и `botdetect`.
4. Включить `geoblock_sync_server` и применить конфиги nginx (см. ниже).

---

## 5. nginx

```bash
# Записать конфиги, проверить синтаксис и перезагрузить nginx
yii webguard/sync-nginx

# Только запись файлов (без exec)
yii webguard/sync-nginx --files-only

# Посмотреть, что будет сгенерировано
yii webguard/sync-nginx --dry-run

# Директивы include для Plesk
yii webguard/sync-nginx --snippet
```

Генерируются три файла:

| Файл | Уровень вставки |
|---|---|
| `geoblock_sync_maps_path` | `http{}` — `map`, `geo`, `log_format` |
| `geoblock_sync_conf_path` | `location{}` — `set`, `if`, `rewrite` |
| `webguard-blocked.html` | статика — отдаётся `rewrite ... break` |

`include`-директивы добавляются в nginx один раз (их печатает `--snippet`):

```nginx
# в http{}
include /etc/nginx/conf.d/webguard-maps.*.conf;

# в дополнительные директивы Plesk (location{})
include /etc/nginx/conf.d/webguard-blocked.*.conf;
```

Права:

```bash
chown root:www-data /etc/nginx/conf.d/webguard-maps.auto.conf
chmod 664 /etc/nginx/conf.d/webguard-maps.auto.conf
chown root:www-data /etc/nginx/conf.d/webguard-blocked.auto.conf
chmod 664 /etc/nginx/conf.d/webguard-blocked.auto.conf
```

### Почему reload не делается из админки

В Joomla-плагине `exec('sudo nginx -t')` и `shell_exec('whois ...')`
вызывались прямо из web-запроса. Здесь reload доступен **только из CLI**;
если нужно автоматически — cron:

```
*/5 * * * * cd /var/www/site && yii webguard/sync-nginx >/dev/null 2>&1
```

Если всё же нужен reload из web, выдайте sudoers-правило на конкретную
команду без shell — но лучше этого не делать.

---

## 6. Обслуживание

```bash
yii webguard/clean                 # журнал + кэши
yii webguard/clean --logs-only
yii webguard/clean --cache-only
yii webguard/flush-bot-cache       # сбросить кэш проверок ботов
```

В Joomla-версии очистка выполнялась вероятностно (`mt_rand(1, 100) === 1`)
прямо в запросе пользователя. Здесь это консольная команда в cron.

---

## 7. Структура

```
yii2-webguard/
├─ composer.json
├─ config/webguard.php              # ВСЕ дефолты — единый источник правды
└─ src/
   ├─ Webguard.php                  # bootstrap + конвейер проверок (аналог плагина)
   ├─ Contract/GuardInterface.php
   ├─ Dto/RequestContext.php        # readonly-контекст вместо массива $_SERVER
   ├─ Factory/ContextFactory.php
   ├─ Guard/
   │  ├─ BaseGuard.php              # blockOrCaptcha()
   │  ├─ WhitelistGuard.php         # BYPASS-кука, UTM, IP, Referrer, URL
   │  ├─ BlacklistGuard.php         # IP и URL
   │  ├─ GeoblockGuard.php          # страны + пресеты
   │  └─ BotdetectGuard.php         # фейк-боты
   ├─ Service/
   │  ├─ Settings.php               # дефолты + оверрайды БД + кэш
   │  ├─ Logger.php                 # журнал событий
   │  ├─ Blocker.php                # страница блокировки → response
   │  ├─ BypassCookie.php           # кука _bypass
   │  ├─ CaptchaService.php         # Яндекс SmartCaptcha
   │  ├─ BotCache.php               # кэш проверок ботов
   │  ├─ BotVerifier.php            # DNS/WHOIS
   │  └─ Nginx/
   │     ├─ NginxConfigBuilder.php  # чистые функции → строки конфига
   │     └─ NginxSync.php           # запись файлов + nginx -t + reload
   ├─ Support/                      # бывший AdvancedWebGuardUtils
   │  ├─ Csv.php, Ip.php, UrlMatcher.php, DomainMatcher.php
   │  ├─ BotMatcher.php, BlockHtml.php, Tracking.php
   ├─ Model/WebguardLog.php, Model/SettingsForm.php
   ├─ Console/SyncNginxController.php, Console/CleanController.php
   ├─ Module/                       # админка: настройки, журнал, sync
   ├─ migrations/
   └─ messages/{ru-RU,en-US}/webguard.php
```

### Контракт guard'а

`GuardInterface::check()` возвращает `bool`, и это не косметика:

| Возврат | Смысл |
|---|---|
| не возвращает (`Blocker` → `never`) | запрос прерван блокировкой |
| `true` | запрос разрешён, конвейер останавливается (белый список) |
| `false` | проверка пройдена, идём к следующей |

Возврат `void` был бы неверен: правило белого списка — это не «ничего не
произошло», а решение пропустить запрос.

### Регистрация сервисов

`Yii::$container->get()` создаёт **новый** экземпляр на каждый вызов, если
класс не зарегистрирован как singleton. Поэтому `Webguard::bootstrap()`
регистрирует все сервисы через `setSingleton()`. Без этого `Logger`,
сконфигурированный в `guard()`, был бы не тем объектом, который пишут
guard'ы и `Blocker` — события уходили бы без IP и URL.

---

## 8. Тесты

```bash
composer install
vendor/bin/phpunit --configuration tests/phpunit.xml
```

Без composer (проверка на голом PHP):

```bash
php tests/manual/run-tests.php        # 28 юнит-тестов (шима PHPUnit достаточно)
php tests/manual/smoke-priority.php   # 12 проверок приоритетов конвейера
php tests/manual/smoke-nginx.php      # 33 проверки генератора nginx
python tests/manual/check-imports.py  # ищет забытые use (fatal error в рантайме)
```

Отдельно покрыты:

* CIDR IPv4/IPv6, включая `/25`, несовпадение семейств и битый ввод;
* маски URL — вхождение против заякоренного wildcard (семантика совпадает
  с генератором nginx, иначе PHP и nginx блокировали бы разное);
* приоритеты в сгенерированном конфиге: URL-blacklist **после** IP-whitelist,
  self-exclusion **после** фиксации `log_block`;
* приоритеты в самом конвейере: URL из белого списка снимает URL-блокировку,
  URL-чёрный список блокирует даже белый IP, кука `_bypass` пропускает всё,
  UTM и Referrer ставят куку, IP-правило — нет, гео пропускает роботов.

---

## 9. Что изменилось относительно Joomla-плагина

| Joomla 2.5 | Yii2 |
|---|---|
| `onAfterInitialise()` | `BootstrapInterface` → `EVENT_BEFORE_REQUEST` |
| `JRegistry $params` | `Settings` (дефолты + БД + `TagDependency`) |
| массив `$ctx` из `$_SERVER` | readonly `RequestContext` + `ContextFactory` |
| `JFactory::getApplication()->isAdmin()` | `except` по pathInfo + `isConsoleRequest` |
| колбэки + `echo` + `jexit()` | `Blocker` → `Yii::$app->response` + `Yii::$app->end()` |
| `#__advanced_webguard_cache` | `Yii::$app->cache` + `TagDependency` |
| `insertObject()` в лог | AR-модель `WebguardLog` |
| `mt_rand(1,100)`-очистка | команда `yii webguard/clean` в cron |
| `file_get_contents` + `stream_context` | `yii\httpclient\Client` |
| `exec('sudo nginx -t')` из web | `symfony/process` из CLI |
| `shell_exec('whois ...')` | `Process` с таймаутом |
| XML `<config><fields>` | `SettingsForm` с `rules()` |
| `onExtensionAfterSave` + `params_hash` | `Settings::EVENT_AFTER_SAVE` |
| `.ini` языковые файлы | `Yii::t('webguard', ...)` |
| `JPATH_SITE` | `Yii::getAlias('@webroot')` |

Не перенесён мёртвый код: `Blacklist::check()`, `buildBlockResponsePayload()`,
сравнение `params_hash`, а также расхождения дефолтов XML ↔ код —
теперь дефолт объявлен один раз в `config/webguard.php`.

---

## 10. Подводные камни

1. **Заголовок страны подделываемый.** Guard читает `X-Geoip-Country-Code`,
   который должен ставить **только** ваш nginx. Если приложение доступно
   напрямую, geoblock обходится одним curl-заголовком.
2. **`Request::$trustedHosts` обязателен** за прокси — иначе `getUserIP()`
   вернёт подделанный `X-Forwarded-For`.
3. **`Yii::$app->end()` внутри `EVENT_BEFORE_REQUEST`** корректен: response
   отправляется один раз. Не вызывайте `$response->send()` перед `end()`.
4. **Исключения — по pathInfo**, не по route: на этом событии маршрут не разрешён.
5. **DNS/WHOIS медленные.** Reverse DNS может занять до 5 с, WHOIS — внешний
   процесс. Держите `negative cache` включённым; под нагрузкой вынесите
   `botdetect` в отдельный слой (nginx делает это дешевле).
6. **Персональные данные.** Журнал хранит IP/UA/Referer — задайте
   `logger_db_ttl` и анонимизируйте выгрузки.
7. **Порядок проверок менять нельзя** без пересмотра приоритетов в
   `NginxConfigBuilder::bypassLogic()` — иначе nginx и PHP разойдутся.
8. **`geoip_var` настраивается.** В плагине переменная была захардкожена
   (`$geoip2_data_country_code`); здесь она задаётся настройкой под вашу
   сборку nginx.

---

## Лицензия

GPL-3.0-or-later — как у исходного Joomla-плагина.
