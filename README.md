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

Миграции (создают `webguard_log` и `webguard_setting`):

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

    'modules' => [
        // ... ваши модули ...

        'webguard' => [                           // ← админка (необязательно)
            'class' => '\alexdotby\webguard\Module\WebguardAdminModule',
            'allowedRoles' => [],                 // см. п. 2.6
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
`controllerNamespace => 'alexdotby\\webguard\\Console'` — но **не**
`WebguardAdminModule`: его namespace указывает на веб-контроллеры, и команды
перестанут находиться.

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

### 2.6. Доступ к админке (`allowedRoles`)

| Значение | Кто попадёт в админку |
|---|---|
| `[]` | все авторизованные — контроль остаётся на приложении |
| `['admin']` | у кого `identity->role === 'admin'` **или** RBAC-право `admin` |

⚠️ **Указав `['admin']`, убедитесь, что роль действительно есть.** Если у
модели пользователя нет свойства `role` и не настроен `authManager`, доступ
не получит **никто**: `User::can()` без `authManager` всегда возвращает
`false`, а не бросает исключение (проверено на yii2 2.0.18). Пакет в этом
случае пишет предупреждение в лог (канал `webguard`), а `webguard/doctor`
показывает это явно.

Роль читается двумя способами: публичное/магическое свойство `role` у identity
и RBAC-право с таким именем. Для Yii-моделей проверка идёт через
`canGetProperty()`, поэтому геттер `getRole()` тоже работает.

### 2.7. Проверка подключения

```bash
php yii webguard/doctor
```

Команда проверяет по шагам: классы пакета, алиас, компонент и модуль,
ACL админки, настройки и их источник, БД и таблицы, кэш, синхронизацию nginx
с правами на каталоги. В конце — список того, что нужно исправить.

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
| таблица `webguard_setting` (админка) | разовые правки без деплоя | ✅ да (это БД) |

⚠️ **Никогда не правьте `vendor/`** — Composer распаковывает пакет заново и
изменения исчезают. Проверено: после `composer reinstall` правка в
`vendor/.../config/webguard.php` потеряна, а в `params-local.php` — цела.

Приоритет в рантайме: `params` → оверрайды из БД поверх. Значение,
сохранённое в админке, важнее файла.

Файлы `*-local.php` перечислены в `.gitignore` шаблона advanced, поэтому не
откатываются при деплое. Подходит и обычный `params.php`, если репозиторий
приватный — важно лишь, чтобы файл был **вне `vendor/`**.

### Ключевые настройки

Полный список с комментариями — в `config/webguard.php` пакета (67 ключей).

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `geoblock_enabled` | `0` | включить гео-блокировку |
| `geoblock_mode` | `blacklist` | `blacklist` — блокировать перечисленные страны; `whitelist` — пропускать только их |
| `geoblock_preset` | `''` | `cis`, `cis_border`, `all` — готовые наборы стран (перекрывает `geoblock_countries`) |
| `geoblock_countries` | `RU,CN,KP,IR` | коды ISO 3166-1 alpha-2 через запятую |
| `geoblock_header_key` | `X-Geoip-Country-Code` | заголовок с кодом страны; ставит **только** nginx |
| `whitelist_enabled` | `0` | белый список (`wl_*`: UTM, IP, Referrer, URL) |
| `blacklist_enabled` | `0` | чёрный список (`bl_*`: IP и URL) |
| `captcha_enabled` | `0` | вместо жёсткой блокировки показывать SmartCaptcha |
| `botdetect_enabled` | `0` | проверка поддельных роботов (DNS → WHOIS) |
| `logger_enabled` | `1` | писать события в журнал |
| `logger_db_ttl` | `30` | срок хранения записей в днях (`0` — не удалять) |
| `geoblock_sync_server` | `0` | включить запись конфигов nginx |

⚠️ **Заголовок страны подделываемый.** Guard читает
`X-Geoip-Country-Code`, который должен ставить ваш nginx. Если приложение
доступно напрямую (в обход nginx), гео-блокировка обходится одним
curl-заголовком.

---

## 4. nginx

```bash
php yii webguard/sync-nginx            # записать + nginx -t + reload
php yii webguard/sync-nginx --files-only   # только запись файлов (без exec)
php yii webguard/sync-nginx --dry-run      # показать, что будет записано
php yii webguard/sync-nginx --snippet      # директивы include для Plesk
```

Генерируются три файла:

| Настройка пути | Уровень вставки |
|---|---|
| `geoblock_sync_maps_path` | `http{}` — `map`, `geo`, `log_format` |
| `geoblock_sync_conf_path` | `location{}` — `set`, `if`, `rewrite` |
| страница блокировки (`.html`) | статика, отдаётся через `rewrite ... break` |

Директивы `include` добавляются в nginx один раз (их печатает `--snippet`):

```nginx
# в http{}
include /etc/nginx/conf.d/webguard-maps.*.conf;

# в дополнительные директивы Plesk (location{})
include /etc/nginx/conf.d/webguard-blocked.*.conf;
```

⚠️ **Пути не должны лежать в веб-корне.** Если положить конфиги в каталог,
отдаваемый веб-сервером, их можно скачать снаружи. Надёжнее держать их вне
`document root` (по умолчанию — `/etc/nginx/conf.d/`); если внутри — закройте
каталог в nginx (`location ^~ /frontend/ { deny all; }`).

⚠️ **Каталог для лога должен быть доступен на запись пользователю nginx.**
Для `geoblock_sync_log_path` лог пишет сам nginx, а не PHP. Иначе `nginx -t`
завершится ошибкой.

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
```

⚠️ `flush-bot-cache` — это **действие** `CleanController`, поэтому маршрут
`webguard/clean/flush-bot-cache`. Сокращённый `webguard/flush-bot-cache`
не существует (`Unknown command`).

⚠️ `flush-bot-cache` **не** сбрасывает кэш настроек. Если правили `params`
и значение не применилось — нужен `webguard/clean --cache-only`.

---

## 6. Порядок выкатки

1. `dryRun => true`, все правила выключены — убедиться, что guard не мешает.
2. Включить белый/чёрный списки и `logger_*` — собрать статистику.
3. Выключить `dryRun`, включить гео-блокировку и `botdetect`.
4. Включить `geoblock_sync_server` и применить конфиги nginx.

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

---

## Документация

| Файл | Содержание |
|---|---|
| [docs/TROUBLESHOOTING.md](docs/TROUBLESHOOTING.md) | типовые ошибки: `Unknown command`, 403 в админке, «Синхронизация выключена», настройки не применяются |
| [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) | структура, контракт guard'а, i18n, совместимость с PHP 7.1, тесты, отличия от Joomla |

## Лицензия

GPL-3.0-or-later — как у исходного Joomla-плагина.
