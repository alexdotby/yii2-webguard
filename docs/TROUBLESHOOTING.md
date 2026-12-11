# Диагностика

Все проверки выполняются командой:

```bash
php yii webguard/doctor
```

Она проходит по шагам: классы пакета → алиас → компонент и модуль → ACL
админки → настройки и их источник → БД и таблицы → кэш → синхронизация nginx
с правами на каталоги. В конце — список того, что нужно исправить.

---

## `Unknown command: webguard/clean`

Yii не может загрузить класс `alexdotby\webguard\Console\CleanController`.
Проверено на yii2 2.0.18: при отсутствии файла
`src/Console/CleanController.php` команда выдаёт ровно это сообщение.

`webguard/doctor` в этом случае **тоже не запустится** — он сам из этого
пакета. Проверяйте из оболочки:

```bash
# 1. Что установлено
composer show alexdotby/yii2-webguard

# 2. Есть ли файлы консольных контроллеров
ls -l vendor/alexdotby/yii2-webguard/src/Console/

# 3. Видит ли автозагрузчик класс (главная проверка)
php -r "require 'vendor/autoload.php'; \
  var_dump(class_exists('alexdotby\webguard\Console\CleanController'));"

# 4. Есть ли маппинг пакета
grep -n alexdotby vendor/composer/autoload_psr4.php
```

Если (3) вернуло `false`:

* каталога `src/Console/` нет или он пуст → установлена неполная версия,
  обновите пакет;
* файлы есть, но (4) пусто → `composer dump-autoload`.

### `Unknown command: webguard` (без слэша)

Это **нормально**: у модуля нет `DefaultController`. Пользуйтесь
`webguard/clean`, `webguard/doctor`, `webguard/sync-nginx`.

---

## `Invalid path alias: @alexdotby/webguard/Console`

`yii\base\Module::getControllerPath()` резолвит `@<controllerNamespace>`,
поэтому алиас корня namespace должен существовать. Обычно его ставит плагин
`yiisoft/yii2-composer`, записывая в `vendor/yiisoft/extensions.php`.

Если плагин был пропущен при установке (`--no-plugins`,
`allow-plugins: false`, несовместимый `composer-plugin-api`), файла нет и
алиас не появляется. Пакет регистрирует его сам, но на всякий случай:

```bash
composer dump-autoload
```

---

## `Settings::$defaults не заполнен`

Не объявлен компонент `webguard` в `components`. Без него
`bootstrap => ['webguard']` находит одноимённый **модуль**, а
`yii\base\Module` не реализует `BootstrapInterface` — `Webguard::bootstrap()`
не вызывается, сервисы не регистрируются.

```php
'components' => [
    'webguard' => ['class' => '\alexdotby\webguard\Webguard'],
],
```

Важно: `yii\base\Application::bootstrap()` проверяет сначала `has()`
(компонент), и только потом `hasModule()`. Поэтому объявить **только** модуль
недостаточно.

---

## 403 в админке `/webguard` для всех

Причина — `allowedRoles`. Проверено на yii2 2.0.18: `User::can()` без
настроенного `authManager` **всегда возвращает `false`** (не бросает
исключение), а `isset($identity->role)` не срабатывает для магических свойств
Yii-моделей.

Итог: при `allowedRoles => ['admin']`, если у identity нет свойства `role`
и нет RBAC, доступ не получит **никто**.

Решение — одно из двух:

```php
// Вариант 1: контроль оставить приложению (фильтры, nginx basic auth)
'allowedRoles' => [],

// Вариант 2: завести роль
'allowedRoles' => ['admin'],   // и добавить свойство role у identity
```

Пакет пишет предупреждение в лог (канал `webguard`), а `doctor` показывает:

```
3a. Доступ к админке (ACL)
   [ok]   allowedRoles = ["admin"]
   [ok]   RBAC (authManager/accessChecker): нет
   [ok]   у identity есть свойство role: НЕТ
     !!! Ни один способ проверки не сработает: свойства role нет,
     RBAC не настроен -> /webguard отдаст 403 ВСЕМ.
```

Роль читается двумя способами: свойство `role` у identity (включая геттер
`getRole()` — проверка идёт через `canGetProperty()`) и RBAC-право с таким
именем.

### Админка перехватывается другим правилом

Если во фронтенде есть catch-all правило `<alias:\w+> => site/<alias>`,
запрос `/webguard` уйдёт в `site/webguard`. Правила WebGuard должны идти выше:

```php
'rules' => [
    'webguard'              => 'webguard/settings/index',
    'webguard/<action:\w+>' => 'webguard/settings/<action>',
    '<alias:\w+>'           => 'site/<alias>',   // после webguard
],
```

### Админка отдаёт страницу блокировки

`except` задан по route, а не по URL. Guard работает на
`EVENT_BEFORE_REQUEST`, когда маршрут ещё не разрешён:

```php
'params' => ['webguard' => array_merge($webguard, [
    'except' => ['/webguard', '/admin', '/gii', '/debug', '/site/error'],
])],
```

---

## `Синхронизация выключена (geoblock_sync_server = 0)`

Сообщение печатается, когда `NginxSync::sync()` вернул `executed = false`,
то есть `geoblock_sync_server = 0` **в действующих настройках**. Значение
читается через `Settings` — с учётом оверрайдов БД и кэша, поэтому может
расходиться с `params`.

Реальный случай: в `params` стояло `1`, а команда сообщала о выключенной
синхронизации, потому что в кэше лежала запись
`{'geoblock_sync_server':'0'}` от прежних настроек.

```bash
php yii webguard/clean --cache-only
php yii webguard/sync-nginx --snippet
```

Раздел 7 в `doctor` показывает и флаг, и права на каталоги:

```
7. Синхронизация nginx
   [ok]   geoblock_sync_server = true
   [!!]   maps: /etc/nginx/conf.d/webguard-maps.auto.conf — каталог не доступен на запись
   [!!]   log: /var/log/nginx/webguard-block.log — каталог не доступен на запись
     exec() для nginx -t/reload: разрешён
```

Проверка прав важна: при `geoblock_sync_server = 1` команда отработает, но
файлы не создастся, если каталог недоступен на запись.

---

## `"set" directive is not allowed here` — nginx не стартует

Причина: `blocked`-конфиг (`set` / `if` / `rewrite`) лежит в
`/etc/nginx/conf.d/`. Этот каталог подключается в `nginx.conf` **внутрь
`http{}`**:

```nginx
http {
    include /etc/nginx/conf.d/*.conf;   # ← вот здесь
}
```

Директивы `set`/`if`/`rewrite` в `http{}` запрещены. Проверено на реальном
nginx 1.24:

```
maps в conf.d    -> nginx: configuration file ... test is successful
blocked в conf.d -> nginx: [emerg] "set" directive is not allowed here in
                    /etc/nginx/conf.d/webguard-blocked.auto.conf:1
```

**Решение.** Файлы различаются по контексту, и раскладывать их надо по-разному:

```php
// params-local.php
'webguard' => [
    // maps (map/geo/log_format) — контекст http{}, можно в conf.d
    'geoblock_sync_maps_path' => '/etc/nginx/conf.d/webguard-maps.auto.conf',

    // blocked (set/if/rewrite) — контекст server{}, НЕ в conf.d
    'geoblock_sync_conf_path' => '/etc/nginx/webguard/webguard-blocked.auto.conf',
],
```

Затем:

```bash
php yii webguard/sync-nginx --snippet      # покажет, куда что положить
```

* **maps** — оставить в `/etc/nginx/conf.d/` (подключится в `http{}` сам);
* **blocked** — подключить в `server{}`: в Plesk это «Домены → ваш домен →
  Дополнительные директивы nginx», вручную — `include` внутри блока `server{}`.

Порядок: `maps` должен подключаться **раньше** `blocked`, иначе nginx не
знает переменных `$webguard_*`, на которые ссылаются `if`.

Если ранее `blocked` уже лежал в `conf.d`, перенесите файл и уберите старый:

```bash
mkdir -p /etc/nginx/webguard
mv /etc/nginx/conf.d/webguard-blocked.auto.conf /etc/nginx/webguard/
nginx -t && nginx -s reload
```

---

## Гео-блокировка не срабатывает и в журнале пусто (код страны пустой)

Симптом: `geoblock_enabled = 1`, `dryRun = true`, GeoIP-заголовок выставлен
вручную, в `$_SERVER` он **есть**, ключ в настройках прописан — но журнал пуст,
и гео-блокировка не работает.

Причина: коллекция заголовков Yii (`$request->headers`) заполняется **только**
из `$_SERVER`-переменных с префиксом `HTTP_`. Значение, положенное через

```nginx
fastcgi_param GEOIP_COUNTRY_CODE $geoip2_data_country_code;
```

(без префикса `HTTP_`) или выставленное в `$_SERVER` вручную, в заголовки не
попадает. Joomla-оригинал читал `$_SERVER[$countryHeaderKey]` **напрямую**
(`advanced_webguard.php:226`) и находил его — поэтому там работало, а в порте
страна оставалась пустой.

Дальше срабатывает второй эффект: при `geoblock_missing_action = allow`
(значение по умолчанию) пустая страна означает «пропустить всех». Гео-правило
не находит нарушителя и **не пишет ничего** — отсюда пустой журнал.

**Что исправлено.** `ContextFactory::country()` сначала идёт штатным путём
(заголовки), а при пустом результате делает прямой откат к `$_SERVER`, как
Joomla. Поддерживаются все три написания ключа:

| Запись в `geoblock_header_key` | Что ищется в `$_SERVER` |
|---|---|
| `X-Geoip-Country-Code` | `HTTP_X_GEOIP_COUNTRY_CODE`, затем `X_GEOIP_COUNTRY_CODE` |
| `HTTP_GEOIP_COUNTRY_CODE` | `HTTP_GEOIP_COUNTRY_CODE`, затем `GEOIP_COUNTRY_CODE` |
| `GEOIP_COUNTRY_CODE` | `GEOIP_COUNTRY_CODE` (fastcgi_param) |

**Диагностика.** Раньше пустой журнал было не отличить от «правила не
сработали». Теперь при включённой гео-блокировке и неопределённом коде страны
в журнал пишется `DRYRUN_NO_COUNTRY` — это и есть подсказка «заголовок не
доходит до PHP». Реальный (не dry-run) guard и раньше писал в этом случае
`GEOBLOCK_MISSING` (`GeoblockGuard:74`).

Проверка: `tests/manual/probe-context-country.php`.

---

## Файл журнала блокировок nginx создан, но пуст

Симптом: `geoblock_sync_log_path` существует, блокировка работает (посетитель
видит страницу блокировки), PHP при этом ничего не пишет — значит блокирует
nginx. Записей в файле нет.

**Главное, что нужно знать: пустой файл сам по себе ничего не доказывает.**
Проверено на nginx 1.27.4: **nginx открывает файлы `access_log` при старте
рабочего процесса**, ещё до первого запроса. То же делает `nginx -t`.
Поэтому файл появляется пустым штатно, и его наличие — не улика.

Возможные причины и что делать по каждой:

**1. Блокировок ещё не было.** Файл создан при старте nginx или при `nginx -t`.
Сделайте запрос, который должен быть заблокирован, и посмотрите файл снова.

**2. Рабочий процесс не перечитал конфигурацию.** Это самая коварная причина,
и она проверена на стенде:

```
nginx -t        -> код 1 (новый конфиг невалиден)
nginx -s reload -> код 0 (УСПЕХ!)
error.log       -> [emerg] CreateFile() ... failed
старый процесс  -> продолжает обслуживать запросы
```

`nginx -s reload` возвращает **код 0 даже тогда, когда конфигурация не
применилась**: рабочий процесс пишет отказ в `error.log` и продолжает
работать по СТАРОЙ конфигурации. Снаружи это выглядит именно так: блокировка
работает (по старым правилам), а строка `access_log` из нового файла не
действует. Теперь `NginxSync` читает `error.log` после reload
и помечает такую синхронизацию ошибкой:

```
nginx не применил конфигурацию: ... [emerg] CreateFile() ... failed
```

**3. Права на файл.** `access_log` открывается **рабочим** процессом
(nginx/www-data), а `nginx -t` выполняется в CLI — обычно от владельца сайта
или root. Файл создаётся успешно (`root:root 644`), а рабочий процесс писать
в него не может — и вновь попадает в причину 2. Лечение: держать журнал там,
где писать может рабочий процесс (для Plesk это `/var/log/nginx/`), либо
выдать права группе nginx. Проверка: `ls -l` на файл и `nginx -T | grep access_log`.

**4. Наш location-конфиг не подключён** к `server{}` этого сайта. Строка
`access_log` есть в файле, но nginx его не читает.

⚠️ **Не переносите `access_log` внутрь `location` страницы блокировки.** Это
кажется логичным решением, но проверено на nginx 1.27.4: директива во
вложенном контексте **отменяет** унаследованную из `server{}`, а не дополняет
её. Тогда заблокированные запросы исчезают из **основного** журнала сайта
(`/var/www/vhosts/<сайт>/logs/access_log`) — вы теряете статистику. Замер:
до правки наш журнал 1 строка + журнал сайта 1; после — наш 1, журнал сайта 0.
Наследование и так работает: `rewrite ... break` завершает запрос в location
страницы блокировки, где своего `access_log` нет.

**Диагностика:** `php yii webguard/doctor`, раздел **7b** — показывает путь,
каталог, размер файла, права, свежесть конфига относительно журнала и ищет
отказы открыть файл в `error.log`.

**Стенд для воспроизведения:** `tests/manual/nginx-lab/probe-nginx-log.py`
(нужен настоящий nginx для Windows, инструкция в docblock).

---

## Кука `_bypass` сбрасывается: после капчи снова блокировка

Симптом: посетитель проходит SmartCaptcha, в журнале появляется `CAPTCHA_OK`,
но следующий запрос снова получает `GEOBLOCK_*`. События `WHITELIST_COOKIE`
в журнале нет. То же самое с UTM-метками: `WHITELIST_UTM` пишется, а перехода
по сайту не происходит.

Причина: **`Request::loadCookies()` молча отбрасывает куку, подпись которой не
сходится.** При `enableCookieValidation = true` (значение по умолчанию) Yii
подписывает значение куки при отправке:

```php
// Response::sendCookies()
$value = Yii::$app->getSecurity()->hashData(serialize([$cookie->name, $value]), $key);
```

и при чтении проверяет подпись через `validateData()`. Если она не сходится,
кука **не попадает в `CookieCollection`** (там `continue` без единого
предупреждения) — хотя в `$_COOKIE` она есть и браузер её исправно шлёт.

Пакет до версии 1.0.1 обходил это только в ветке для `yii >= 2.0.21`
(Cookie-объект, подпись делает Yii). Но у `BypassCookie::set()` есть **вторая
ветка** — для `yii 2.0.13–2.0.20`, где `yii\web\Cookie::$sameSite` ещё нет.
Она формировала заголовок вручную и клала голое значение `1` **без подписи**,
поэтому кука отбрасывалась при каждом чтении.

Диагностика: `vendor/yiisoft/yii2` версии **ниже 2.0.21** — попадает в
сломанную ветку. Проверить можно и без журнала: DevTools → Application →
Cookies → `_bypass`. Голое `1` = ветка ручная (сломано); длинная строка из
hex и `%3A` = подпись есть. `php yii webguard/doctor` показывает версию yii2
и действующую ветку куки.

**Исправлено:** ручная ветка теперь подписывает значение теми же функциями,
что и Yii (`Security::hashData()`), и `urlencode()`-ит его — сериализованные
данные содержат `;`, `"` и `:`, которые иначе ломают заголовок.

Заодно устранено расхождение веток: при `wl_utm_cookie_ttl = 0` ручная ветка
пропускала `Max-Age`, и кука становилась **сессионной**, тогда как ветка с
Cookie-объектом ставила `expire = now` (немедленное истечение, как
`Max-Age=0` в Joomla-оригинале). Теперь `Max-Age` выводится всегда.

Проверка: `tests/manual/probe-bypass-cookie.php` (вызывает настоящие
`encodeValue()`/`buildSetCookieHeader()` и читает результат настоящим
`Security::validateData()`).

Альтернатива, если обновление невозможно: отключить валидацию кук
(`'request' => ['enableCookieValidation' => false]`) — но это ослабляет защиту
от подделки **всех** кук приложения, поэтому не рекомендуется.

---

## После прохождения капчи блокировка сохраняется (`?webguard_captcha_token=...`)

Симптом: посетитель проходит SmartCaptcha, виджет делает переход на
`?webguard_captcha_token=<токен>`, но страница блокировки остаётся. В журнале
PHP при этом нет `CAPTCHA_OK` — запрос до PHP не доходит, его отсекает nginx.

**Причина: генератор сравнивал GET-параметр с единицей.**

```nginx
if ($arg_webguard_captcha_token = 1) {   # ← было
    set $webguard_block 0;
}
```

Условие требует, чтобы параметр был **равен** `1`. Настоящий токен SmartCaptcha —
длинная строка, поэтому условие не срабатывало **никогда**. В Joomla-эталоне
стояла проверка наличия: `if ($arg_webguard_captcha_token) {`.

Та же ошибка затрагивала UTM и click-id: `?utm_source=google`, `?gclid=Cjw...`
тоже не равны `1`, поэтому метки не снимали блокировку на уровне nginx (в PHP
они работали — отсюда расхождение «в админке правило сработало, а nginx всё
равно блокирует»).

**Проверено на настоящем nginx 1.27.4** (`tests/manual/nginx-lab/probe-captcha-bypass.py`):

| условие | без параметра | реальный токен |
|---|---|---|
| `if ($arg_token = 1)` | заблокирован | **заблокирован** ← дефект |
| `if ($arg_token != "")` | заблокирован | пропущен |

**Исправлено:** все `$arg_*` проверяются на непустое значение:

```nginx
if ($arg_webguard_captcha_token != "") {
    set $webguard_block 0;
}
```

⚠️ **Почему `!= ""`, а не просто `if ($arg_token)`.** В nginx ложью считаются
**и пустая строка, и строка `"0"`**. PHP-сторона (`RequestContext::param()`)
сравнивает с `''`, поэтому `?utm_source=0` в PHP пропускает, а `if ($arg_token)`
— нет. Форма `!= ""` совпадает с PHP на всех значениях, включая `"0"`.
Проверено: `tests/manual/probe-arg-flag.php`.

⚠️ **Условие `if` требует кавычек.** `if ($arg_token != "")` — верно;
`if ($arg_token != )` — невалидный конфиг, nginx не стартует.

⚠️ **Куку `_bypass` это тоже касалось, и там причина была неочевидной.** Условие
`if ($cookie__bypass = "1")` не срабатывало **никогда**, потому что Yii
**подписывает** значение куки при отправке (`Response::sendCookies()`):

```php
if ($expire != 1 && isset($validationKey)) {
    $value = Security::hashData(serialize([$cookie->name, $value]), $validationKey);
}
```

Браузер хранит **подпись** (около 100 символов), а не `1`, поэтому nginx куку
«не видел»: редирект после капчи уже проходил, а сайт оставался заблокирован.
Теперь и кука проверяется на непустое значение. Замер на nginx 1.27.4:

| условие | нет куки | подпись Yii | сырое `1` |
|---|---|---|---|
| `if ($cookie__bypass = "1")` | БЛОК | **БЛОК** ← дефект | ПРОПУСК |
| `if ($cookie__bypass != "")` | БЛОК | ПРОПУСК | ПРОПУСК |

⚠️ **Это не ослабление защиты.** nginx не может проверить подпись — ключ есть
только у PHP. Подделанная кука пройдёт nginx, но `Request::loadCookies()`
отбросит значение без валидной подписи, и PHP-конвейер заблокирует запрос по тем
же правилам (nginx и PHP генерируются из одних настроек). Проверено на настоящем
`Security::validateData()` (`probe-cookie-forgery.php`): подпись чужим ключом —
отброшена, сырое `1` — отброшено, мусор — отброшен. Для сравнения: в
Joomla-оригинале кука была сырой `1` и подделывалась тривиально.

⚠️ **Условие `if` требует кавычек.** `if ($cookie__bypass != "")` — верно;
`if ($cookie__bypass != )` — невалидный конфиг, nginx не стартует.

**Почему nginx вообще пропускает запрос с непроверенным токеном.** Проверка
подлинности — задача PHP: `CaptchaService::verifyToken()` обращается к API
SmartCaptcha. nginx лишь не должен мешать запросу дойти до PHP, иначе проверка
никогда не выполнится. Именно поэтому условие проверяет **наличие** параметра.

**Что сделать на сервере:** обновить пакет и перезаписать конфиг:

```bash
php yii webguard/sync-nginx
php yii webguard/doctor          # раздел 7a — привязка страницы блокировки
nginx -T | grep -n 'arg_webguard_captcha_token'
```

Ожидаемая строка: `if ($arg_webguard_captcha_token != "") {`.

---

## В логе рядом со строкой блокировки — дамп `$_GET`/`$_COOKIE` и трассировка

Симптом: в лог-файле вместо одной строки о блокировке лежит дамп всего запроса
и три строки `in .../Logger.php:103`:

```
2026-12-10 13:09:17 [48.102.3.40][-][-][info][webguard] GEOBLOCK_DE: Blocked
    in .../src/Service/Logger.php:103
    in .../src/Service/Blocker.php:112
    in .../src/Service/Blocker.php:100
2026-12-10 13:09:17 [48.102.3.40][-][-][info][application] $_GET = []
$_POST = []
$_COOKIE = [ 'advanced-frontend' => '...' ]
$_SESSION = [ 'itemsCounter' => 168 ]
```

**Это не код пакета.** Пакет пишет ровно одну строку —
`Yii::info($event . ': ' . $message, 'webguard')` (`Logger.php:103`). Остальное
добавляет сам Yii, и обе настройки — в ведении приложения:

| Лишнее | Откуда | Как убрать |
|---|---|---|
| Дамп `$_GET`, `$_POST`, `$_FILES`, `$_COOKIE`, `$_SESSION`, `$_SERVER` | `yii\log\Target::$logVars` (по умолчанию все шесть) | `'logVars' => []` **в target** |
| Строки `in .../файл.php:NN` | `traceLevel` **компонента `log`** | `'traceLevel' => 0` **в компоненте log** |

⚠️ **Главная ловушка: `traceLevel` и `logVars` задаются в разных местах.**

* `logVars` — свойство **target**'а (`yii\log\FileTarget`);
* `traceLevel` — свойство **компонента `log`** (точнее, `yii\log\Logger`,
  доступного через `Yii::$app->log`). У `yii\log\Target` такого свойства
  **нет вовсе**.

Если положить `traceLevel` внутрь target, Yii бросит
`yii\base\UnknownPropertyException: Setting unknown property:
yii\log\FileTarget::traceLevel`, и трассировка останется — ровно тот симптом,
когда «убрал, а она не убралась».

Механика: `Target::getContextMessage()` делает
`ArrayHelper::filter($GLOBALS, $this->logVars)` и добавляет результат **одной
отдельной записью** с категорией `application` на каждый пакет сообщений —
поэтому дамп выглядит как «мусор после полезной строки». Трассировка
добавляется в `Logger::log()`, когда `traceLevel > 0`.

**Решение** — «только строка о блокировке»:

```php
'components' => [
    'log' => [
        'traceLevel' => 0,                   // ← уровень КОМПОНЕНТА log
        'targets' => [
            [
                'class'      => 'yii\log\FileTarget',
                'levels'     => ['info', 'error'],
                'categories' => ['webguard'],  // только события WebGuard
                'logFile'    => '@runtime/logs/webguard.log',
                'logVars'    => [],            // ← уровень TARGET'а
            ],
        ],
    ],
],
```

⚠️ **`traceLevel` действует на все таргеты сразу.** Трассировка пишется в само
сообщение при `Logger::log()`, до фильтрации, поэтому убрать её у одного
target'а нельзя: либо `traceLevel => 0` глобально, либо свой класс target'а с
переопределённым `formatMessage()`. Это воспроизведено в
`probe-log-output.php`, секция 6.

Результат:

```
2026-12-10 13:09:17 [48.102.3.40][-][-][info][webguard] GEOBLOCK_DE: Blocked
```

`webguard/doctor` (раздел 5) теперь сам показывает действующие targets, их
`logVars`, `traceLevel` и что именно попадёт в лог.

⚠️ **`logVars` — глобальная настройка.** Задавайте `'logVars' => []` у target'а
с `'categories' => ['webguard']`, а не у всех таргетов, если дамп нужен для
отладки остального приложения.

⚠️ **Дамп содержит секреты:** идентификаторы сессий, CSRF-токены,
пользовательские данные из `$_COOKIE`/`$_SESSION`.

⚠️ **`categories` отсекает остальное.** С `'categories' => ['webguard']` в файл
не попадут ошибки приложения и пакета. Нужны и они — заведите второй target с
`'levels' => ['error', 'warning']`.

Проверка: `tests/manual/probe-log-output.php` (на настоящем yii2 2.0.49) и
`tests/manual/probe-doctor-log.php`.

### Как добавить в `webguard-php.log` User-Agent

Ловушка: `'logVars' => []` (которым убирают дамп суперглобалов) заодно убирает и
`User-Agent`, потому что он живёт в `$_SERVER`. Возвращать весь `$_SERVER`
обратно не нужно — `ArrayHelper::filter()` понимает **точечную нотацию**, и с
yii2 2.0.9 можно взять один ключ:

```php
[
    'class'      => 'yii\log\FileTarget',
    'levels'     => ['info', 'warning', 'error'],
    'categories' => ['webguard'],
    'logFile'    => '@runtime/logs/webguard-php.log',
    'logVars'    => ['_SERVER.HTTP_USER_AGENT'],   // ← только User-Agent
],
```

Результат — компактная контекст-запись рядом с событием:

```
2026-12-11 09:40:03 [-][-][-][info][webguard] GEOBLOCK_DE: Blocked
2026-12-11 09:40:03 [-][-][-][info][application] $_SERVER = [
    'HTTP_USER_AGENT' => 'Mozilla/5.0 ...'
]
```

Если `$_SERVER.HTTP_USER_AGENT` отсутствует (консольный запуск), правило молча
пропускается — пустой контекст-записи не появляется.

**Вариант 2 — User-Agent прямо в строке события** (удобнее для grep, потому что
UA оказывается на той же строке, что и событие). Свойство `prefix` target'а
перебивает штатный `[ip][user][session]`:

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
HTTP_USER_AGENT` — в CLI этого ключа нет никогда. Пакет запускает
`yii webguard/sync-nginx` из консоли, поэтому проверка обязательна.

| Что | Откуда | Где задавать |
|---|---|---|
| `[ip][user][session]` по умолчанию | `Target::getMessagePrefix()` | свойство `prefix` (с 2.0.0) |
| Один ключ `$_SERVER` | `ArrayHelper::filter()` | `logVars` с `'_SERVER.KEY'` (с 2.0.9) |

Оба варианта проверены на настоящем yii2: `probe-log-output.php`, секции 3b,
3c и 3d. Пакет требует `yiisoft/yii2 ^2.0.13`, поэтому доступны оба.

⚠️ **Не путайте с журналом в админке.** `User-Agent` уже хранится в таблице
`webguard_log` (поле `user_agent`, обрезается до 255 символов; выводится на
странице «Журнал событий»); речь здесь идёт только о файловом логе `Yii::info()`.

⚠️ **Блокировки nginx сюда не попадут.** Запрос, заблокированный на уровне
nginx, до PHP не доходит, поэтому `User-Agent` для него есть только в
`geoblock_sync_log_path` — он уже входит в `log_format webguard_block`
(`"$http_user_agent"`).

---

## PHP не пишет лог геоблока в `geoblock_sync_log_path`

Симптом: указан `geoblock_sync_log_path` (например, в удобный каталог внутри
проекта, чтобы не возиться с правами), но PHP туда ничего не пишет.

**Причина: этот путь вообще не предназначен для PHP.** Ключ попадает ровно в
одну директиву сгенерированного конфига nginx:

```nginx
access_log <geoblock_sync_log_path> webguard_block if=$webguard_log_block;
```

Файл создаёт **сам nginx** при первой подходящей записи. Если
`geoblock_sync_server = 0`, конфиг не генерируется вообще, и файла не будет ни
при каких правах доступа — менять каталог и владельца бесполезно.

**Куда PHP пишет на самом деле:**

| Куда | Что это |
|---|---|
| таблица `webguard_log` | журнал в админке, раздел «Журнал событий» |
| канал лога `webguard` | `Yii::info()`, нужен настроенный `FileTarget` |

Проверить журнал в БД:

```bash
php yii webguard/doctor        # раздел 5: таблица webguard_log
```

Чтобы события PHP попадали в **файл**, настройте штатный лог Yii:

```php
'log' => [
    'targets' => [
        [
            'class'      => 'yii\log\FileTarget',
            'levels'     => ['info', 'error'],
            'categories' => ['webguard'],
            'logFile'    => '@runtime/logs/webguard.log',
        ],
    ],
],
```

⚠️ **Права нужны пользователю nginx, а не PHP.** Для
`geoblock_sync_log_path` каталог должен быть доступен на запись процессу
nginx, иначе `nginx -t` завершится ошибкой.

⚠️ **Не кладите лог в документ-рут сайта.** Файл вроде
`frontend/web/docs/webguard-block.log` отдаётся по HTTP —
`https://<сайт>/docs/webguard-block.log` — и лог блокировок сможет скачать
любой. Проверка есть в `webguard/doctor` (раздел 7), но она работает только
там, где известен документ-рут (алиас `@webroot`); в CLI команда честно
сообщит, что проверка пропущена. Держите лог в `@runtime` или `/var/log/nginx/`.

---

## `dryRun: true`, а nginx блокирует и в журнале пусто

Симптом: в конфиге компонента стоит `dryRun => true`, ожидается «только
пишем в журнал, не блокируем». Но посетители видят страницу блокировки, а
таблица `webguard_log` пуста.

Это **два разных механизма**, и работают они независимо:

| Механизм | Что делает | Куда пишет |
|---|---|---|
| `Webguard::$dryRun` | не прерывает запрос, вместо блокировки пишет `DRYRUN_BLOCK` | `webguard_log` + канал `webguard` |
| сгенерированный конфиг nginx | `rewrite` на статическую страницу, **без** `proxy_pass` | только файл `geoblock_sync_log_path` |

**Почему nginx блокирует.** `dryRun` живёт только в PHP-конвейере; ни
`NginxSync`, ни `NginxConfigBuilder` про него не знают. Единственный гейт
записи конфигов — `geoblock_sync_server`. Если он включён, конфиги пишутся, и
nginx блокирует запросы сам.

**Почему журнал БД пуст.** Запрос, заблокированный nginx, до PHP **не
доходит**: в конфиге нет `proxy_pass`/`fastcgi_pass`, nginx отдаёт готовый
HTML. Значит `Webguard::guard()` не выполняется и записи в `webguard_log` быть
не может в принципе — блокировка видна только в файле:

```bash
tail -f /var/log/nginx/webguard-block.log
```

**Решение.** Для чистого dry-run выключите синхронизацию:

```php
'webguard' => [
    'class'   => '\alexdotby\webguard\Webguard',
    'dryRun'  => true,
],
'params' => ['webguard' => ['geoblock_sync_server' => 0]],
```

`webguard/doctor` предупреждает о таком сочетании в разделе 7 и добавляет
его в список проблем.

⚠️ **Пустой журнал при `dryRun` — не всегда поломка.** Событие
`DRYRUN_BLOCK` пишется только когда сработало бы какое-то правило. Если все
правила выключены (рекомендованный первый шаг), журнал пуст by design.

---

## Выключил раздел в настройках, а nginx всё равно блокирует

Симптом: в настройках выставлено `geoblock_enabled = 0` (или
`whitelist_enabled = 0`, или `blacklist_enabled = 0`), PHP-блокировка при этом
действительно не срабатывает, но nginx продолжает блокировать запросы — то
есть посетитель видит страницу блокировки.

Причина: генератор nginx **не читал главные выключатели разделов**. В
PHP-конвейере эти флаги проверяются первым делом:

| Флаг | Где проверяется в PHP |
|---|---|
| `geoblock_enabled` | `GeoblockGuard::check()` |
| `whitelist_enabled` | `WhitelistGuard::check()` |
| `blacklist_enabled` | `BlacklistGuard::checkIp()/checkUrl()` |

а `NginxConfigBuilder::options()` их не запрашивал вовсе, поэтому `map` по
странам и `if`, поднимающий `$webguard_block`, генерировались **безусловно**.
PHP и nginx расходились: выключенный в настройках раздел продолжал работать
на уровне nginx. Проверялось на `geoblock_mode = whitelist`: при
`geoblock_enabled = 0` конфиг был байт в байт таким же, как при `= 1`.

Дефект унаследован от Joomla-плагина: в `helpers/nginxsync.php` оригинала
`geoblock_enabled` тоже не читается (в отличие от `helpers/geoblock.php`).

**Решение.** Генератор учитывает главные выключатели:

* `geoblock_enabled = 0` → блок `map ... $webguard_geo_block` не генерируется,
  и условие `if ($webguard_geo_block = 1)` в location тоже отсутствует;
* `whitelist_enabled = 0` → не генерируются ни `geo $webguard_ip_whitelist`,
  ни карты Referrer/URL белого списка, ни условия их пропуска (включая UTM);
* `blacklist_enabled = 0` → не генерируются карты и условия чёрного списка.

Состояние выключателей теперь видно в шапке конфига:

```
# Geo blocking: DISABLED (geoblock_enabled = 0)
# Whitelist: DISABLED (whitelist_enabled = 0)
# Blacklist: enabled
```

Порядок действий:

```bash
php yii webguard/sync-nginx      # перезаписать конфиги
php yii webguard/doctor          # раздел 4 покажет действующие значения
```

⚠️ **Проверьте, что задумано именно это.** Если вы выключали
`geoblock_enabled`, но блокировка по странам нужна, её придётся включить
обратно: раньше nginx работал «сам по себе» и это маскировало выключенный
раздел.

Проверки: `tests/manual/probe-master-switches.php` (все три выключателя),
`tests/manual/probe-config-coherence.php` (в каждой комбинации выключателей
каждая переменная `$webguard_*` определена — иначе nginx не стартует с
`unknown variable`).

---

## Страница блокировки отдаёт 404

Симптом: PHP-блокировка работает, а при блокировке на уровне nginx вместо
страницы «Подтвердите, что вы не робот» приходит 404. Файл при этом создан,
и `yii webguard/sync-nginx` отчитался об успехе.

Причина: `rewrite` только **меняет URI**, а файл nginx ищет относительно
`root` вашего `server{}`. Если вычисленный путь и URI расходятся, файл не
находится.

Дефект имел две последовательные причины — обе устранены.

**1. Неверный путь при запуске из CLI (до `712634b`).** Алиас `@webroot`
ставит только `yii\web\Application`, поэтому в консоли он пуст. Путь
собирался от каталога conf-файла как `<confDir>/webguard/`, и при
`geoblock_sync_conf_path = /etc/nginx/webguard/webguard-blocked.auto.conf`
получалось

```
/etc/nginx/webguard/webguard/webguard-blocked.html   ← лишний подкаталог
```

Из админки (web-запрос, `@webroot` известен) файл ложился правильно —
отсюда «в браузере работает, а после cron перестало».

**2. `alias` вместо `root` (версия с `c0dab05`).** Промежуточное решение
привязывало файл директивой `alias`. Оно нерабочее: в location, где URI был
переписан `rewrite`'ом, nginx **запрещает** `alias`:

```
[alert] "alias" cannot be used in location "/webguard-blocked.html"
        where URI was rewritten
```

Проверка в `ngx_http_map_uri_to_path()` (`ngx_http_core_module.c`):

```c
if (alias && (!r->valid_location || r->uri_changed)) { /* alert, return NULL */ }
```

У `root` такого ограничения нет — поэтому генерируется `root`.

**Решение (начиная с версии с `location = <uri> { root ...; }`).**
Генератор теперь привязывает URI к файлу явно, поэтому `root` сайта на
отдачу страницы не влияет, а запуск из cron безопасен:

```nginx
location = /webguard-blocked.html {
    root "/etc/nginx/webguard";
}
```

⚠️ **Именно `root`, а не `alias`.** В location, где URI был переписан
(`rewrite`), nginx запрещает `alias` и пишет в лог `[alert] "alias" cannot be
used in location "/webguard-blocked.html" where URI was rewritten` — страница
при этом отдаёт 404. Проверка в `ngx_http_map_uri_to_path()`
(`ngx_http_core_module.c`):

```c
if (alias && (!r->valid_location || r->uri_changed)) { /* alert */ }
```

У `root` такого ограничения нет. Обязательный инвариант:
`blockHtmlPath` = `blockHtmlRoot` + `blockHtmlUri`.

Проверка:

```bash
php yii webguard/doctor          # раздел 7a: «Страница блокировки (URI -> файл)»
```

Раздел `7a` должен показать `[ok]` напротив строк с `location`, `root` и
согласованностью пути. Если там `[!!]`, значит конфиг на сервере старый —
перезапишите его:

```bash
php yii webguard/sync-nginx --files-only
php yii webguard/sync-nginx
```

Если ранее в конфиге был `alias` (промежуточная версия), он будет распознан
как проблема: перезапись конфига заменяет его на `root`.

Если страница блокировки всё ещё 404, проверьте, что `blocked`-файл
подключён **на уровне `server{}`**, а не внутри `location{}`: в новом конфиге
есть блок `location{}`, и nginx в ответ на вложение скажет
`"location" directive is not allowed here`.

Где лежит HTML-файл, задаёт ключ `webroot` (по умолчанию пусто — рядом
с conf-файлом). Задавать его не обязательно.

---

## `unknown "webguard_geo_block" variable`

`maps`-конфиг не подключён раньше `blocked`-конфига. Переменные
`$webguard_*` объявляются через `map` в `http{}`, поэтому порядок включения
имеет значение: сначала `include` для maps, затем — для blocked.

---

## Настройки из `params` не применяются

### Причина 1: оверрайд в БД

`Settings::all()` накладывает строки таблицы `webguard_setting` **поверх**
`params`, поэтому значение, сохранённое в админке, перебивает файл. Проверено:
`params` = 451, в таблице `418` → `Settings` отдаёт **418**.

```
     ВНИМАНИЕ: в БД 1 оверрайд(ов) — они ПЕРЕБИВАЮТ params:
       block_http_status = 418
```

Удалить: в админке (сохранить значение из `params`) либо

```sql
DELETE FROM webguard_setting WHERE `key` = 'block_http_status';
```

затем `php yii webguard/clean --cache-only`.

### Причина 2: кэш

Кэш оверрайдов зависит от `params` (ключ включает отпечаток defaults), поэтому
после правки значение применяется сразу. Но если запись осталась от версии
**до 1.0.1** (ключ был константой с бесконечным TTL), кэш надо сбросить:

```bash
php yii webguard/clean --cache-only
```

⚠️ Именно `clean`, не `flush-bot-cache`:

| Команда | Сбрасывает кэш настроек |
|---|---|
| `webguard/clean --cache-only` | ✅ да |
| `webguard/clean` | ✅ да |
| `webguard/clean/flush-bot-cache` | ❌ нет, только кэш ботов |

Маршрут именно `webguard/clean/flush-bot-cache`: `flushBotCache` — это
действие `CleanController`. Сокращённый `webguard/flush-bot-cache` не
существует и вернёт `Unknown command`.

### Причина 3: `array_merge` затёр ключ

`array_merge` перезаписывает одинаковые ключи — побеждает **последний**
массив. Вложенные массивы не сливаются:

```php
$common = ['webguard' => ['geoblock_enabled' => 1]];
$local  = ['webguard' => ['block_http_status' => 451]];

array_merge($common, $local);
// ['webguard' => ['block_http_status' => 451]]
//   geoblock_enabled ПОТЕРЯН
```

### Причина 4: файл не подключён

Проверьте, что `params-local.php` реально читается в точке входа. В шаблоне
advanced: `frontend/web/index.php` и `yii` — через `ArrayHelper::merge(...)`,
`console/config/main.php` — через `array_merge(require ...)`.

Проверка без пакета:

```bash
php -r 'require "vendor/autoload.php"; require "vendor/yiisoft/yii2/Yii.php";
  $c = require "console/config/main.php";
  var_dump(isset($c["params"]["webguard"]),
           array_keys((array)($c["params"]["webguard"] ?? [])));'
```

### Как убедиться, что `params` подхватились

Раздел 4 в `doctor`:

```
4. Настройки
   [ok]   params['webguard'] задан: ключей 2
     переопределяют дефолты: 2 ключ(ей)
       geoblock_enabled = 1
       block_http_status = 451
   [ok]   итоговых ключей настроек: 67
   [ok]   block_http_status = 451        <- применено
     в webguard_setting нет оверрайдов — действуют params и дефолты
     кэш оверрайдов актуален (ключ зависит от params)
```

⚠️ **Счётчик ключей ничего не доказывает**: 67 ключей получаются и без
`params` — это дефолты пакета. Смотрите на строку `params['webguard'] задан`
и на список переопределённых ключей.

Неизвестные ключи (опечатки) игнорируются с записью в `Yii::warning`
по каналу `webguard` — мёртвых настроек не создаётся.

---

## Ошибка при блокировке (500 вместо страницы блокировки)

До версии 1.0.1 `Logger::event()` вызывал `setAttributes()` вне `try/catch`.
Этот метод обращается к схеме таблицы (`ActiveRecord::attributes()` →
`getTableSchema()`), поэтому при невыполненной миграции бросал
`InvalidConfigException: The table does not exist: {{%webguard_log}}` — и
первое же событие отдавало 500 вместо страницы блокировки.

Исправлено; но журнал без таблицы не ведётся, поэтому выполните миграции:

```bash
php yii migrate --migrationPath=@vendor/alexdotby/yii2-webguard/src/migrations
```

---

## `vendorPath` и нестандартный `basePath`

По умолчанию Yii считает, что vendor лежит в `basePath/vendor`. В консольном
конфиге `'basePath' => dirname(__DIR__)` (каталог `console/`) это даёт
`console/vendor` — неверный путь, `vendor/yiisoft/extensions.php` не
загрузится и алиасы расширений не появятся.

В шаблоне advanced решено в `common/config/main.php`:

```php
return [
    'vendorPath' => dirname(dirname(__DIR__)) . '/vendor',
];
```

Пакет регистрирует свой алиас сам (`Webguard::registerAlias()`), но
`vendorPath` стоит указать: от него зависят и другие расширения.

---

## Диагностика медленных запросов

`botdetect` выполняет reverse DNS (до 5 с) и WHOIS (внешний процесс).
Держите включённым negative cache; под нагрузкой вынесите проверку в nginx —
сгенерированные конфиги умеют это делать (`geoblock_sync_bots`).
