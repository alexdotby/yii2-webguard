<?php

/**
 * Ядро WebGuard — аналог системного плагина plg_system_advanced_webguard.
 *
 * Точка входа — EVENT_BEFORE_REQUEST: событие срабатывает после инициализации
 * приложения, но до разрешения маршрута и запуска контроллера, что совпадает
 * по семантике с onAfterInitialise в Joomla (самый ранний хук плагина).
 *
 * Порядок проверок сохранён 1:1 — он принципиален, так как отличает
 * URL-блокировку чёрного списка (приоритетнее белого IP) от белого списка:
 *
 *   1. кука _bypass                       → пропуск (независимо от whitelist_enabled)
 *   2. токен SmartCaptcha                 → верификация, кука, очистка URL
 *   3. URL-чёрный список                  → block/капча (кроме URL из white-листа)
 *   4. белый список (UTM/IP/Referrer/URL) → пропуск
 *   5. IP-чёрный список                   → жёсткий блок
 *   6. гео-блокировка                     → block/капча (боты пропускаются)
 *   7. фейк-боты                          → DNS/WHOIS → block/капча
 *
 * ВАЖНО про сервисы: Yii::$container->get() создаёт НОВЫЙ экземпляр на каждый
 * вызов, если класс не зарегистрирован как singleton. Поэтому все сервисы
 * WebGuard регистрируются через setSingleton() в bootstrap(): иначе Logger,
 * сконфигурированный здесь, не был бы тем же объектом, который пишет события
 * из guard'ов. Уже определённые пользователем сервисы не переопределяются.
 *
 * @package alexdotby\webguard
 */

namespace alexdotby\webguard;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Factory\ContextFactory;
use alexdotby\webguard\Guard\BlacklistGuard;
use alexdotby\webguard\Guard\BotdetectGuard;
use alexdotby\webguard\Guard\CustomRuleGuard;
use alexdotby\webguard\Guard\GeoblockGuard;
use alexdotby\webguard\Guard\WhitelistGuard;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\BotCache;
use alexdotby\webguard\Service\BotVerifier;
use alexdotby\webguard\Service\BypassCookie;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Nginx\NginxSync;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\BotMatcher;
use alexdotby\webguard\Support\Csv;
use alexdotby\webguard\Support\Tracking;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\Module as BaseModule;
use yii\console\Application as ConsoleApplication;
use yii\httpclient\Client;
use yii\web\Application as WebApplication;
use yii\web\Request;

class Webguard extends Component implements BootstrapInterface
{
    /** @var bool Глобальный выключатель guard'а */
    public $enabled = true;

    /**
     * @var bool Режим «только наблюдение»: проверки выполняются, а то, что
     *           привело бы к блокировке, пишется в журнал событием
     *           DRYRUN_BLOCK. Запрос при этом НЕ прерывается, кука _bypass
     *           НЕ ставится, события WHITELIST_* не пишутся.
     *           Рекомендуемый первый шаг выкатки.
     *
     * ⚠️ ВАЖНО: это флаг ТОЛЬКО PHP-конвейера запроса. Он НЕ управляет nginx.
     * Если включён `geoblock_sync_server`, то сгенерированные конфиги nginx
     * блокируют запросы самостоятельно — на уровне rewrite на статическую
     * страницу, вообще не доходя до PHP. Такие блокировки:
     *   - НЕ попадают в журнал БД (запрос не доживает до PHP);
     *   - пишутся только в файл `geoblock_sync_log_path` средствами nginx;
     *   - в журнале не дают события DRYRUN_BLOCK.
     * Поэтому на время dry-run синхронизацию с nginx держите выключенной
     * (geoblock_sync_server = 0); `webguard/doctor` предупредит о сочетании.
     *
     * Событие DRYRUN_BLOCK пишется ТОЛЬКО когда сработало бы какое-то правило.
     * Если все правила выключены (тоже типовой первый шаг), журнал останется
     * пустым — это ожидаемо, а не признак поломки.
     */
    public $dryRun = false;

    /**
     * @var string[] Префиксы pathInfo, исключённые из проверок.
     *               Пустой массив — взять из настроек (ключ except).
     */
    public $except = [];

    /**
     * {@inheritdoc}
     *
     * @param \yii\base\Application $app
     * @return void
     */
    public function bootstrap($app)
    {
        // Алиас нужен ДО регистрации модуля: yii\base\Module::getControllerPath()
        // резолвит '@<controllerNamespace>' и падает с InvalidArgumentException,
        // если алиас не объявлен.
        $this->registerAlias();

        // Сервисы нужны и web-, и console-приложению (консольные команды
        // webguard/sync-nginx и webguard/clean работают через тот же контейнер).
        $this->registerServices();
        $this->registerTranslations($app);

        if ($app instanceof WebApplication) {
            $app->on(WebApplication::EVENT_BEFORE_REQUEST, [$this, 'guard']);
        } elseif ($app instanceof ConsoleApplication) {
            $this->registerConsoleModule($app);
        }
    }

    /**
     * Регистрирует алиас корня namespace пакета (например '@alexdotby/webguard').
     *
     * Алиас обычно ставит плагин yiisoft/yii2-composer, записывая его в
     * vendor/yiisoft/extensions.php. Но если плагин не сработал (установка с
     * --no-plugins, allow-plugins=false, или Composer 2 пропустил его из-за
     * несовместимого composer-plugin-api), файла extensions.php нет, алиас
     * не появляется — и yii\base\Module::getControllerPath() роняет
     * `yii help` с «Invalid path alias: @alexdotby/webguard/Console».
     *
     * Проверено на реальном yii2 2.0.18: без этого вызова `yii help`
     * завершается исключением, с ним — команды видны.
     *
     * Существующий алиас не переопределяется: если плагин его уже поставил,
     * остаётся путь из extensions.php.
     *
     * @return void
     */
    protected function registerAlias()
    {
        // 'alexdotby\webguard' -> '@alexdotby/webguard'
        $alias = '@' . str_replace('\\', '/', __NAMESPACE__);

        if (Yii::getAlias($alias, false) !== false) {
            return; // уже зарегистрирован плагином или приложением
        }

        // __DIR__ — это каталог src, он и есть корень namespace пакета.
        Yii::setAlias($alias, __DIR__);
    }

    /**
     * Регистрирует переводы пакета в компоненте i18n приложения.
     *
     * Без этого вызов Yii::t('alexdotby/webguard', ...) не находит источник и
     * возвращает исходную строку: файлы src/messages остались бы мёртвым грузом.
     * Документация yii\i18n\I18N::$translations прямо предусматривает такое
     * расширение со стороны пакетов.
     *
     * Категория со слэшем превращается PhpMessageSource в путь
     * '<basePath>/<lang>/alexdotby/webguard.php', поэтому файлы переводов лежат
     * во вложенной папке messages/<lang>/alexdotby/webguard.php.
     *
     * Если приложение уже настроило эту категорию, она не переопределяется.
     *
     * @param \yii\base\Application $app
     * @return void
     */
    protected function registerTranslations($app)
    {
        if (!$app->has('i18n')) {
            return;
        }

        $i18n = $app->get('i18n');

        if (!$i18n instanceof \yii\i18n\I18N) {
            return;
        }

        $category = CaptchaService::MESSAGE_CATEGORY;

        // Не переопределяем настройку приложения, если она уже задана.
        if (is_array($i18n->translations) && isset($i18n->translations[$category])) {
            return;
        }

        $i18n->translations[$category] = [
            'class' => 'yii\i18n\PhpMessageSource',
            'basePath' => dirname(__DIR__) . '/src/messages',
            'sourceLanguage' => 'ru-RU',
        ];
    }

    /**
     * Определяет дефолты настроек.
     *
     * Источники СЛИВАЮТСЯ, а не замещают друг друга:
     *   1. config/webguard.php самого пакета — базовые значения (67 ключей);
     *   2. params['webguard'] приложения — переопределения поверх базы.
     *
     * Раньше params['webguard'] ЗАМЕЩАЛ базу целиком. Из-за этого частичный
     * набор в params (например, только 'geoblock_enabled') обнулял остальные
     * настройки: пропадали block_page_template, botdetect_known_bots,
     * geoblock_countries, captcha_* и все прочие ключи. Проверено: оставался
     * 1 ключ вместо 67 — то есть блок-страница, список ботов и гео-пресеты
     * молча перестают работать у того, кто задал одну настройку.
     *
     * Это важно именно потому, что переопределения рекомендуется держать
     * в params-local.php (файл вне vendor, переживает composer update) —
     * и такой частичный набор должен быть безопасным.
     *
     * @return array<string, mixed>
     */
    protected function resolveDefaults()
    {
        $base = [];

        $fallback = dirname(__DIR__) . '/config/webguard.php';
        if (is_file($fallback)) {
            $loaded = require $fallback;
            if (is_array($loaded)) {
                $base = $loaded;
            }
        }

        $overrides = isset(Yii::$app->params['webguard']) ? Yii::$app->params['webguard'] : [];

        if (!is_array($overrides)) {
            return $base;
        }

        // Неизвестные ключи отбрасываются (см. Settings::mergeDefaults):
        // опечатка не должна создавать мёртвый ключ в настройках.
        return Settings::mergeDefaults($base, $overrides);
    }

    /**
     * Регистрирует модуль с консольными командами.
     *
     * В консольном приложении нужен обычный yii\base\Module с
     * controllerNamespace, указывающим на Console-контроллеры. В web-конфиге
     * этот модуль объявлять не нужно: веб-интерфейс настроек из пакета
     * удалён, и в web-приложении 'webguard' — это компонент, а не модуль.
     *
     * Авторегистрация избавляет от обязательной правки config/console.php,
     * но она выполняется только если модуль ещё не объявлен в конфиге —
     * явная настройка всегда имеет приоритет.
     *
     * @param ConsoleApplication $app
     * @return void
     */
    protected function registerConsoleModule(ConsoleApplication $app)
    {
        if ($app->getModule('webguard') !== null) {
            return; // модуль объявлен в конфиге приложения — не переопределяем
        }

        $app->setModule('webguard', [
            'class' => BaseModule::class,
            'controllerNamespace' => __NAMESPACE__ . '\\Console',
        ]);
    }

    /**
     * Регистрирует сервисы WebGuard как singleton'ы текущего процесса.
     *
     * Если приложение уже определило сервис (container.definitions),
     * он не переопределяется — это позволяет точечно подменять реализации.
     *
     * @return void
     */
    protected function registerServices()
    {
        $container = Yii::$container;

        $register = function ($class, $factory) use ($container) {
            if (!$container->has($class)) {
                $container->setSingleton($class, $factory);
            }
        };

        $register(Settings::class, function () {
            return new Settings([
                'defaults' => $this->resolveDefaults(),
                'dbOverrides' => true,
            ]);
        });

        $register(Logger::class, function () {
            $logger = new Logger();
            $logger->configureFrom(Yii::$container->get(Settings::class));

            return $logger;
        });

        $register(BypassCookie::class, function () {
            $cookie = new BypassCookie();
            $cookie->configureFrom(Yii::$container->get(Settings::class));

            return $cookie;
        });

        $register(BotCache::class, function () {
            $settings = Yii::$container->get(Settings::class);

            return new BotCache(['ttl' => $settings->int('cache_ttl', 86400)]);
        });

        $register(BotVerifier::class, function () {
            return new BotVerifier();
        });

        // HTTP-клиент для верификации капчи. Транспорт не форсируется: если
        // расширение curl недоступно, yii\httpclient выберет потоковый.
        $register(Client::class, function () {
            return new Client();
        });

        $register(CaptchaService::class, function () {
            return new CaptchaService(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(BypassCookie::class),
                Yii::$container->get(Client::class)
            );
        });

        $register(Blocker::class, function () {
            return new Blocker(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(CaptchaService::class)
            );
        });

        $register(WhitelistGuard::class, function () {
            return new WhitelistGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(BypassCookie::class),
                Yii::$container->get(CaptchaService::class)
            );
        });

        $register(BlacklistGuard::class, function () {
            return new BlacklistGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(CaptchaService::class)
            );
        });

        $register(GeoblockGuard::class, function () {
            return new GeoblockGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(CaptchaService::class)
            );
        });

        $register(BotdetectGuard::class, function () {
            return new BotdetectGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(BotVerifier::class),
                Yii::$container->get(BotCache::class),
                Yii::$container->get(CaptchaService::class)
            );
        });

        $register(CustomRuleGuard::class, function () {
            return new CustomRuleGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(BotCache::class),
                Yii::$container->get(CaptchaService::class)
            );
        });

        $register(NginxConfigBuilder::class, function () {
            $settings = Yii::$container->get(Settings::class);

            $builder = new NginxConfigBuilder($settings);
            $builder->geoipVar = $settings->string('geoip_var', '$geoip2_data_country_code');

            return $builder;
        });

        $register(NginxSync::class, function () {
            return new NginxSync(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(NginxConfigBuilder::class),
                Yii::$container->get(CaptchaService::class)
            );
        });
    }

    /**
     * Конвейер проверок.
     *
     * ВНИМАНИЕ: блокировка выполняется внутри guard'ов через Blocker::block(),
     * который заполняет response и вызывает Yii::$app->end().
     *
     * @return void
     */
    public function guard()
    {
        if (!$this->enabled) {
            return;
        }

        $request = Yii::$app->getRequest();
        if (!$request instanceof Request) {
            return;
        }

        if ($this->isExcepted($request)) {
            return;
        }

        $settings = Yii::$container->get(Settings::class);

        // Контекст собирается один раз и публикуется в единственном экземпляре
        // Logger — том же, который получают все guard'ы и Blocker.
        $ctx = ContextFactory::create($request, $settings);

        $logger = Yii::$container->get(Logger::class);
        $logger->configureFrom($settings, $ctx);

        $whitelist = Yii::$container->get(WhitelistGuard::class);
        $blacklist = Yii::$container->get(BlacklistGuard::class);
        $geoblock  = Yii::$container->get(GeoblockGuard::class);
        $botdetect = Yii::$container->get(BotdetectGuard::class);
        $custom    = Yii::$container->get(CustomRuleGuard::class);
        $captcha   = Yii::$container->get(CaptchaService::class);

        // --- 1. Кука _bypass — наивысший приоритет ---------------------
        if ($whitelist->bypassCookieAllowed($ctx)) {
            return;
        }

        // --- 2. Верификация SmartCaptcha -------------------------------
        // Токен валиден → кука _bypass уже в заголовках ответа; продолжаем
        // загрузку страницы без редиректа, токен убираем из адресной строки.
        if ($settings->bool('captcha_enabled') && $captcha->handleVerification($ctx)) {
            $captcha->registerUrlCleanup();

            return;
        }

        if ($this->dryRun) {
            $this->dryRunPass($ctx, $settings, $logger, $whitelist, $blacklist);

            return;
        }

        // --- 2a. Ранние кастомные правила ------------------------------
        // Выше белого списка: нужны, чтобы видеть запросы, которые иначе
        // пропускались бы по рефереру/IP/UTM, не доходя до проверок.
        // Ниже куки _bypass и верификации капчи — иначе прошедший капчу
        // получал бы блокировку снова и снова (цикл капча -> блок -> капча).
        $custom->checkEarly($ctx);

        // --- 3. URL-чёрный список (приоритетнее белого IP) -------------
        // URL из белого списка — исключение, пропускается.
        $urlWhitelisted = $settings->bool('wl_url_enabled') && $whitelist->matchesUrl($ctx);

        if (!$urlWhitelisted) {
            $blacklist->checkUrl($ctx);
        }

        // --- 4. Белый список: UTM / IP / Referrer / URL ----------------
        if ($whitelist->check($ctx)) {
            return;
        }

        // --- 5. Чёрный список по IP (жёстко, без капчи) ----------------
        $blacklist->checkIp($ctx);

        // --- 6. Гео-блокировка ----------------------------------------
        $geoblock->check($ctx);

        // --- 7. Поддельные роботы (самый тяжёлый) ----------------------
        $botdetect->check($ctx);

        // --- 8. Кастомные правила из конфига ---------------------------
        // Последним: к этому моменту известен результат проверки бота,
        // а он — главный признак для отлова подделки реферера.
        $custom->check($ctx);

        // Проверка хеша параметров (saveParamsHash/checkParamsHash) не перенесена:
        // рассинхрон конфига ловится событием Settings::EVENT_AFTER_SAVE,
        // которое запускает синхронизацию nginx.
    }

    /**
     * Прогон проверок в режиме dry-run: фиксирует то, что привело бы к блокировке,
     * не прерывая запрос. Тяжёлые DNS/WHOIS-проверки не выполняются.
     *
     * ВАЖНО: это НАБЛЮДАТЕЛЬ. Он обязан повторять приоритеты реального
     * конвейера и не оставлять следов:
     *
     *   - белый список проверяется с $dryRun = true, поэтому кука _bypass НЕ
     *     ставится и события WHITELIST_* НЕ пишутся. Иначе dry-run сам менял бы
     *     поведение: выставленная им кука обхода пережила бы выключение dryRun;
     *   - проверки прекращаются там же, где их прервал бы реальный конвейер.
     *     URL-чёрный список идёт ДО белого списка, поэтому найденная причина
     *     BLACKLIST_URL не должна теряться из-за того, что белый список
     *     пропустил бы запрос (раньше был ранний return — событие не писалось);
     *   - botdetect (шаг 7) не проверяется: он ходит в DNS/WHOIS, а dry-run не
     *     должен создавать нагрузку. Это осознанное ограничение.
     *
     * @param RequestContext $ctx
     * @param Settings       $settings
     * @param Logger         $logger
     * @param WhitelistGuard $whitelist
     * @param BlacklistGuard $blacklist
     * @return void
     */
    protected function dryRunPass(
        RequestContext $ctx,
        Settings $settings,
        Logger $logger,
        WhitelistGuard $whitelist,
        BlacklistGuard $blacklist
    ) {
        $reasons = [];

        // --- 2a. Ранние кастомные правила ------------------------------
        // Наблюдатель обязан повторять приоритеты реального конвейера:
        // если правило сработало бы здесь, оно прервало бы запрос раньше
        // белого списка, и все причины ниже просто не возникли бы.
        $early = Yii::$container->get(CustomRuleGuard::class);

        foreach ($early->earlyMatches($ctx) as $name) {
            $reasons[] = 'CUSTOM_' . strtoupper($name);
        }

        if ($reasons !== []) {
            $logger->event('DRYRUN_BLOCK', 'Would block: ' . implode(', ', $reasons), ['reasons' => $reasons]);

            return;
        }

        // --- 3. URL-чёрный список (приоритетнее белого списка) ----------
        $urlWhitelisted = $settings->bool('wl_url_enabled') && $whitelist->matchesUrl($ctx);

        if (!$urlWhitelisted
            && $settings->bool('blacklist_enabled')
            && $settings->bool('bl_url_enabled')
            && $blacklist->matchesUrl($ctx)
        ) {
            $reasons[] = 'BLACKLIST_URL';
        }

        // Реальный конвейер при сработавшем URL-чёрном списке прерывается
        // здесь, до белого списка. Если причина уже есть — дальше не идём,
        // но и не теряем её.
        if ($reasons === []) {
            // --- 4. Белый список: если пропустил бы, блокировки нет -----
            if ($whitelist->check($ctx, true)) {
                return;
            }

            // --- 5. IP-чёрный список (жёстко, без капчи) ---------------
            if ($settings->bool('blacklist_enabled')
                && $settings->bool('bl_ip_enabled')
                && $blacklist->matchesIp($ctx)
            ) {
                $reasons[] = 'BLACKLIST_IP';
            }

            // --- 6. Гео-блокировка -------------------------------------
            // Поисковые роботы пропускаются в обход гео-блокировки — ровно так
            // же, как в реальном GeoblockGuard (GeoblockGuard:67-71). Без этой
            // проверки dry-run писал DRYRUN_BLOCK: GEOBLOCK_US на Googlebot
            // из США: реальный конвейер такого запроса не блокирует, а
            // наблюдатель врал, и ложное срабатывание выглядело как настоящая
            // блокировка белого бота.
            $knownBots = Csv::knownBots($settings->string('botdetect_known_bots', ''));
            $isBot     = BotMatcher::isSearchBot($ctx->getUserAgent(), $knownBots);

            if ($settings->bool('geoblock_enabled') && !$isBot) {
                if ($ctx->getCountry() === '') {
                    // Реальный GeoblockGuard пишет GEOBLOCK_MISSING ВСЕГДА при
                    // пустой стране (GeoblockGuard:74) — блокирует лишь при
                    // missing_action = deny. В dry-run повторяем это: иначе
                    // пустой журнал не отличить от «правила не сработали», и
                    // отсутствующий GeoIP-заголовок остаётся незамеченным.
                    $logger->event(
                        'DRYRUN_NO_COUNTRY',
                        'GeoIP: код страны не определён (проверьте geoblock_header_key '
                        . 'и заголовок от nginx) — гео-блокировка не сработает'
                    );

                    if ($settings->string('geoblock_missing_action', 'allow') === 'deny') {
                        $reasons[] = 'GEOBLOCK_MISSING';
                    }
                } else {
                    $countries = RequestContext::countries($settings->string('geoblock_countries', ''));
                    $inList    = in_array($ctx->getCountry(), $countries, true);
                    $mode      = $settings->string('geoblock_mode', 'blacklist');

                    if (($mode === 'blacklist' && $inList)
                        || ($mode === 'whitelist' && $countries !== [] && !$inList)
                    ) {
                        $reasons[] = 'GEOBLOCK_' . $ctx->getCountry();
                    }
                }
            }
        }

        if ($reasons !== []) {
            $logger->event('DRYRUN_BLOCK', 'Would block: ' . implode(', ', $reasons), ['reasons' => $reasons]);
        }
    }

    /**
     * Проверяет, исключён ли запрос из проверок.
     *
     * На EVENT_BEFORE_REQUEST маршрут ещё не разрешён, поэтому сравниваем
     * с pathInfo, а не с route (см. config/webguard.php → except).
     *
     * @param Request $request
     * @return bool
     */
    public function isExcepted(Request $request)
    {
        $except = $this->except;

        if ($except === []) {
            $settings = Yii::$container->get(Settings::class);
            $except   = $settings->array('except', []);
        }

        if ($except === []) {
            return false;
        }

        $path = '/' . ltrim($request->getPathInfo(), '/');

        foreach ($except as $prefix) {
            $prefix = rtrim((string) $prefix, '/');
            if ($prefix !== '' && strpos($path, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Список GET-параметров, по которым работает UTM/click-id-пропуск.
     *
     * @return string[]
     */
    public static function trackedParamKeys()
    {
        return Tracking::allParamKeys();
    }
}
