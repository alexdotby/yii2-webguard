# alexdotby/yii2-webguard

Комплексная защита Yii2-приложения: гео-блокировка, белый список
(UTM / click-id / IP / Referrer / URL), чёрный список, обнаружение поддельных
поисковых роботов, Яндекс SmartCaptcha и генерация правил для nginx.

Расширение — порт Joomla-плагина `plg_system_advanced_webguard` (Joomla 2.5).
Порядок проверок, семантика масок и логика обхода блокировок сохранены 1:1;
переработана только реализация (DI, штатные механизмы Yii2).

**Целевая платформа: PHP 7.1.33.** Код намеренно не использует конструкции
PHP 7.2+ и 8.x — см. раздел «Совместимость с PHP 7.1».

---

## 1. Требования

| Компонент | Версия | Почему именно она |
|---|---|---|
| PHP | **7.1.33** | целевая платформа |
| yiisoft/yii2 | `^2.0.13` | проверено на 2.0.13, 2.0.18 и 2.0.49.4; 2.0.51+ требует 7.3, 2.0.55 — 7.4 |
| yiisoft/yii2-httpclient | `^2.0.6` | нужны только Client/Request/Response; 2.0.17 требует PHP 7.4 |
| symfony/process | `^3.4 \|\| ^4.0 \|\| ^5.0 \|\| ^6.0 \|\| ^7.0` | массивы аргументов поддержаны с 3.4 |
| phpunit/phpunit | `^7.5.20` (dev) | 8.x требует 7.2 |

**Почему `^2.0.13`, а не `~2.0.49.4`.** Constraint выбран по результатам
диагностики исходников, а не «на глаз». Все API, которые использует пакет
(`Request::$ipHeaders`, `Request::$trustedHosts`, `Container::setSingleton`,
`TagDependency::invalidate`, `Migration::createTable`, `getModule/setModule`,
`Yii::$app->getCache()` и остальные), присутствуют уже в 2.0.13. Единственное
расхождение — `yii\web\Cookie::$sameSite`, появившийся только в **2.0.21**
(CHANGELOG: Enh #17353, затем #18006 и #18535). Поэтому `BypassCookie` не
обращается к `Cookie::SAME_SITE_LAX` в объявлении свойства, а проверяет
поддержку в рантайме и при необходимости формирует `Set-Cookie` вручную —
как это делал исходный Joomla-плагин.

**Почему `^2.0.6` у httpclient.** Ограничение держится намеренно низким,
чтобы пакет ставился на проекты с уже зафиксированной старой версией.
Раньше здесь стояло `^2.0.16` — из-за бага #240 в `Response::getIsOk()`:
до 2.0.16 метод был реализован как `strncmp('20', $statusCode, 2)` и считал
успешными только 200–209, а 201/202/204 — ошибкой. Теперь `CaptchaService`
не использует `isOk`, а проверяет диапазон 2xx сам (`isSuccessfulResponse()`),
поэтому требование к версии снято. Версии 2.0.0–2.0.5 отсечены: в них ещё
не было каталога `src/` (переезд произошёл в 2.0.6).

**Почему у symfony/process такой широкий диапазон.** Пакет передаёт команду
массивом аргументов (`new Process(['whois', $ip])`) — это безопаснее, чем
строка с шеллом. Такой вызов поддержан во всех ветках начиная с 3.4:
в 3.4–6.x конструктор принимает строку **или** массив, в 7.x массив стал
единственным вариантом. Поэтому пересекающиеся ветки перечислены явно,
а старое `^4.4.44` снято — оно ломало установку на проектах с `^3.4`.
Минимум 3.4 (а не 3.0) взят потому, что ветка 3.4 — LTS и требует
PHP `^5.5.9|>=7.0.8`, покрывая целевую 7.1.

Проверено на реальных зависимостях:

| Версия | Проверка |
|---|---|
| yii2 2.0.18 | полный прогон: автозагрузка, cookie, bootstrap, i18n, миграции на sqlite |
| yii2 2.0.49.4 | статическая сверка API по исходникам |
| yii2 2.0.13 | статическая сверка API по исходникам |
| httpclient 2.0.10 | установка при зафиксированной версии (issue «partial update») |
| httpclient 2.0.6 | минимальная версия с каталогом `src/` |
| symfony/process 3.4.47 | **запуск кода пакета**: массив аргументов, таймаут, коды возврата |
| symfony/process 4.4.44 | запуск кода пакета |
| symfony/process 5.x/6.x/7.x | сверка API по исходникам |

Если сайт уже на 2.0.49.x — можно оставить `^2.0.13`, ограничение не мешает.
Если нужна жёсткая привязка, укажите `^2.0.49` явно: пакет работает и так, и так.

---

## 2. Установка

Версия пакета — **1.0.0** (совпадает с версией исходного Joomla-плагина).

### Если пакет опубликован на Packagist

```bash
composer require alexdotby/yii2-webguard:^1.0
```

### Если пакет ставится из git (без Packagist)

Добавьте VCS-репозиторий и запросите стабильную версию — для этого в
репозитории должен быть тег (например `v1.0.0`):

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/alexdotby/yii2-webguard.git"
        }
    ],
    "require": {
        "alexdotby/yii2-webguard": "^1.0"
    }
}
```

```bash
git tag v1.0.0 && git push origin v1.0.0
composer require alexdotby/yii2-webguard:^1.0
```

Без тега Composer возьмёт ветку `dev-master`, и для неё потребуется
`"minimum-stability": "dev"` — для рабочего сайта это нежелательно.

При локальной разработке удобен `path`-репозиторий:

```json
{
    "repositories": [
        { "type": "path", "url": "../yii2-webguard", "options": { "symlink": true } }
    ]
}
```

Миграции:

```bash
yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
```

Создаются две таблицы:

| Таблица | Назначение |
|---|---|
| `webguard_log` | журнал событий безопасности |
| `webguard_setting` | оверрайды настроек из админки |

Самописная таблица кэша из Joomla-версии (`#__advanced_webguard_cache`)
не нужна — её роль выполняет `Yii::$app->cache`.

### Про `config.platform.php`

В пакете этот параметр **намеренно отсутствует**: Composer читает
`config.platform` только из корневого `composer.json` проекта, поэтому
в пакете он ни на что не влияет. Если ваш сайт работает на PHP 7.1,
а локально стоит более новый интерпретатор, задайте платформу
в корневом `composer.json` **сайта**:

```json
{
    "config": {
        "platform": { "php": "7.1.33" }
    }
}
```

---

## 3. Подключение

```php
// config/web.php
$webguard = require __DIR__ . '/../../vendor/alexdotby/yii2-webguard/config/webguard.php';

return [
    'bootstrap' => ['log', 'webguard'],   // 'webguard' ОБЯЗАТЕЛЬНО в bootstrap

    'components' => [
        'webguard' => [
            'class' => \alexdotby\webguard\Webguard::class,
            'enabled' => true,
            'dryRun' => true,          // первый шаг выкатки: только логирование
        ],

        // Обязательно за прокси: иначе IP и заголовок страны подделываются.
        'request' => [
            'trustedHosts' => ['127.0.0.1', '::1', '10.0.0.0/8', '192.168.0.0/16'],
            'ipHeaders' => ['X-Forwarded-For'],
        ],
    ],

    'modules' => [
        'webguard' => [
            'class' => \alexdotby\webguard\Module\WebguardAdminModule::class,
            'allowedRoles' => ['admin'],
        ],
    ],

    'params' => ['webguard' => $webguard],
];
```

Три вещи, без которых подключение не работает — проверены на живом
приложении (yii2 2.0.18 + PHP 7.1, запросы через реальный HTTP):

**1. `'webguard'` в `bootstrap`.** Без этого `Webguard::bootstrap()` не
вызывается: сервисы не регистрируются, `EVENT_BEFORE_REQUEST` не
подписывается — guard молча ничего не делает. `bootstrap` ищет сначала
**компонент** (`has()`), и только потом модуль, поэтому компонент
`components['webguard']` обязателен: при наличии только модуля
`bootstrap => ['webguard']` найдёт `yii\base\Module`, который не реализует
`BootstrapInterface`, и `bootstrap()` не выполнится.

**2. `trustedHosts` за прокси.** Проверено экспериментально
(`Request::filterHeaders()` в yii 2.0.18):

| `trustedHosts` | `getUserIP()` при `X-Forwarded-For: 203.0.113.5` |
|---|---|
| пусто (по умолчанию) | `127.0.0.1` — **IP прокси для всех посетителей** |
| `['127.0.0.1', '::1']` | `203.0.113.5` — реальный клиент |
| `['10.0.0.0/8']` (чужой диапазон) | `127.0.0.1` — заголовок вырезан |

Yii по умолчанию **не доверяет** ни одному заголовку из `secureHeaders` и
удаляет его, если IP прокси не попал в `trustedHosts`. Последствие: чёрный
и белый списки по IP работают по адресу прокси — то есть блокировка
затронет **всех** посетителей сразу либо никого. Указывайте реальные адреса
вашего nginx/балансировщика.

**3. `except` для админки.** Исключения сравниваются с `pathInfo` (на
`EVENT_BEFORE_REQUEST` маршрут ещё не разрешён), поэтому пишите префикс
URL, а не route:

```php
'params' => ['webguard' => array_merge($webguard, [
    'except' => ['/webguard', '/admin', '/gii', '/debug', '/site/error'],
])],
```

Проверено: при включённом гео-блокировании и стране посетителя в списке
страница `/webguard` отдавала **страницу блокировки**. Администратор из
заблокированной страны не смог бы открыть настройки и выключить блокировку.
С `except => ['/webguard']` настройки открываются.

⚠️ **Конфликт с правилом `<alias:\w+>`.** Если в `urlManager` есть
catch-all правило вида

```php
'<alias:\w+>' => 'site/<alias>',
```

оно перехватывает `/webguard` (проверено: запрос уходил в
`site/webguard`). Правило для админки должно стоять **выше**:

```php
'rules' => [
    'webguard'          => 'webguard/settings/index',
    'webguard/<action:\w+>' => 'webguard/settings/<action>',
    '<alias:\w+>'       => 'site/<alias>',   // после webguard!
],
```

Сервисы (`Settings`, `Logger`, `Blocker`, guard'ы, генератор nginx)
регистрируются как singleton'ы автоматически в `Webguard::bootstrap()`.
Если сервис уже определён приложением, он не переопределяется — можно
точечно подменять реализации через `container.definitions`.

**Порядок выкатки.** Начинайте с `dryRun => true`: guard выполнит все
проверки и запишет в журнал, что *было бы* заблокировано, не прерывая
запросы. Убедившись по логу, что ложных срабатываний нет, переключите
`dryRun => false`.

⚠️ **Выполните миграции до включения guard.** Таблица `webguard_log`
нужна журналу; без неё блокировка раньше отдавала 500 вместо страницы
блокировки (исправлено в `Logger::event()` — запись в журнал теперь не
может сломать ответ, но журнал без таблицы не ведётся):

```bash
php yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
php yii webguard/doctor
```

---

## 4. Порядок проверок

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

## 5. Выкатка

1. `dryRun => true`, все правила выключены — убедиться, что guard не мешает.
2. Включить список IP/URL и `logger_*` — собрать статистику блокировок.
3. Выключить `dryRun`, включить гео-блокировку и `botdetect`.
4. Включить `geoblock_sync_server` и применить конфиги nginx (см. ниже).

### Где хранить настройки, чтобы их не затирало обновление

**Никогда не правьте файлы внутри `vendor/`.** Composer при `update`
распаковывает пакет заново и затирает любые изменения — это штатное
поведение, а не сбой. Проверено экспериментально:

```
1. Правка в vendor/.../config/webguard.php   -> block_http_status = 451
2. composer reinstall alexdotby/yii2-webguard
3. правка в vendor сохранилась:       False   <-- затёрта
   правка в params-local.php сохранилась: True
```

Настройки задаются **снаружи** пакета — в `params`, который собирается из
файлов приложения. Источники сливаются: база пакета (67 ключей) +
ваши переопределения, поэтому достаточно указать **только то, что меняете**:

```php
// common/config/params-local.php   (или console/config/params-local.php)
return [
    'webguard' => [
        'geoblock_enabled'   => 1,
        'geoblock_mode'      => 'whitelist',
        'geoblock_preset'    => 'cis',
        'captcha_enabled'    => 1,
        'captcha_server_key' => 'ysc1_...',
        'captcha_client_key' => 'ysc1_...',
        'except'             => ['/webguard', '/admin', '/gii', '/debug'],
    ],
];
```

Остальные 60+ настроек подхватятся из `config/webguard.php` пакета —
их переписывать не нужно.

> **Почему `*-local.php`.** В шаблоне yii2-app-advanced эти файлы
> перечислены в `.gitignore` (`frontend/config/.gitignore`,
> `common/config/.gitignore`, `console/config/.gitignore`), поэтому они не
> попадают в git и не откатываются при деплое. Подходят и обычные
> `params.php`, если репозиторий приватный, — важно лишь, чтобы файл был
> **вне `vendor/`**.

**Три уровня настройки, по возрастанию приоритета:**

| Где | Когда использовать | Переживает `composer update` |
|---|---|---|
| `vendor/.../config/webguard.php` | никогда (только чтение) | ❌ затирается |
| `params['webguard']` в приложении | значения по умолчанию для проекта | ✅ да |
| таблица `webguard_setting` (админка) | разовые правки без деплоя | ✅ да (это БД) |

Приоритет в рантайме: `params` → оверрайды из БД поверх него. То есть
значение, сохранённое в админке, важнее значения в `params-local.php`.

⚠️ **Частичный набор в `params` безопасен** — источники сливаются. Ранее
`params['webguard']` *замещал* базу целиком, и одна строка вида
`['geoblock_enabled' => 1]` обнуляла все остальные настройки: оставался
1 ключ вместо 67, пропадали `block_page_template`, `botdetect_known_bots`,
`geoblock_countries`. Исправлено; поведение проверено на всех формах
переопределений (скаляр, строка, массив, пресет, несколько сразу).

Неизвестные ключи (опечатки) игнорируются с записью в `Yii::warning`
по каналу `webguard` — они не создают мёртвых настроек.

### Как проверить, что params подхватываются

**Основной способ — `yii webguard/doctor`.** Раздел «4. Настройки»
показывает всё сразу:

```
4. Настройки
   [ok]   params['webguard'] задан: ключей 2
     переопределяют дефолты: 2 ключ(ей)
       geoblock_enabled = 1
       block_http_status = 451
   [ok]   итоговых ключей настроек: 67
   [ok]   block_http_status = 451        <- применено
   [ok]   geoblock_enabled = true        <- применено
     в webguard_setting нет оверрайдов — действуют params и дефолты
```

Если `params` не подхватились, вы увидите:

```
   [!!]   params['webguard'] НЕ задан — работают только дефолты пакета
     Ваши переопределения не применяются.
```

**Счётчик ключей сам по себе ничего не доказывает:** 67 ключей получаются
и без `params` (это дефолты пакета). Смотрите именно на строку
`params['webguard'] задан` и на список переопределённых ключей.

#### Почему params «не действуют», хотя файл заполнен

**Причина №1 — оверрайд в БД.** `Settings::all()` накладывает строки
таблицы `webguard_setting` **поверх** `params`, поэтому значение,
сохранённое в админке, перебивает `params-local.php`. Проверено на живой
БД: `params` = 451, в таблице `418` → `Settings` отдаёт **418**. `doctor`
предупреждает об этом явно:

```
     ВНИМАНИЕ: в БД 1 оверрайд(ов) — они ПЕРЕБИВАЮТ params:
       block_http_status = 418
```

Удалить оверрайд: в админке (сохранить значение из `params`) либо
напрямую `DELETE FROM webguard_setting WHERE \`key\` = 'block_http_status';`,
затем `yii webguard/flush-bot-cache`.

**Причина №2 — кэш.** Оверрайды кэшируются. Ключ кэша включает отпечаток
`defaults` (то есть и `params`), поэтому после правки `params` значение
применяется сразу. Но если запись осталась от версии **до 1.0.1** (ключ был
константой с бесконечным TTL), кэш надо сбросить:

```bash
yii webguard/clean --cache-only
```

⚠️ **Только `clean`, не `flush-bot-cache`.** `flush-bot-cache` сбрасывает
лишь кэш проверок ботов и настройки **не** трогает — проверено:

| Команда | Сбрасывает кэш настроек |
|---|---|
| `yii webguard/clean --cache-only` | ✅ да |
| `yii webguard/clean` | ✅ да |
| `yii webguard/flush-bot-cache` | ❌ нет, только кэш ботов |

`doctor` покажет, если найдена старая запись:

```
     найдена запись под старым ключом кэша (до 1.0.1): ...
     она больше не читается, но почистите кэш, чтобы не путала:
       yii webguard/clean --cache-only
```

#### Диагностика «Синхронизация выключена» в `sync-nginx`

Сообщение `Синхронизация выключена (geoblock_sync_server = 0)` печатается,
когда `NginxSync::sync()` вернул `executed = false`, а это бывает при
`geoblock_sync_server = 0` **в действующих настройках**. Важно: значение
читается через `Settings`, то есть с учётом оверрайдов БД и кэша — поэтому
оно может расходиться с `params`. Реальный случай: в `params` стояло `1`,
а команда сообщала о выключенной синхронизации, потому что в кэше лежала
запись `{'geoblock_sync_server':'0'}` от прежних настроек.

Раздел «7. Синхронизация nginx» в `doctor` показывает и флаг, и пути:

```
7. Синхронизация nginx
   [ok]   geoblock_sync_server = true
   [!!]   maps: /etc/nginx/conf.d/webguard-maps.auto.conf — каталог не доступен на запись
   [!!]   location: /etc/nginx/conf.d/webguard-blocked.auto.conf — каталог не доступен на запись
   [!!]   block html: /etc/nginx/conf.d/webguard/webguard-blocked.html — каталог не доступен на запись
   [!!]   log: /var/log/nginx/webguard-block.log — каталог не доступен на запись
     exec() для nginx -t/reload: разрешён
```

Проверка прав важна: даже при `geoblock_sync_server = 1` команда отработает,
но файлы не создастся, если каталог недоступен на запись.

**Причина №3 — `params` собран через `array_merge` и ключ затёрт.**
`array_merge` перезаписывает одинаковые ключи, побеждает **последний**
массив. Если `webguard` есть в двух файлах, ранее слитый ключ исчезнет:

```php
$common = ['webguard' => ['geoblock_enabled' => 1]];
$local  = ['webguard' => ['block_http_status' => 451]];

array_merge($common, $local);   // ['webguard' => ['block_http_status' => 451]]
                                //   geoblock_enabled ПОТЕРЯН — вложенные
                                //   массивы НЕ сливаются, ключ заменён целиком
```

Проверить фактические `params` без пакета:

```bash
# console
php -r 'require "vendor/autoload.php"; require "vendor/yiisoft/yii2/Yii.php"; \
  $c = require "console/config/main.php"; \
  var_dump(isset($c["params"]["webguard"]), array_keys((array)($c["params"]["webguard"] ?? [])));'
```

**Причина №4 — файл не подключён.** Проверьте, что нужный `params-local.php`
реально читается в точке входа (`frontend/web/index.php`,
`console/config/main.php`) — в шаблоне advanced они подключаются через
`ArrayHelper::merge(...)` в `web/index.php` и `yii`, а в консольном
`main.php` — через `array_merge(require ...)`. Если вы добавили
`params-local.php`, но не добавили его в этот список, файл не читается.

---

## 6. nginx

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

## 7. Обслуживание

```bash
yii webguard/clean                 # журнал + кэши
yii webguard/clean --logs-only
yii webguard/clean --cache-only
yii webguard/flush-bot-cache       # сбросить кэш проверок ботов
```

В Joomla-версии очистка выполнялась вероятностно (`mt_rand(1, 100) === 1`)
прямо в запросе пользователя. Здесь это консольная команда в cron.

### Консольные команды и config/console.php

Команды `webguard/clean` и `webguard/sync-nginx` — это контроллеры
`alexdotby\webguard\Console\*`, поэтому им нужен модуль с правильным
`controllerNamespace`. В web-приложении под идентификатором `webguard`
живёт **другой** модуль — админка `WebguardAdminModule`, и держать оба
в одном общем конфиге нельзя: web-конфиг подхватил бы консольный модуль
и наоборот.

Минимальное подключение — две строки в `console/config/main.php`:

```php
return [
    'id' => 'app-console',
    // ...
    'bootstrap' => ['log', 'webguard'],          // 1. добавляем bootstrap

    'components' => [
        // ... ваши компоненты ...
        'webguard' => [                           // 2. объявляем компонент
            'class' => '\alexdotby\webguard\Webguard',
        ],
    ],

    'params' => $params,
];
```

**Оба пункта обязательны.** Если объявить только модуль (как иногда делают
для консоли), `bootstrap => ['webguard']` найдёт **модуль**, а не компонент:
`yii\base\Application::bootstrap()` проверяет сначала `has()` (компонент),
и лишь затем `hasModule()`. Модуль `yii\base\Module` не реализует
`BootstrapInterface`, поэтому `Webguard::bootstrap()` не вызывается —
сервисы не регистрируются, и первая же команда падает на пустых настройках.

Модуль с консольным `controllerNamespace` регистрируется автоматически
(см. `Webguard::registerConsoleModule()`), поэтому секция `modules`
**не обязательна**. Если предпочитаете явность — она тоже работает:

```php
'modules' => [
    // В console-конфиге — обычный yii\base\Module с консольным namespace.
    // В web-конфиге под этим же именем — админка (WebguardAdminModule).
    'webguard' => [
        'class' => \yii\base\Module::class,
        'controllerNamespace' => 'alexdotby\\webguard\\Console',
    ],
],
```

⚠️ Не объявляйте в консольном конфиге админ-модуль
(`WebguardAdminModule`): его `controllerNamespace` указывает на веб-контроллеры,
и консольные команды перестанут находиться.

Проверка:

```bash
php yii help | grep webguard
# - webguard/clean
# - webguard/doctor
# - webguard/sync-nginx

php yii webguard/doctor
php yii webguard/clean --cache-only
php yii webguard/sync-nginx --snippet
```

### Если команды не видны: `yii webguard/doctor`

Команда `webguard/doctor` проверяет подключение по шагам и прямо говорит,
что исправить: загрузку классов, алиас пути, наличие компонента и модуля,
`controllerNamespace`, настройки, таблицы БД, кэш и `extensions.php`.

Типичные причины `Unknown command: webguard/clean`:

| Симптом | Причина | Что делать |
|---|---|---|
| `Unknown command: webguard/clean` | класс контроллера не загружается | см. проверку ниже |
| `Unknown command: webguard` | у модуля нет `DefaultController` | это **нормально**, пользуйтесь `webguard/clean` и `webguard/sync-nginx` |
| `Settings::$defaults не заполнен` | нет `components['webguard']` | добавить компонент, см. выше |
| `Invalid path alias: @alexdotby/webguard/Console` | не сработал `yii2-composer` | обновить пакет (алиас ставится сам) или выполнить `composer dump-autoload` |

### «Unknown command»: проверка без Yii

`Unknown command: webguard/clean` означает ровно одно: Yii не может загрузить
класс `alexdotby\webguard\Console\CleanController`. Диагностическая команда
`webguard/doctor` в этом случае **тоже не запустится** — она сама из этого
пакета. Поэтому проверяйте из оболочки:

```bash
# 1. Что реально установлено
composer show alexdotby/yii2-webguard

# 2. Есть ли файлы консольных контроллеров
ls -l vendor/alexdotby/yii2-webguard/src/Console/

# 3. Видит ли автозагрузчик класс (главная проверка)
php -r "require 'vendor/autoload.php'; \
  var_dump(class_exists('alexdotby\webguard\Console\CleanController'));"

# 4. Есть ли маппинг пакета в автозагрузчике
grep -n 'alexdotby' vendor/composer/autoload_psr4.php
```

Если (3) вернуло `false`:

* каталог `src/Console/` отсутствует или пуст → установлена неполная версия;
  обновите пакет (`composer update alexdotby/yii2-webguard`);
* файлы есть, но `grep` (4) ничего не нашёл → выполните `composer dump-autoload`.

Проверено экспериментально на yii2 2.0.18: при отсутствии файла
`src/Console/CleanController.php` команда выдаёт ровно
`Unknown command: webguard/clean`, а при целом файле — выполняется.

⚠️ **Если в проекте нестандартный `basePath` приложения, задайте
`vendorPath` явно.** По умолчанию Yii считает, что vendor лежит в
`basePath/vendor`. В конфиге вида `'basePath' => dirname(__DIR__)`
(каталог `console/`) это дало бы `console/vendor` — неверный путь,
из-за которого не загрузится `vendor/yiisoft/extensions.php` и алиасы
расширений не появятся. В шаблоне yii2-app-advanced это решено в
`common/config/main.php`:

```php
// common/config/main.php
return [
    'vendorPath' => dirname(dirname(__DIR__)) . '/vendor',
    // ...
];
```

Пакет WebGuard регистрирует свой алиас и сам (см.
`Webguard::registerAlias()`), поэтому работает даже там, где
`extensions.php` отсутствует. Но `vendorPath` всё равно стоит указать:
от него зависят и другие расширения.

⚠️ Если объявить консольный модуль в web-конфиге (или наоборот), команды
перестанут находиться: Yii будет искать контроллеры по чужому namespace.

---

## 8. Структура

```
yii2-webguard/
├─ composer.json
├─ config/webguard.php              # ВСЕ дефолты — единый источник правды
└─ src/
   ├─ Webguard.php                  # bootstrap + конвейер проверок (аналог плагина)
   ├─ Contract/GuardInterface.php
   ├─ Dto/RequestContext.php        # иммутабельный контекст вместо массива $_SERVER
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
   └─ messages/{ru-RU,en-US}/alexdotby/webguard.php   # см. i18n ниже
```

### i18n

Категория переводов — `alexdotby/webguard`. `PhpMessageSource` строит путь
как `<basePath>/<lang>/<категория>.php`, поэтому файлы лежат вложенно:
`src/messages/ru-RU/alexdotby/webguard.php`.

Источник регистрируется автоматически в `Webguard::registerTranslations()`
(документация `yii\i18n\I18N::$translations` прямо предусматривает это для
расширений), так что `Yii::t('alexdotby/webguard', ...)` работает сразу.
Если приложение уже настроило эту категорию, она не переопределяется.

Использование в своём коде:

```php
echo Yii::t('alexdotby/webguard', 'Или подтвердите, что вы не робот:');
```

Добавление языка — положить файл `src/messages/<lang>/alexdotby/webguard.php`
с массивом `['оригинал' => 'перевод']`.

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

## 9. Тесты

```bash
composer install
vendor/bin/phpunit --configuration tests/phpunit.xml
```

Без composer (проверка на голом PHP 7.1):

```bash
php tests/manual/run-tests.php        # 28 юнит-тестов (шима PHPUnit достаточно)
php tests/manual/smoke-priority.php   # 12 проверок приоритетов конвейера
php tests/manual/smoke-nginx.php      # 33 проверки генератора nginx
python tests/manual/check-imports.py  # ищет забытые use (fatal error в рантайме)
python tests/manual/check-php71.py    # ловит синтаксис PHP 7.2+ и потерю <?php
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

`check-php71.py` — не формальность: он ловит то, что `php -l` пропускает.
Именно им были найдены два дефекта: файл `config/webguard.php` без
открывающего `<?php` (линтер молчит, а `require` возвращает `1` вместо
массива) и запятая после закрывающего heredoc-маркера (PHP 7.3+).

---

## 10. Что изменилось относительно Joomla-плагина

| Joomla 2.5 | Yii2 |
|---|---|
| `onAfterInitialise()` | `BootstrapInterface` → `EVENT_BEFORE_REQUEST` |
| `JRegistry $params` | `Settings` (дефолты + БД + `TagDependency`) |
| массив `$ctx` из `$_SERVER` | `RequestContext` (иммутабельный) + `ContextFactory` |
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

## 11. Совместимость с PHP 7.1

Код переписан под 7.1.33: убраны все конструкции 7.2+/8.x. Что и на что заменено:

| Было (PHP 8) | Стало (PHP 7.1) |
|---|---|
| промоушен в конструкторе (`private readonly Settings $s`) | обычные свойства + присваивание в конструкторе |
| `readonly`-свойства | приватные поля + геттеры (`RequestContext`) |
| `never` | `@return void` + документируемое завершение через `Yii::$app->end()` |
| union-типы (`Response\|string`) | без объявления типа, тип в `@return` |
| `mixed` | без объявления типа |
| nullable-типы в свойствах (`?string $db`) | без типа, `null` как значение по умолчанию |
| типизированные свойства (78 шт.) | без типов, типы описаны в PHPDoc |
| `?->` (nullsafe) | явные проверки `!== null` |
| `match` | `if` / `switch` (`BotCache::ttlFor()`, чекер) |
| `str_contains` / `str_starts_with` / `str_ends_with` | `strpos(...) !== false` / `strpos(...) === 0` / `substr()` |
| стрелочные функции `fn()` | обычные замыкания `function () use (...)` |
| `??=` | явное присваивание |
| `catch (E)` без переменной | `catch (E $e)` |
| запятая после закрывающего heredoc-маркера | значение сначала в переменную, затем в массив |

Что **можно** и используется (проверено на 7.1.33): nullable-типы параметров,
`void`, `iterable`, `[$a, $b] = ...`, множественный `catch (A | B $e)`,
видимость констант класса, `finally`, `Closure::fromCallable`.

Три места, где 7.1 вёл себя неожиданно и это повлияло на код:

1. **Запятая после закрывающего heredoc-маркера — ошибка** (PHP 7.3+).
   Проявилось в `config/webguard.php`; теперь многострочные значения
   присваиваются переменным до массива.
2. **`array_merge(null, [...])` молча возвращает `null`** — из-за потерянного
   `<?php` в конфиге тесты падали с `TypeError`, хотя `php -l` был чист.
3. **Интерфейс без возвращаемого типа + реализация с `: bool` — допустимо**,
   а обратное (убрать тип у наследника) — fatal error. Это определило
   сигнатуру `GuardInterface::check()`.

---

## 12. Подводные камни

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
9. **Настройки не хранят в `vendor/`.** Composer перезаписывает пакет при
   обновлении. См. §5 «Где хранить настройки».
10. **Админка и `except`.** Если страна администратора попадает под
    гео-блокировку, без `except => ['/webguard']` он не сможет открыть
    настройки, чтобы её выключить (проверено).
11. **Catch-all правило в `urlManager`.** `<alias:\w+> => site/<alias>`
    перехватывает `/webguard`; правила админки должны идти выше.
12. **`trustedHosts` при `$proxy_add_x_forwarded_for`.** Yii берёт ПЕРВОЕ
    значение `X-Forwarded-For`, а nginx с `$proxy_add_x_forwarded_for`
    дописывает свой адрес к клиентскому — первым останется подделанное
    значение. Используйте `proxy_set_header X-Forwarded-For $remote_addr;`.

---

## Лицензия

GPL-3.0-or-later — как у исходного Joomla-плагина.
