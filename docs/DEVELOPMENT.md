# Разработка

Всё, что нужно при доработке пакета: структура, контракты, совместимость
с PHP 7.1, тесты, отличия от Joomla-плагина.

---

## Структура

```
yii2-webguard/
├─ composer.json
├─ config/webguard.php              # ВСЕ дефолты — единый источник правды
└─ src/
   ├─ Webguard.php                  # bootstrap + конвейер проверок
   ├─ Contract/GuardInterface.php
   ├─ Dto/RequestContext.php        # иммутабельный контекст вместо массива $_SERVER
   ├─ Factory/ContextFactory.php
   ├─ Guard/
   │  ├─ BaseGuard.php              # blockOrCaptcha()
   │  ├─ WhitelistGuard.php         # _bypass-кука, UTM, IP, Referrer, URL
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
   ├─ Model/WebguardLog.php
   ├─ Dto/                          # RequestContext, CustomRuleContext
   ├─ Guard/                        # guard-ы конвейера, вкл. CustomRuleGuard
   ├─ Console/                      # CleanController, SyncNginxController,
   │                                #   DoctorController, LogController
   ├─ migrations/
   └─ messages/{ru-RU,en-US}/alexdotby/webguard.php
```

---

## Кастомные правила

`CustomRuleGuard` — восьмой, последний шаг конвейера. Проверяется после
проверки ботов, потому что использует её результат: `is_bot_verified`
читается из `BotCache`, куда вердикт положил `BotdetectGuard`.

Правило сработало → `CUSTOM_<ИМЯ>`. Имя ограничено 23 символами: колонка
`event` вмещает 30, а префикс `CUSTOM_` занимает 7.

Два вида правил: декларативные массивы условий (`custom_rules`) и коллбеки
(`custom_rules_callbacks`). Коллбеки не сериализуются в JSON, поэтому живут
только в файле конфига.

Подробности: [CUSTOM-RULES.md](CUSTOM-RULES.md).

---

## Контракт guard'а

`GuardInterface::check()` возвращает `bool`, и это не косметика:

| Возврат | Смысл |
|---|---|
| не возвращает (`Blocker` → `Yii::$app->end()`) | запрос прерван блокировкой |
| `true` | запрос разрешён, конвейер останавливается (белый список) |
| `false` | проверка пройдена, идём к следующей |

Возврат `void` был бы неверен: правило белого списка — это не «ничего не
произошло», а решение пропустить запрос.

---

## Регистрация сервисов

`Yii::$container->get()` создаёт **новый** экземпляр на каждый вызов, если
класс не зарегистрирован как singleton. Поэтому `Webguard::bootstrap()`
регистрирует все сервисы через `setSingleton()`.

Без этого `Logger`, сконфигурированный в `guard()`, был бы не тем объектом,
который получают guard'ы и `Blocker` — события уходили бы без IP и URL.

Если сервис уже определён приложением, он не переопределяется: реализации
можно точечно подменять через `container.definitions`.

---

## i18n

Категория переводов — `alexdotby/webguard`. `PhpMessageSource` строит путь
как `<basePath>/<lang>/<категория>.php`, поэтому файлы лежат вложенно:
`src/messages/ru-RU/alexdotby/webguard.php`.

Источник регистрируется автоматически в `Webguard::registerTranslations()`
(документация `yii\i18n\I18N::$translations` прямо предусматривает это для
расширений), так что `Yii::t()` работает сразу. Если приложение уже настроило
эту категорию, она не переопределяется.

```php
echo Yii::t('alexdotby/webguard', 'Доступ ограничен.');
```

Добавление языка — файл `src/messages/<lang>/alexdotby/webguard.php`
с массивом `['оригинал' => 'перевод']`.

---

## Совместимость с PHP 7.1

Код переписан под 7.1.33: убраны все конструкции 7.2+/8.x.

| Было (PHP 8) | Стало (PHP 7.1) |
|---|---|
| промоушен в конструкторе | обычные свойства + присваивание |
| `readonly`-свойства | приватные поля + геттеры (`RequestContext`) |
| `never` | `@return void` + `Yii::$app->end()` |
| union-типы | без объявления типа, тип в `@return` |
| `mixed` | без объявления типа |
| nullable-типы в свойствах | без типа, `null` по умолчанию |
| типизированные свойства (78 шт.) | без типов, типы в PHPDoc |
| `?->` (nullsafe) | явные проверки `!== null` |
| `match` | `if` / `switch` |
| `str_contains` / `str_starts_with` / `str_ends_with` | `strpos(...) !== false` / `strpos(...) === 0` / `substr()` |
| стрелочные функции `fn()` | обычные замыкания |
| `??=` | явное присваивание |
| `catch (E)` без переменной | `catch (E $e)` |
| запятая после закрывающего heredoc-маркера | значение сначала в переменную |

Что **можно** и используется (проверено на 7.1.33): nullable-типы параметров,
`void`, `iterable`, `[$a, $b] = ...`, множественный `catch (A | B $e)`,
видимость констант класса, `finally`, `Closure::fromCallable`.

Три места, где 7.1 вела себя неожиданно:

1. **Запятая после закрывающего heredoc-маркера — ошибка** (PHP 7.3+).
   Проявилось в `config/webguard.php`; многострочные значения присваиваются
   переменным до массива.
2. **`array_merge(null, [...])` молча возвращает `null`** — из-за потерянного
   `<?php` в конфиге тесты падали с `TypeError`, хотя `php -l` был чист.
3. **Интерфейс без возвращаемого типа + реализация с `: bool` — допустимо**,
   обратное (убрать тип у наследника) — fatal error. Это определило сигнатуру
   `GuardInterface::check()`.

### Почему такие constraint'ы

**`yiisoft/yii2: ^2.0.13`.** Все API, которые использует пакет
(`Request::$ipHeaders`, `Request::$trustedHosts`, `Container::setSingleton`,
`TagDependency::invalidate`, `getModule/setModule`) есть уже в 2.0.13.
Единственное расхождение — `yii\web\Cookie::$sameSite` (появился в 2.0.21),
поэтому `BypassCookie` проверяет поддержку в рантайме и при необходимости
формирует `Set-Cookie` вручную.

**`yiisoft/yii2-httpclient: ^2.0.6`.** Ограничение держится низким, чтобы
пакет ставился на проекты с зафиксированной старой версией. Ранее стояло
`^2.0.16` из-за бага в `Response::getIsOk()`: до 2.0.16 метод использовал
`strncmp('20', $statusCode, 2)` и считал успешными только 200–209. Теперь
`CaptchaService::isSuccessfulResponse()` проверяет диапазон 2xx сам.
Версии 2.0.0–2.0.5 отсечены: в них не было каталога `src/`.

**`symfony/process: ^3.4 || ^4.0 || ^5.0 || ^6.0 || ^7.0`.** Команда
передаётся массивом аргументов (`new Process(['whois', $ip])`) — безопаснее
строки с шеллом. Поддержано во всех ветках начиная с 3.4: в 3.4–6.x
конструктор принимает строку или массив, в 7.x массив стал единственным
вариантом.

Проверено на реальных зависимостях:

| Версия | Проверка |
|---|---|
| yii2 2.0.18 | полный прогон: автозагрузка, cookie, bootstrap, i18n, миграции на sqlite |
| yii2 2.0.13, 2.0.49.4 | статическая сверка API по исходникам |
| httpclient 2.0.6, 2.0.10 | установка и работа при зафиксированной версии |
| symfony/process 3.4.47, 4.4.44 | **запуск кода пакета**: массив аргументов, таймаут, коды возврата |
| symfony/process 5.x/6.x/7.x | сверка API по исходникам |

---

## Тесты

```bash
composer install
vendor/bin/phpunit --configuration tests/phpunit.xml
```

Без composer (на голом PHP 7.1):

```bash
php tests/manual/run-tests.php        # 28 юнит-тестов
php tests/manual/smoke-priority.php   # 12 проверок приоритетов конвейера
php tests/manual/smoke-nginx.php      # 46 проверок генератора nginx
php tests/manual/probe-webroot.php    # 7 проверок «путь внутри веб-корня»
php tests/manual/probe-blockuri.php   # 4 сценария привязки URI->файл (root)
php tests/manual/probe-doctor-binding.php  # 6 проверок раздела 7a в doctor
php tests/manual/probe-live-case.php  # пути боевой конфигурации (Plesk)
php tests/manual/probe-master-switches.php  # 3 главных выключателя разделов
php tests/manual/probe-config-coherence.php # связность переменных при любых флагах
php tests/manual/probe-dryrun.php     # что делает и чего НЕ делает dryRun
php tests/manual/probe-doctor-dryrun.php # предупреждение dryRun + nginx в doctor
php tests/manual/probe-dryrun-geo.php # dryRun + гео: пустая страна и причины
php tests/manual/probe-context-country.php # чтение кода страны из $_SERVER
php tests/manual/probe-usersconfig.php # разбор боевого params-local.php владельца
php tests/manual/probe-doctor-log.php # диагностика лог-таргетов в doctor
python tests/manual/check-imports.py  # забытые use (fatal error в рантайме)
python tests/manual/check-php71.py    # синтаксис PHP 7.2+ и потеря <?php
```

Отдельно — проба на НАСТОЯЩЕМ yii2 (фреймворк качается, в репозиторий не
кладётся, ~19 МБ; каталог в `.gitignore`):

```bash
python tests/manual/fetch-yii2.py     # однократно: кладёт yii2 в tests/manual/vendor-yii2/
php tests/manual/probe-log-output.php # logVars/traceLevel/categories/UA на реальном Target
php tests/manual/probe-bypass-cookie.php # подпись куки _bypass (encodeValue)
php tests/manual/probe-block-log.php  # журнал блокировок: структура конфига
php tests/manual/probe-nginx-errorlog.php # обнаружение провалившегося reload
php tests/manual/probe-doctor-blocklog.php # раздел 7b в doctor
php tests/manual/probe-arg-flag.php   # GET-параметры: наличие vs '= 1'
php tests/manual/probe-cookie-value.php   # какое значение куки _bypass уходит браузеру
php tests/manual/probe-cookie-forgery.php # подделанная кука отбрасывается PHP
```

### Стенд на настоящем nginx

Часть поведения nginx нельзя проверить по коду: `access_log`, наследование
директив, сопоставление GET-параметров и `nginx -s reload` ведут себя
контринтуитивно. Для таких случаев есть стенд на настоящем nginx
(Windows-сборка):

```bash
python tests/manual/nginx-lab/probe-nginx-log.py
python tests/manual/nginx-lab/probe-arg-flag.py
python tests/manual/nginx-lab/probe-captcha-bypass.py
python tests/manual/nginx-lab/probe-cookie-nginx.py
```

Он поднимает nginx на портах 8081-8090 и проверяет то, что иначе пришлось бы
принимать на веру:

* **файл `access_log` создаёт сам nginx** — при старте рабочего процесса и при
  `nginx -t`. Поэтому пустой файл журнала НЕ доказывает, что записей не было:
  он появляется пустым до первого запроса. Проверку пришлось ставить дважды —
  файла нет → старт → файл есть, 0 байт;
* **`nginx -s reload` возвращает код 0 при неприменимом конфиге**: `nginx -t`
  падает (код 1), а reload отвечает успехом, рабочий процесс пишет `emerg` в
  `error.log` и продолжает работать по СТАРОЙ конфигурации. Именно это давало
  «блокировка работает, а журнал пуст»;
* **вложенный `access_log` отменяет унаследованный.** Проверка уберегла от
  регресса: перенос строки внутрь `location` страницы блокировки выглядел
  логичным решением, но замер показал, что блокировки тогда исчезают из
  основного журнала сайта (наш 1 + сайта 1 → наш 1, сайта 0). Правка была
  откачена, а причина в комментарии `blockPageLocation()`;
* **`access_log` открывается рабочим процессом**, а не `nginx -t`. Файл,
  созданный проверкой от пользователя CLI, рабочему процессу недоступен;
* **GET-параметр сопоставляется по-разному**: `if ($arg_x = 1)` не пропускает
  `?x=google`, а `if ($arg_x != "")` пропускает; при этом `if ($arg_x)` считает
  ложью и пустую строку, и `"0"`, а PHP сравнивает с `''`. Именно `!= ""` —
  единственная форма, совпадающая с PHP. Здесь воспроизведён боевой дефект:
  пройденная капча не разблокировала сайт, потому что токен SmartCaptcha —
  длинная строка, а условие требовало `= 1`;
* **кука `_bypass` в браузере — это ПОДПИСЬ, а не `1`.** `probe-cookie-value.php`
  печатает настоящее значение от `Security::hashData()` (~100 символов) в
  `out/cookie-value.json`, а `probe-cookie-nginx.py` подаёт его настоящему nginx.
  Значение не хардкодится намеренно: иначе проба проверяла бы выдуманную строку
  вместо того, что реально приходит в браузер. `= "1"` подпись не пропускает —
  поэтому nginx «не видел» куку. Отдельно `probe-cookie-forgery.php` показывает
  на настоящем `Security::validateData()`, что подпись чужим ключом, сырое `1` и
  мусор отбрасываются: ослабление условия в nginx защиту не снимает, потому что
  подпись проверяет PHP.

Почему отдельный скрипт: проверяется поведение `yii\log\Target`
(`getContextMessage()`, `filterMessages()`) на настоящем фреймворке, а не на
имитации — иначе проба подтверждала бы мои же догадки. Скачивание сделано на
Python, потому что Windows-curl в этой среде падает с
`schannel: AcquireCredentialsHandle failed`.

Отдельно покрыты:

* CIDR IPv4/IPv6, включая `/25`, несовпадение семейств и битый ввод;
* маски URL — вхождение против заякоренного wildcard (семантика совпадает
  с генератором nginx, иначе PHP и nginx блокировали бы разное);
* приоритеты в сгенерированном конфиге: URL-blacklist **после** IP-whitelist,
  self-exclusion **после** фиксации `log_block`;
* приоритеты конвейера: URL из белого списка снимает URL-блокировку,
  URL-чёрный список блокирует даже белый IP, кука `_bypass` пропускает всё,
  UTM и Referrer ставят куку, IP-правило — нет, гео пропускает роботов;
* `doctor` предупреждает, если путь для конфигов nginx оказался внутри
  веб-корня (такой файл отдаётся по HTTP). Проверка не должна ложно
  срабатывать на похожие префиксы (`/web` против `/web2`) и обязана молчать,
  когда веб-корень неизвестен — это и покрывает `probe-webroot.php`;
* страница блокировки получает собственный `location = <uri> { root ...; }`,
  поэтому `root` сайта на её отдачу не влияет, а файл может лежать вне
  `document root`. Используется именно `root`: `alias` в location, где URI был
  переписан `rewrite`'ом, nginx запрещает (alert в логе + 404). Обязательный
  инвариант — `blockHtmlPath` = `blockHtmlRoot` + `blockHtmlUri`.
  `probe-blockuri.php` проверяет 4 сценария (CLI без `@webroot`, CLI с явным
  `webroot`, web-запрос, `confPath` внутри веб-корня), отсутствие `alias`,
  инвариант пути и то, что `@webroot` вообще НЕ влияет на размещение
  (иначе админка и cron писали бы файл в разные места);
  `probe-doctor-binding.php` — что раздел 7a читает РЕАЛЬНЫЙ файл конфига и
  ловит устаревший (без `location`, либо с запрещённым `alias`), а не
  подтверждает сам себя;
* `probe-live-case.php` фиксирует боевую конфигурацию Plesk (`confPath` =
  `.../frontend/config/webguard/…`, файл рядом с ним) и проверяет, что файл
  НЕ переезжает при заданном `webroot`. Проба появилась после реальной
  регрессии: код дописывал `/webguard` к `webroot`, уже указывающему на
  каталог `webguard`, и путь превращался в `.../webguard/webguard/…`.
  Ключ `webroot` означает ровно каталог для файла, без добавления сегментов;
* `probe-master-switches.php` проверяет, что генератор уважает ГЛАВНЫЕ
  выключатели разделов (`geoblock_enabled`, `whitelist_enabled`,
  `blacklist_enabled`) — иначе выключенный в настройках раздел продолжает
  блокировать на уровне nginx, хотя PHP его уже пропускает. Дефект был
  унаследован от Joomla-плагина;
* `probe-config-coherence.php` собирает конфиги при всех комбинациях
  выключателей и проверяет, что каждая упомянутая переменная `$webguard_*`
  где-то определена (`map` / `geo` / `set`). Иначе nginx не стартует с
  `unknown "webguard_..." variable` — особенно когда `map` гео-блокировки
  больше не генерируется;
* `probe-dryrun.php` проверяет границы режима dryRun, вызывая НАСТОЯЩИЕ
  методы (`Webguard::dryRunPass`, `WhitelistGuard::check`) через рефлексию,
  а не их копии: копия проверяла бы сама себя. Покрыто: dryRun не управляет
  генерацией nginx; nginx отдаёт страницу блокировки без `proxy_pass`, то
  есть без запуска PHP (поэтому в журнале БД таких блокировок нет); dryRunPass
  не теряет причину `BLACKLIST_URL`, когда белый список пропустил бы запрос;
  dry-run не ставит куку `_bypass` и не пишет `WHITELIST_*`; обычный режим
  при этом не сломан;
* `probe-doctor-dryrun.php` — предупреждение в doctor о сочетании
  `dryRun = true` и `geoblock_sync_server = true`, включая отсутствие ложных
  срабатываний и работу без объявленного компонента;
* `probe-context-country.php` — чтение кода страны. Коллекция заголовков Yii
  видит ТОЛЬКО `$_SERVER`-переменные с префиксом `HTTP_`, поэтому значение из
  `fastcgi_param GEOIP_COUNTRY_CODE` (без префикса) до неё не доходит.
  Проба фиксирует все три написания ключа и служит защитой от повторной
  регрессии: Joomla-оригинал читал `$_SERVER` напрямую, и это поведение
  обязано сохраниться;
* `probe-dryrun-geo.php` — гео-правило в dry-run: пустая страна даёт
  `DRYRUN_NO_COUNTRY`, `missing_action = deny` — `DRYRUN_BLOCK`, определённая
  страна из чёрного списка — тоже `DRYRUN_BLOCK`, и ни один из случаев не
  блокирует запрос;
* `probe-usersconfig.php` — боевые параметры владельца (`geoblock_preset =
  cis_border`, `geoblock_header_key = HTTP_X_GEO_COUNTRY`, лог внутри
  `frontend/web/docs`). Проба зафиксировала, что `geoblock_sync_log_path`
  используют только `DoctorController`, генератор nginx и docblock —
  PHP в этот файл не пишет. Здесь же проверяется, что ключ
  `webroot` НЕ подменяет документ-рут: иначе `doctor` даёт ложное
  срабатывание на конфиги в `frontend/config/webguard` и одновременно не
  замечает реально открытый по HTTP лог;
* `probe-bypass-cookie.php` — подпись куки `_bypass`. Вызывает НАСТОЯЩИЕ
  `BypassCookie::encodeValue()` и `buildSetCookieHeader()` через рефлексию, а
  результат читает настоящим `Security::validateData()` — то есть повторяет
  `Request::loadCookies()`. Покрыто: ручная ветка (yii < 2.0.21) даёт значение,
  которое Yii больше не отбрасывает; `Max-Age` выводится и при `ttl = 0`;
  при `enableCookieValidation = false` значение остаётся простым `'1'`.
  Проба появилась после реального дефекта: кука терялась при каждом чтении, и
  посетитель после `CAPTCHA_OK` снова получал блокировку. Ветка для новых yii
  это скрывала, поэтому нужен тест именно на ручную ветку.
* `probe-block-log.php` — структура журнала блокировок: ровно одна строка
  `access_log` на уровне `server{}`, отсутствие её внутри `location` страницы
  блокировки, совпадение имени `$webguard_log_block` с объявлением, полное
  исчезновение директив при `geoblock_sync_log_blocks = 0`. Отдельная
  проверка стережёт регресс: `access_log` внутри location отменяет
  унаследованный, и блокировки пропадают из журнала сайта;
* `probe-nginx-errorlog.php` — распознавание провалившегося reload по
  `error.log`. Проверяет то, что легко сломать: старые ошибки не выдаются за
  новые (метка снимается до reload), отказы чужих сайтов не принимаются за
  наши, `[warn]` не считается провалом, ротация журнала не ломает смещение.
  Здесь же нашлась ловушка: `filesize()` кэшируется PHP на время запроса, и
  без `clearstatcache()` метка оставалась старой — каждая синхронизация
  объявляла бы reload провалившимся.
* `probe-doctor-blocklog.php` — раздел 7b команды `doctor` на временном
  каталоге: логирование выключено, файла нет, файл пуст, путь пуст, каталога
  нет, конфиг новее журнала. Проба проверяет не только текст, но и то, что
  раздел НЕ выдаёт проблем там, где их нет: пустой файл — нормальное
  состояние, а не поломка.
* `probe-log-output.php` (секции 3b-3d) — как вернуть в лог `User-Agent`,
  который пропадает вместе с `'logVars' => []`. Показано, что `logVars`
  понимает точечную нотацию (`'_SERVER.HTTP_USER_AGENT'` даёт один ключ вместо
  всего суперглобала) и что колбэк `prefix` ставит UA в саму строку события.
  Отдельно проверена консоль, где `HTTP_USER_AGENT` не существует: правило
  `logVars` молча пропускается, а колбэк с `isset()` не даёт предупреждений.
  Проба нашла и собственную ошибку: имя лог-файла считалось через
  `serialize($targetConfig)`, а конфиг с замыканием в `prefix` роняет
  `serialize()` — «Serialization of 'Closure' is not allowed».
* `probe-arg-flag.php` — согласие nginx и PHP на «пустой» GET-параметр. Сверяет
  `RequestContext::param()` (настоящий класс) с двумя формами условия nginx на
  пограничных значениях: отсутствие, пустое, `"0"`, `"google"`, `"1"`, пробелы.
  Показывает, что форма из Joomla-эталона `if ($arg_x)` расходится с PHP на
  `"0"` (в nginx и пустая строка, и `"0"` — ложь), а `!= ""` совпадает везде.
  Отдельно стережёт, что кука `_bypass` осталась строгой (`= "1"`): ослабление
  до `!= ""` пропустило бы любую непустую подделанную куку.

`check-php71.py` — не формальность: он ловит то, что `php -l` пропускает.
Им найдены два дефекта: `config/webguard.php` без открывающего `<?php`
(линтер молчит, `require` возвращает `1` вместо массива) и запятая после
закрывающего heredoc-маркера.

---

## Отличия от Joomla-плагина

| Joomla 2.5 | Yii2 |
|---|---|
| `onAfterInitialise()` | `BootstrapInterface` → `EVENT_BEFORE_REQUEST` |
| `JRegistry $params` | `Settings` (дефолты + БД + `TagDependency`) |
| массив `$ctx` из `$_SERVER` | `RequestContext` + `ContextFactory` |
| `JFactory::getApplication()->isAdmin()` | `except` по pathInfo + `isConsoleRequest` |
| колбэки + `echo` + `jexit()` | `Blocker` → `Yii::$app->response` + `end()` |
| `#__advanced_webguard_cache` | `Yii::$app->cache` + `TagDependency` |
| `insertObject()` в лог | AR-модель `WebguardLog` |
| `mt_rand(1,100)`-очистка | команда `webguard/clean` в cron |
| `file_get_contents` + `stream_context` | `yii\httpclient\Client` |
| `exec('sudo nginx -t')` из web | `symfony/process` из CLI |
| `shell_exec('whois ...')` | `Process` с таймаутом |
| XML `<config><fields>` | поля `config/webguard.php` (админка удалена) |
| `onExtensionAfterSave` + `params_hash` | `Settings::EVENT_AFTER_SAVE` |
| `.ini` языковые файлы | `Yii::t('alexdotby/webguard', ...)` |
| `JPATH_SITE` | `Yii::getAlias('@webroot')` |

Не перенесён мёртвый код: `Blacklist::check()`,
`buildBlockResponsePayload()`, сравнение `params_hash`, а также расхождения
дефолтов XML ↔ код — теперь дефолт объявлен один раз в `config/webguard.php`.

---

## Подводные камни

1. **Заголовок страны подделываемый.** Guard читает
   `X-Geoip-Country-Code`, который должен ставить только ваш nginx.
   Если приложение доступно напрямую, geoblock обходится одним заголовком.
2. **`Request::$trustedHosts` обязателен** за прокси — иначе `getUserIP()`
   вернёт подделанный `X-Forwarded-For`.
3. **`Yii::$app->end()` внутри `EVENT_BEFORE_REQUEST`** корректен: response
   отправляется один раз. Не вызывайте `send()` перед `end()`.
4. **Исключения — по pathInfo**, не по route: на этом событии маршрут не
   разрешён.
5. **DNS/WHOIS медленные.** Reverse DNS до 5 с, WHOIS — внешний процесс.
   Держите negative cache; под нагрузкой вынесите `botdetect` в nginx.
6. **Персональные данные.** Журнал хранит IP/UA/Referer — задайте
   `logger_db_ttl` и анонимизируйте выгрузки.
7. **Порядок проверок менять нельзя** без пересмотра приоритетов в
   `NginxConfigBuilder::bypassLogic()` — иначе nginx и PHP разойдутся.
8. **`geoip_var` настраивается.** В плагине переменная была захардкожена
   (`$geoip2_data_country_code`); здесь задаётся под вашу сборку nginx.
9. **Настройки не хранят в `vendor/`.** Composer перезаписывает пакет.
10. **`controllerNamespace` в `Module::init()`** задаётся **до**
    `parent::init()`: иначе `yii\base\Module::init()` подставит свой
    `...\controllers`, и админка будет отдавать 404.
