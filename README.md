# alexdotby/yii2-webguard

Защита Yii2-приложения: гео-блокировка, белый список (UTM / click-id / IP /
Referrer / URL), чёрный список, обнаружение поддельных поисковых роботов,
Яндекс SmartCaptcha и генерация правил для nginx.

Порт Joomla-плагина `plg_system_advanced_webguard`. Порядок проверок и
семантика масок сохранены 1:1, переработана реализация (DI, механизмы Yii2).

**Целевая платформа: PHP 7.1.33.** Пакет не использует конструкции PHP 7.2+.

| Компонент | Версия |
|---|---|
| PHP | `>=7.1.33` |
| yiisoft/yii2 | `^2.0.13` |
| yiisoft/yii2-httpclient | `^2.0.6` |
| symfony/process | `^3.4 \|\| ^4.0 \|\| ^5.0 \|\| ^6.0 \|\| ^7.0` |

⚠️ **На yii2 ниже 2.0.21 кука `_bypass` требует особого внимания.** Свойство
`yii\web\Cookie::$sameSite` появилось только в 2.0.21, поэтому на более ранних
версиях пакет формирует заголовок `Set-Cookie` вручную. Значение при этом
обязано быть **подписано** так же, как это делает `Response::sendCookies()`
(`Security::hashData()`), иначе `Request::loadCookies()` молча отбросит куку
при `enableCookieValidation = true` (значение по умолчанию) — и посетитель
после успешной капчи снова получит блокировку. В версиях до 1.0.1 это было
сломано; подробности и способ диагностики — в TROUBLESHOOTING, статья
«Кука `_bypass` сбрасывается».

---

## 1. Установка

```bash
composer require alexdotby/yii2-webguard:^1.0
```

Если пакет не опубликован на Packagist, добавьте VCS-репозиторий в корневой
`composer.json` проекта:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/alexdotby/yii2-webguard.git" }
    ],
    "require": {
        "alexdotby/yii2-webguard": "^1.0"
    }
}
```

Миграции (создают `webguard_log`; таблица `webguard_setting` — историческая,
ядро её больше не читает):

```bash
php yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
```

⚠️ **Выполните миграции до включения guard.** Без таблицы `webguard_log`
журнал не ведётся, а команда `webguard/clean` не сможет чистить записи.

---

## 2. Подключение

Примеры для шаблона **yii2-app-advanced**. Для базового шаблона замените
`frontend/config/main.php` на `config/web.php`.

### 2.1. Фронтенд: `frontend/config/main.php`

Добавьте bootstrap, компонент и настройки. Остальной конфиг не трогайте:

```php
$webguard = require __DIR__ . '/../../vendor/alexdotby/yii2-webguard/config/webguard.php';

// Исключения из проверок — по префиксу URL, не по route (см. п. 2.5).
$webguard['except'] = ['/webguard', '/admin', '/gii', '/debug', '/site/error'];

return [
    'id' => 'app-frontend',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log', 'webguard'],          // ← добавить 'webguard'
    'controllerNamespace' => 'frontend\controllers',

    'components' => [
        // ... ваши компоненты ...

        'webguard' => [                           // ← добавить компонент
            'class'   => '\alexdotby\webguard\Webguard',
            'enabled' => true,
            'dryRun'  => true,                    // первый шаг: только логирование
        ],

        'request' => [                            // ← дополнить существующий
            'csrfParam' => '_csrf-frontend',
            // Обязательно за прокси, иначе IP подделывается (см. п. 2.4).
            'trustedHosts' => ['127.0.0.1', '::1'],
            'ipHeaders'    => ['X-Forwarded-For'],
        ],
    ],

    'params' => array_merge($params, ['webguard' => $webguard]),
];
```

### 2.2. Админка: правила `urlManager`

Если во фронтенде есть catch-all правило, оно перехватит `/webguard`:

```php
'rules' => [
    // Правила WebGuard — ВЫШЕ catch-all:
    'webguard'              => 'webguard/settings/index',
    'webguard/<action:\w+>' => 'webguard/settings/<action>',

    // ... ваши правила ...
    '<alias:\w+>' => 'site/<alias>',   // перехватывает всё односегментное
],
```

Проверено: без этих строк запрос `/webguard` уходил в `site/webguard`.

### 2.3. Консоль: `console/config/main.php`

Две строки — bootstrap и компонент:

```php
return [
    'id' => 'app-console',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log', 'webguard'],          // ← добавить

    'components' => [
        // ... ваши компоненты ...
        'webguard' => [                           // ← добавить
            'class' => '\alexdotby\webguard\Webguard',
        ],
    ],

    'params' => $params,
];
```

Секция `modules` для консоли **не нужна**: пакет регистрирует консольный
модуль сам. Если предпочитаете явность, объявите `yii\base\Module` с
`controllerNamespace => 'alexdotby\\webguard\\Console'` — иначе команды
не будут находиться.

Проверка:

```bash
php yii help | grep webguard
# - webguard/clean
# - webguard/doctor
# - webguard/sync-nginx
```

### 2.4. Почему `trustedHosts` обязателен

Проверено на yii2 2.0.18 (`Request::filterHeaders()`), запрос с
`X-Forwarded-For: 203.0.113.5`:

| `trustedHosts` | `getUserIP()` |
|---|---|
| пусто (по умолчанию) | `127.0.0.1` — **IP прокси для всех посетителей** |
| `['127.0.0.1', '::1']` | `203.0.113.5` — реальный клиент |
| `['10.0.0.0/8']` (чужой диапазон) | `127.0.0.1` — заголовок вырезан |

Yii по умолчанию **не доверяет** заголовкам из `secureHeaders` и удаляет их,
если IP прокси не попал в `trustedHosts`. Последствие: чёрный и белый списки
работают по адресу прокси — блокировка затронет **всех** либо никого.

Указывайте реальные адреса вашего nginx / балансировщика.

⚠️ Если nginx использует `$proxy_add_x_forwarded_for`, он **дописывает** адрес
к присланному клиентом, а Yii берёт **первое** значение — им останется
подделанное. Используйте:

```nginx
proxy_set_header X-Forwarded-For $remote_addr;
```

### 2.5. Почему `except` задаётся по URL

Guard подписан на `Application::EVENT_BEFORE_REQUEST`: событие срабатывает
**до** разрешения маршрута, поэтому исключения сравниваются с `pathInfo`,
а не с route. Пишите префикс URL (`/webguard`), а не `webguard/settings`.

Это не мелочь: проверено, что при включённой гео-блокировке и стране
администратора в списке страница `/webguard` отдавала **страницу блокировки**
— он не смог бы выключить блокировку. С `except => ['/webguard']` настройки
открываются.

### 2.6. Админки в пакете нет

Веб-интерфейс настроек удалён: единственный источник настроек —
`config/webguard.php` плюс `params['webguard']` приложения. Таблица
`webguard_setting` больше **не читается** (`Settings::$dbOverrides = false`),
значения из неё не действуют.

Правка настроек — это правка конфига и сброс кэша:

```bash
php yii webguard/clean --cache-only
```

⚠️ Если ранее что-то сохранялось в админке, оно перестало применяться.
Сверьте действующие значения:

```bash
php yii webguard/doctor    # раздел 4: настройки и их источник
```

### 2.7. Проверка подключения

```bash
php yii webguard/doctor
```

Команда проверяет по шагам: классы пакета, алиас, компонент и модуль,
настройки и их источник, кастомные правила, БД и таблицы, кэш, синхронизацию
nginx с правами на каталоги и на то, что пути не лежат внутри веб-корня, а
также привязку страницы блокировки к файлу (раздел `7a`). В конце — список
того, что нужно исправить.

---

## 3. Настройки

### Где хранить

Настройки задаются **снаружи пакета**, в `params`. Указать нужно только то,
что меняете: остальные 60+ значений подхватятся из пакета.

```php
// common/config/params-local.php
return [
    'webguard' => [
        'geoblock_enabled'   => 1,
        'geoblock_mode'      => 'whitelist',
        'geoblock_preset'    => 'cis',
        'captcha_enabled'    => 1,
        'captcha_server_key' => 'ysc1_...',
        'captcha_client_key' => 'ysc1_...',
    ],
];
```

| Где | Когда | Переживает `composer update` |
|---|---|---|
| `vendor/.../config/webguard.php` | никогда (только чтение) | ❌ затирается |
| `params['webguard']` в приложении | значения по умолчанию для проекта | ✅ да |

⚠️ **Никогда не правьте `vendor/`** — Composer распаковывает пакет заново и
изменения исчезают. Проверено: после `composer reinstall` правка в
`vendor/.../config/webguard.php` потеряна, а в `params-local.php` — цела.

Приоритет в рантайме: значения из `params['webguard']` накладываются поверх
дефолтов пакета. Таблица `webguard_setting` больше не читается — админка
удалена, см. п. 2.6.

Файлы `*-local.php` перечислены в `.gitignore` шаблона advanced, поэтому не
откатываются при деплое. Подходит и обычный `params.php`, если репозиторий
приватный — важно лишь, чтобы файл был **вне `vendor/`**.

### Ключевые настройки

Полный список с комментариями — в `config/webguard.php` пакета (67 ключей).

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `geoblock_enabled` | `0` | **главный выключатель** гео-блокировки (влияет и на nginx) |
| `geoblock_mode` | `blacklist` | `blacklist` — блокировать перечисленные страны; `whitelist` — пропускать только их |
| `geoblock_preset` | `''` | `cis`, `cis_border`, `all` — готовые наборы стран (перекрывает `geoblock_countries`) |
| `geoblock_countries` | `RU,CN,KP,IR` | коды ISO 3166-1 alpha-2 через запятую |
| `geoblock_header_key` | `X-Geoip-Country-Code` | заголовок с кодом страны; ставит **только** nginx |
| `whitelist_enabled` | `0` | **главный выключатель** белого списка (`wl_*`: UTM, IP, Referrer, URL) |
| `blacklist_enabled` | `0` | **главный выключатель** чёрного списка (`bl_*`: IP и URL) |
| `captcha_enabled` | `0` | вместо жёсткой блокировки показывать SmartCaptcha |
| `botdetect_enabled` | `0` | проверка поддельных роботов (DNS → WHOIS) |
| `logger_enabled` | `1` | писать события в журнал |
| `logger_db_ttl` | `30` | срок хранения записей в днях (`0` — не удалять) |
| `geoblock_sync_server` | `0` | включить запись конфигов nginx |
| `geoblock_sync_maps_path` | `/etc/nginx/conf.d/webguard-maps.auto.conf` | maps-конфиг, контекст `http{}` |
| `geoblock_sync_conf_path` | `/etc/nginx/webguard/webguard-blocked.auto.conf` | blocked-конфиг, контекст `server{}` (не в `conf.d`!) |
| `webroot` | `''` | каталог для HTML страницы блокировки; пусто — рядом с conf-файлом |

⚠️ **Главные выключатели действуют и на nginx.** `geoblock_enabled = 0`
означает, что блокировка по странам не работает **нигде** — ни в PHP, ни в
nginx (карта `map` просто не генерируется). То же для `whitelist_enabled` и
`blacklist_enabled`. Раньше nginx их игнорировал, и выключенный раздел
продолжал блокировать; состояние выключателей видно в шапке конфига:

```
# Geo blocking: DISABLED (geoblock_enabled = 0)
# Whitelist: DISABLED (whitelist_enabled = 0)
# Blacklist: enabled
```


⚠️ **Заголовок страны подделываемый.** Guard читает
`X-Geoip-Country-Code`, который должен ставить ваш nginx. Если приложение
доступно напрямую (в обход nginx), гео-блокировка обходится одним
curl-заголовком.

### Как передать код страны в PHP

`geoblock_header_key` понимает три написания одного и того же:

| Запись в настройке | Что должно быть в `$_SERVER` |
|---|---|
| `X-Geoip-Country-Code` | `HTTP_X_GEOIP_COUNTRY_CODE` |
| `HTTP_GEOIP_COUNTRY_CODE` | `HTTP_GEOIP_COUNTRY_CODE` |
| `GEOIP_COUNTRY_CODE` | `GEOIP_COUNTRY_CODE` (fastcgi_param) |

Пример для nginx с модулем GeoIP2:

```nginx
proxy_set_header X-Geoip-Country-Code $geoip2_data_country_code;
# или, для PHP-FPM:
fastcgi_param GEOIP_COUNTRY_CODE $geoip2_data_country_code;
```

ВАЖНО: коллекция заголовков Yii видит **только** `HTTP_*`-переменные.
Значение, положенное через `fastcgi_param` без префикса (или выставленное в
`$_SERVER` вручную), читается прямым обращением к `$_SERVER` — как это делал
Joomla-плагин.

⚠️ **Если код страны не определён, гео-блокировка молча не работает.**
При `geoblock_missing_action = allow` (значение по умолчанию) посетители
пропускаются, а в `dryRun` появляется событие `DRYRUN_NO_COUNTRY` — это
подсказка, что заголовок не доходит до PHP. Проверить, что видит приложение:

```bash
php yii webguard/doctor     # раздел 4: действующие настройки
```

Проверка передачи заголовка есть в `tests/manual/probe-context-country.php`.

---

## 4. nginx

```bash
php yii webguard/sync-nginx                # записать + nginx -t + reload
php yii webguard/sync-nginx --files-only   # только запись файлов (без exec)
php yii webguard/sync-nginx --dry-run      # показать, что будет записано
php yii webguard/sync-nginx --snippet      # куда что положить + include-директивы
```

### Два файла — два разных контекста

Файлы **не взаимозаменяемы**: у них разные допустимые контексты nginx.

| Настройка пути | Что внутри | Допустимый контекст | Куда положить |
|---|---|---|---|
| `geoblock_sync_maps_path`<br>`/etc/nginx/conf.d/webguard-maps.auto.conf` | `map`, `geo`, `log_format` | **только `http{}`** | в `/etc/nginx/conf.d/` — этот каталог целиком подключается в `http{}` |
| `geoblock_sync_conf_path`<br>`/etc/nginx/webguard/webguard-blocked.auto.conf` | `set`, `if`, `rewrite` + `location{}` страницы блокировки | **`server{}`** | в «Дополнительные директивы nginx» Plesk (это `server{}`) |
| страница блокировки (`.html`) | статика | — | отдаётся через `rewrite` + `location = <uri> { root <каталог>; }` |

⚠️ **`blocked`-файл нельзя класть в `/etc/nginx/conf.d/`.**

Для этого каталога в `nginx.conf` есть `include /etc/nginx/conf.d/*.conf;`,
причём **внутри `http{}`**. Директивы `set`/`if`/`rewrite` там запрещены —
проверено на реальном nginx 1.24:

```bash
# maps в conf.d  -> ok
nginx: configuration file ... test is successful

# blocked в conf.d -> ошибка, nginx не стартует
nginx: [emerg] "set" directive is not allowed here in
       /etc/nginx/conf.d/webguard-blocked.auto.conf:1
```

Именно поэтому путь по умолчанию для `blocked` — `/etc/nginx/webguard/`,
а не `conf.d`. Команда `--snippet` подсказывает точные места:

```nginx
# 1) MAPS -> уровень http{}
#    Положите файл в /etc/nginx/conf.d/ — он подключается в http{} целиком
include /etc/nginx/conf.d/webguard-maps.*.conf;

# 2) BLOCKED -> уровень server{}
#    Plesk: Домены → ваш домен → Дополнительные директивы nginx (server{})
include /etc/nginx/webguard/webguard-blocked.*.conf;
```

Без Plesk подключите `blocked` внутри блока `server{}` вашего сайта:

```nginx
server {
    listen 443 ssl;
    server_name example.com;

    include /etc/nginx/webguard/webguard-blocked.auto.conf;

    # ... остальной конфиг сайта ...
}
```

Порядок важен: `maps` должен подключаться **раньше**, чем `blocked`, иначе
nginx не будет знать переменных `$webguard_*`, на которые ссылается `if`.

Glob-маска (`webguard-maps.*.conf`) не роняет nginx, если файлов ещё нет —
отсутствующие совпадения игнорируются.

### Страница блокировки: URI привязан к файлу

В `blocked`-конфиг добавляется блок, который связывает адрес страницы с её
каталогом **явно**:

```nginx
location = /webguard-blocked.html {
    root "/etc/nginx/webguard";
}
```

Это важно, потому что `rewrite` лишь меняет URI, а файл nginx ищет
относительно `root` — по умолчанию `root` **сайта**. Без своего блока любое
расхождение между вычисленным путём и URI давало **404 на странице
блокировки**, причём синхронизация отчитывалась об успехе. Со своим `root`:

* `root` сайта на отдачу страницы не влияет;
* файл можно держать **вне** `document root` (рекомендуется `/etc/nginx/`) —
  он больше не отдаётся по HTTP как обычная статика;
* ключ `webroot` не обязателен.

⚠️ **Используется `root`, а не `alias`, и это принципиально.** В location,
где URI был переписан (`rewrite`), nginx **запрещает** `alias` — в лог идёт

```
[alert] "alias" cannot be used in location "/webguard-blocked.html"
        where URI was rewritten
```

и страница отдаёт 404. Проверка живёт в `ngx_http_map_uri_to_path()`
(`ngx_http_core_module.c`):

```c
if (alias && (!r->valid_location || r->uri_changed)) { /* alert */ }
```

У `root` такого ограничения нет, поэтому генерируется `root`. Обязательный
инвариант: **`blockHtmlPath` = `blockHtmlRoot` + `blockHtmlUri`**.

⚠️ Из-за `location{}` внутри `blocked`-файл подключается **только на уровне
`server{}`**. Вложить его в другой `location{}` нельзя — nginx ответит
`"location" directive is not allowed here`.

Где именно лежит HTML-файл, определяет ключ `webroot` (по умолчанию пуст):

| `webroot` | Куда пишется HTML |
|---|---|
| пусто | рядом с conf-файлом: `<dirname(confPath)>/webguard-blocked.html` |
| задан | ровно указанный каталог: `<webroot>/webguard-blocked.html` |

⚠️ **Ключ означает ИМЕННО каталог для файла, без добавления сегментов.**
Раньше код дописывал `/webguard`, из-за чего при `webroot`, уже указывающем на
каталог `webguard`, путь становился `.../webguard/webguard/...` и файл молча
переезжал. Если вы задавали его как «корень сайта», то получится
`<корень сайта>/webguard-blocked.html`, то есть файл в document root — это
допустимо, но он будет отдаваться по HTTP как статика; удобнее указать
каталог рядом с conf-файлом.

⚠️ **Алиас `@webroot` намеренно НЕ используется.** Его ставит только
`yii\web\Application`, поэтому в CLI он пуст, и раньше путь зависел от того,
кто запустил синхронизацию: web-запрос писал файл в одно место,
а `yii webguard/sync-nginx` из cron — в другое. Теперь размещение зависит
**только** от ключа `webroot`, поэтому результат одинаков в CLI и в web.

Задайте `webroot`, если хотите положить HTML не рядом с conf-файлом:

```php
// params-local.php
'webguard' => [
    // файл окажется здесь: <этот каталог>/webguard-blocked.html
    'webroot' => '/var/www/vhosts/test.room/www/new.4mma.ru/frontend/config/webguard',
],
```

⚠️ **Это НЕ документ-рут сайта.** Ключ `webroot` означает только каталог, куда
кладётся HTML страницы блокировки. Документ-рут (например, `frontend/web`) —
другая величина, и в проверке доступности файлов по HTTP используется именно
он (через алиас `@webroot`). Раньше эти два понятия смешивались, из-за чего
`doctor` ругался на конфиги, лежащие вне документ-рута, и одновременно не
замечал файл, реально доступный по HTTP.

### Права

```bash
# maps (отдаётся nginx; запись нужна для автосинхронизации)
chown root:www-data /etc/nginx/conf.d/webguard-maps.auto.conf
chmod 664 /etc/nginx/conf.d/webguard-maps.auto.conf

# blocked
chown root:www-data /etc/nginx/webguard/webguard-blocked.auto.conf
chmod 664 /etc/nginx/webguard/webguard-blocked.auto.conf
```

⚠️ **Каталог для лога должен быть доступен на запись пользователю nginx.**
Для `geoblock_sync_log_path` лог пишет сам nginx (не PHP). Если каталога нетили он недоступен, `nginx -t` завершится ошибкой:

```bash
mkdir -p /var/log/nginx
chown www-data:adm /var/log/nginx        # пользователь зависит от дистрибутива
```

⚠️ **Пути не должны лежать в веб-корне.** Конфиги, доступные по HTTP,
можно скачать снаружи. Держите их вне `document root`; если иначе — закройте
каталог в nginx (`location ^~ /frontend/ { deny all; }`).

Синхронизация из web не выполняется: `nginx -t` и `reload` доступны только
из CLI. Для регулярного применения — cron:

```
*/5 * * * * cd /var/www/site && php yii webguard/sync-nginx >/dev/null 2>&1
```

---

## 5. Обслуживание

```bash
php yii webguard/clean                       # журнал + кэши
php yii webguard/clean --logs-only           # только журнал
php yii webguard/clean --cache-only          # только кэши (настройки + боты)
php yii webguard/clean/flush-bot-cache       # только кэш проверок ботов

php yii webguard/clean --all-logs            # ВСЁ: БД целиком, файлы, кэши
php yii webguard/clean --all-logs --files-only   # только файлы журналов
```

⚠️ `flush-bot-cache` — это **действие** `CleanController`, поэтому маршрут
`webguard/clean/flush-bot-cache`. Сокращённый `webguard/flush-bot-cache`
не существует (`Unknown command`).

⚠️ `flush-bot-cache` **не** сбрасывает кэш настроек. Если правили `params`
и значение не применилось — нужен `webguard/clean --cache-only`.

#### Полная очистка: `--all-logs`

Обычный запуск чистит БД по `logger_db_ttl` (записи старше N дней).
`--all-logs` стирает журнал **целиком**, без оглядки на TTL, плюс обнуляет
файлы журналов:

```bash
php yii webguard/clean --all-logs
```

```
Журнал в БД: удалено 1520 из 1520 записей.
  /var/www/…/frontend/runtime/logs/webguard-php.log      очищен (2.4 МБ)
  /var/www/…/frontend/runtime/logs/webguard-nginx.log    очищен (180.1 КБ)
Кэши настроек и ботов сброшены.
```

Какие файлы чистить — задаётся настройкой `logger_files` в
`params['webguard']`:

```php
'logger_files' => [
    '@frontend/runtime/logs/webguard-php.log',
    '@frontend/runtime/logs/webguard-nginx.log',
],
```

⚠️ **Файлы не удаляются, а обнуляются.** nginx и Yii держат файл открытым;
после удаления запись пошла бы в новый inode, а старый остался бы висеть
занятым до перезапуска процессов. Поэтому содержимое стирается, файл
остаётся на месте — права и владелец сохраняются.

⚠️ Несуществующие пути и файлы без прав на запись **пропускаются** с
пометкой, команда не падает.

⚠️ `--all-logs` чистит журнал **необратимо**. Для регулярного обслуживания
достаточно обычного `webguard/clean` в cron — он удаляет только старое.

### 5.1. Разбор журналов: `webguard/log`

Команда читает журналы WebGuard и показывает, что в них происходит: кто
стучится, каких ботов нет в `knownBots`, кому и почему выдан белый список.
Разбор **только читает** — ни файлы, ни БД не меняются.

Файлы журналов можно перечислить в `params['webguard']` — тогда пути не
нужно повторять в командной строке:

```php
'logger_files' => [
    '@frontend/runtime/logs/webguard-php.log',
    '@frontend/runtime/logs/webguard-nginx.log',
],
```

```bash
php yii webguard/log --from-config           # только файлы из конфига
php yii webguard/log                         # то же: конфиг, если пути не заданы
php yii webguard/log @runtime/logs/app.log   # явный путь перекрывает конфиг
```

Формат каждого файла определяется автоматически: PHP-лог Yii и access-лог
nginx различаются по первой содержательной строке, поэтому указывать тип
в `logger_files` не нужно. Несуществующие файлы пропускаются с пометкой.

```bash
php yii webguard/log @runtime/logs/app.log
php yii webguard/log @runtime/logs/app.log --nginx=/var/log/nginx/webguard-block.log --verbose
php yii webguard/log --db --from="2026-12-15 00:00:00" --top=10
php yii webguard/log app.log --event=BOT_ --ip=57.141.6.36 --show
php yii webguard/log app.log --suggest          # строки для knownBots
```

Три источника (`PHP-лог`, `--nginx=PATH`, `--db`) можно указывать вместе —
записи объединяются; из файла по умолчанию берутся только строки WebGuard.

⚠️ Базовые разделы (сводка, события, клиенты, топ IP, **блокировки**,
подсети) видны всегда, а **часы, страны и раздел «Аномалии» — только
с `--verbose`**.

Отдельно выводится сводная таблица блокировок — строка на IP, с клиентом
из User-Agent, страной и причиной:

```
IP               Клиент (UA)  Страна  Блокировок  Причина
45.155.205.233   curl         RU      3           поддельный бот: googlebot ×2; чёрный список (ip)
2.60.0.1         —            BY      2           геоблок: страна BY
```

На что смотреть в первую очередь:

* **`BOT_WHOIS_FOREIGN`** — владелец чужой, это подделка бота;
  **`BOT_WHOIS_EMPTY`** — «данных нет», запрос пропускается, это не ошибка;
* **расхождение часовых поясов** PHP и nginx — проверка зависит от пояса
  запуска команды (см. документ ниже);
* **белый список, выданный не-ботам** — обычно подделка реферера.

⚠️ В разделе «Клиенты из User-Agent» значение `curl` или `wget` — это **не
бот**, а первый токен строки UA. Такие имена в `knownBots` вписывать
нельзя: белый список строится по имени бота, а UA подделывается.

Полное руководство: **[docs/LOG-ANALYSIS.md](docs/LOG-ANALYSIS.md)** —
фильтры, разбор аномалий, подбор `range=`/`owner=`, ограничения и типовые
сценарии.

### Как nginx пропускает посетителя после капчи

Виджет SmartCaptcha после успешной проверки делает переход на
`?webguard_captcha_token=<длинная строка>`. nginx снимает блокировку по
**наличию** этого параметра:

```nginx
if ($arg_webguard_captcha_token != "") {
    set $webguard_block 0;
}
```

⚠️ **Проверяется наличие, а не подлинность.** Подлинность проверяет PHP
(`CaptchaService::verifyToken()` через API SmartCaptcha) — nginx лишь не должен
мешать запросу дойти до PHP, иначе проверка не выполнится никогда. Если
подделать параметр, запрос дойдёт до PHP, тот отвергнет токен, и блокировка
останется.

⚠️ **Не заменяйте `!= ""` на `= 1`.** Реальный токен единице не равен, и условие
не сработает: капча пройдена, а блокировка сохраняется. Именно этот дефект был
исправлен (подробности — TROUBLESHOOTING, статья «После прохождения капчи
блокировка сохраняется»).

То же самое касается UTM и click-id: `?utm_source=google` и `?gclid=Cjw...`
проверяются на непустое значение. В nginx пустая строка **и `"0"`** считаются
ложью, а PHP сравнивает с `''`, поэтому используется именно `!= ""` —
это единственная форма, совпадающая с PHP на всех значениях, включая `"0"`.

### Кука `_bypass` и почему она тоже проверяется «на непустоту»

```nginx
if ($cookie__bypass != "") {
    set $webguard_block 0;
}
```

⚠️ **`= "1"` здесь работать не может.** `Response::sendCookies()` при включённой
валидации (по умолчанию) **подписывает** значение куки:

```php
$value = Security::hashData(serialize([$cookie->name, $value]), $validationKey);
```

Поэтому браузер хранит не `1`, а подпись длиной около 100 символов. Условие
`if ($cookie__bypass = "1")` не выполнялось **никогда** — nginx куку «не видел»,
и посетитель после капчи снова получал блокировку.

⚠️ **Проверить подпись nginx не может** — ключ есть только у PHP. Подделанная
кука пройдёт nginx, но `Request::loadCookies()` отбросит значение без валидной
подписи, и PHP-конвейер заблокирует запрос по тем же правилам. Это не
ослабление защиты: в Joomla-оригинале кука была сырой `1` и подделывалась
тривиально.

---

## 6. Порядок выкатки

1. `dryRun => true`, все правила выключены — убедиться, что guard не мешает.
2. Включить белый/чёрный списки и `logger_*` — собрать статистику.
3. Выключить `dryRun`, включить гео-блокировку и `botdetect`.
4. Включить `geoblock_sync_server` и применить конфиги nginx.

### Что видно в журнале, а что — нет

Логирование разделено между PHP и nginx, и это важно понимать при чтении
журнала:

| Что блокирует | Куда попадает запись |
|---|---|
| PHP-конвейер (`Webguard::guard()`) | таблица `webguard_log` + канал лога `webguard` |
| nginx (`rewrite` на страницу блокировки) | только **файл** `geoblock_sync_log_path` |

⚠️ **Блокировка на уровне nginx не попадает в журнал БД.** Конфиг отдаёт
статическую страницу через `rewrite`, без `proxy_pass` — PHP для такого
запроса вообще не запускается, поэтому `Webguard::guard()` не выполняется и
записи в `webguard_log` быть не может. Смотрите файл
`/var/log/nginx/webguard-block.log`.

### `geoblock_sync_log_path` — это лог NGINX, а не PHP

⚠️ **PHP в этот файл не пишет никогда.** Ключ попадает ровно в одну директиву
сгенерированного конфига:

```nginx
access_log /var/log/nginx/webguard-block.log webguard_block if=$webguard_log_block;
```

Файл создаёт **сам nginx** — при старте рабочего процесса, при `nginx -t` и при
первой подходящей записи. Следствия:

* при `geoblock_sync_server = 0` конфиг не генерируется вообще — файла не
  будет ни при каких правах доступа;
* **пустой файл сам по себе ничего не доказывает**: nginx открывает файлы
  `access_log` при старте, поэтому он появляется пустым ещё до первого
  запроса. Если записей нет и после реальной блокировки — проверьте, что
  конфигурация применена. `nginx -s reload` возвращает код 0 даже тогда,
  когда новый конфиг не загрузился; подробности и разбор причин — в
  TROUBLESHOOTING, статья «Файл журнала блокировок nginx создан, но пуст»;
* права нужны пользователю **nginx**, а не PHP (`www-data`, `nginx` — зависит
  от дистрибутива). `access_log` открывается рабочим процессом, а `nginx -t`
  выполняется в CLI — от другого пользователя.

События PHP пишутся в **два** места, и ни одно из них не этот файл:

| Куда | Что это |
|---|---|
| таблица `webguard_log` | журнал событий (читается командой `webguard/log --db`) |
| канал лога `webguard` | `Yii::info()`, виден, если у вас настроен `FileTarget` |

Чтобы события PHP попадали в файл, настройте штатный лог Yii:

```php
'log' => [
    'targets' => [
        [
            'class'      => 'yii\log\FileTarget',
            'levels'     => ['info', 'error'],
            'categories' => ['webguard'],
            'logFile'    => '@runtime/logs/webguard.log',
            // Чтобы в файле была ТОЛЬКО строка события — см. ниже.
            'logVars'    => [],
        ],
    ],
],
```

### Как убрать из лога лишнее

Пакет пишет в лог **одну строку** на событие:

```php
Yii::info($event . ': ' . $message, 'webguard');
```

Но рядом в файле оказываются ещё две вещи, которых пакет **не добавляет** —
их приносит сам Yii. Обе настраиваются в вашем конфиге:

| Лишнее в логе | Откуда | Как убрать |
|---|---|---|
| `$_GET = []`, `$_POST`, `$_COOKIE`, `$_SESSION`, `$_SERVER` | `yii\log\Target::$logVars` — по умолчанию все шесть переменных | `'logVars' => []` **внутри target** |
| `in .../Logger.php:103`, `in .../Blocker.php:112` | `traceLevel` компонента `log` (в шаблонах Yii — `YII_DEBUG ? 3 : 0`) | `'traceLevel' => 0` **внутри компонента log** |

⚠️ **`traceLevel` и `logVars` задаются в РАЗНЫХ местах** — это самая частая
ошибка при попытке почистить лог:

* `logVars` — свойство конкретного **target**'а;
* `traceLevel` — свойство **компонента `log`** (точнее, `yii\log\Logger`,
  доступного как `Yii::$app->log`; у `Target` такого свойства НЕТ).

Если положить `traceLevel` внутрь target, Yii бросит
`UnknownPropertyException: Setting unknown property: yii\log\FileTarget::traceLevel`
и трассировка останется.

Итоговая конфигурация «только строка о блокировке»:

```php
'components' => [
    'log' => [
        'traceLevel' => 0,                   // ← уровень КОМПОНЕНТА log
        'targets' => [
            [
                'class'      => 'yii\log\FileTarget',
                'levels'     => ['info', 'error'],
                'categories' => ['webguard'],  // ← только события WebGuard
                'logFile'    => '@runtime/logs/webguard.log',
                'logVars'    => [],            // ← уровень TARGET'а
            ],
        ],
    ],
],
```

⚠️ **`traceLevel` действует на ВСЕ таргеты сразу.** Трассировка записывается
в само сообщение в момент `Logger::log()`, до фильтрации, поэтому убрать её у
одного target'а штатными средствами нельзя: либо `traceLevel => 0`
(глобально), либо свой класс target'а с переопределённым `formatMessage()`.
Если трассировка нужна для отладки в dev — используйте привычное
`YII_DEBUG ? 3 : 0`, но тогда она будет и в логе блокировок.


Результат — ровно одна строка на событие:

```
2026-12-10 13:09:17 [48.102.3.40][-][-][info][webguard] GEOBLOCK_DE: Blocked
```

Проверить действующие настройки:

```bash
php yii webguard/doctor     # раздел 5 покажет targets и их logVars/traceLevel
```

⚠️ **`logVars` — глобальная настройка.** Дамп суперглобальных переменных
добавляется **одной отдельной записью** с категорией `application` на каждый
пакет сообщений, поэтому в логе он выглядит как «мусор после полезной строки».
Если он нужен для отладки других частей приложения — задайте `'logVars' => []`
именно у target'а с `'categories' => ['webguard']`, а не у всех.

⚠️ **Дамп содержит секреты.** В `$_COOKIE` и `$_SESSION` попадают идентификаторы
сессий, CSRF-токены и пользовательские данные. Для лога, который читают
несколько человек, `'logVars' => []` — ещё и вопрос безопасности.

⚠️ **`categories` отсекает всё остальное.** С `'categories' => ['webguard']`
в этот файл не попадут ошибки приложения и самого пакета (`Yii::error` в
`Logger::event`). Если они нужны, используйте отдельный target:

```php
[
    'class'      => 'yii\log\FileTarget',
    'levels'     => ['error', 'warning'],
    'categories' => ['webguard', 'application'],
    'logFile'    => '@runtime/logs/webguard-errors.log',
    'logVars'    => [],
    'except'     => ['yii\db\*'],
],
```

### Как добавить в лог User-Agent

`'logVars' => []` убирает дамп суперглобалов, но вместе с ним теряется и
`User-Agent` — он лежит в `$_SERVER`. Весь `$_SERVER` возвращать не нужно:
`logVars` понимает **точечную нотацию** (с yii2 2.0.9), поэтому берётся один
ключ:

```php
'logVars' => ['_SERVER.HTTP_USER_AGENT'],   // ← только User-Agent
```

Он появится отдельной компактной контекст-записью:

```
2026-12-11 09:40:03 [-][-][-][info][webguard] GEOBLOCK_DE: Blocked
2026-12-11 09:40:03 [-][-][-][info][application] $_SERVER = [
    'HTTP_USER_AGENT' => 'Mozilla/5.0 ...'
]
```

**Или прямо в строке события** — свойство `prefix` target'а перебивает штатный
`[ip][user][session]`, и UA оказывается на одной строке с событием (удобнее для
`grep`):

```php
[
    'class'      => 'yii\log\FileTarget',
    'levels'     => ['info', 'warning', 'error'],
    'categories' => ['webguard'],
    'logFile'    => '@runtime/logs/webguard-php.log',
    'logVars'    => [],
    'prefix'     => function ($message) {
        // isset() обязателен: в консоли HTTP_USER_AGENT не существует
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '-';
        $ip = isset($_SERVER['REMOTE_ADDR'])     ? $_SERVER['REMOTE_ADDR']     : '-';

        return '[' . $ip . '][' . $ua . '] ';
    },
],
```

```
2026-12-11 09:41:12 [48.102.3.40][Mozilla/5.0 ...] [info][webguard] GEOBLOCK_DE: Blocked
```

⚠️ **Без `isset()`** каждая строка в консоли получит `Undefined index:
HTTP_USER_AGENT`: в CLI этого ключа нет. Пакет запускает
`yii webguard/sync-nginx` из консоли, поэтому проверка обязательна.

⚠️ **Блокировки nginx сюда не попадут** — такой запрос до PHP не доходит.
`User-Agent` для них есть в `geoblock_sync_log_path` (поле уже включено в
`log_format`). В таблице `webguard_log` (`user_agent`, до 255 символов) UA
хранится независимо от файлового лога.

Подробнее и с разбором версий — в TROUBLESHOOTING, статья «Как добавить в
`webguard-php.log` User-Agent».

⚠️ **`dryRun` не управляет nginx.** Это флаг только PHP-конвейера: запросы не
прерываются, а вместо блокировки пишется событие `DRYRUN_BLOCK`. Если при
этом включён `geoblock_sync_server`, nginx продолжит блокировать сам, и в
журнале БД этих блокировок не будет. Для чистого dry-run держите
`geoblock_sync_server = 0`; `webguard/doctor` предупредит о таком сочетании.

⚠️ **Пустой журнал при `dryRun` — не всегда поломка.** Событие
`DRYRUN_BLOCK` пишется только тогда, когда сработало бы какое-то правило. Если
все правила выключены (шаг 1 выше), журнал останется пустым — это ожидаемо.

⚠️ В dry-run нет побочных эффектов: кука `_bypass` не ставится и события
`WHITELIST_*` не пишутся. Иначе выставленная кука обхода пережила бы
выключение `dryRun`.

---

## 7. Если что-то не работает

```bash
php yii webguard/doctor
```

Порядок проверок guard'а (менять нельзя — от него зависят приоритеты в
сгенерированном nginx-конфиге):

| # | Проверка | Действие |
|---|---|---|
| 1 | кука `_bypass` | пропуск (не зависит от `whitelist_enabled`) |
| 2 | токен SmartCaptcha | верификация → кука → очистка URL |
| 3 | URL-чёрный список | block / капча (URL из белого списка — исключение) |
| 4 | белый список: UTM → IP → Referrer → URL | пропуск |
| 5 | IP-чёрный список | жёсткий блок, без капчи |
| 6 | гео-блокировка | block / капча; поисковые боты пропускаются |
| 7 | поддельные роботы | DNS → WHOIS → block / капча |
| 2a | ранние кастомные правила | `custom_rules_early` — **выше белого списка** |
| 8 | кастомные правила | `custom_rules` из конфига → block / капча. **По умолчанию список пуст** |

Отладка правил: `custom_rules_log_props` пишет свойства запроса в журнал
(колонка `data`). По умолчанию — только при срабатывании правила.

---

## Документация

| Файл | Содержание |
|---|---|
| [docs/LOG-ANALYSIS.md](docs/LOG-ANALYSIS.md) | команда `webguard/log`: разбор журналов, аномалии, подбор `knownBots` |
| [docs/OVERVIEW.md](docs/OVERVIEW.md) | краткое описание компонента: схема проверок, логи, конфиг, экстренное отключение |
| [docs/CUSTOM-RULES.md](docs/CUSTOM-RULES.md) | кастомные правила блокировки: условия, коллбеки, отлов подделки реферера |
| [docs/TROUBLESHOOTING.md](docs/TROUBLESHOOTING.md) | типовые ошибки: `Unknown command`, «Синхронизация выключена», настройки не применяются |
| [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) | структура, контракт guard'а, i18n, совместимость с PHP 7.1, тесты, отличия от Joomla |

## Лицензия

GPL-3.0-or-later — как у исходного Joomla-плагина.
