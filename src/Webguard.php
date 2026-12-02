<?php

declare(strict_types=1);

namespace acme\webguard;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Factory\ContextFactory;
use acme\webguard\Guard\BlacklistGuard;
use acme\webguard\Guard\BotdetectGuard;
use acme\webguard\Guard\GeoblockGuard;
use acme\webguard\Guard\WhitelistGuard;
use acme\webguard\Service\Blocker;
use acme\webguard\Service\BotCache;
use acme\webguard\Service\BotVerifier;
use acme\webguard\Service\BypassCookie;
use acme\webguard\Service\CaptchaService;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Nginx\NginxConfigBuilder;
use acme\webguard\Service\Nginx\NginxSync;
use acme\webguard\Service\Settings;
use acme\webguard\Support\Tracking;
use Yii;
use yii\base\Application;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\httpclient\Client;
use yii\web\Application as WebApplication;
use yii\web\Request;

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
 * @package acme\webguard
 */
class Webguard extends Component implements BootstrapInterface
{
    /** @var bool Глобальный выключатель guard'а */
    public bool $enabled = true;

    /**
     * @var bool Режим «только логирование»: проверки выполняются, события
     *           пишутся в журнал, но запрос не прерывается. Рекомендуемый
     *           первый шаг выкатки.
     */
    public bool $dryRun = false;

    /**
     * @var string[] Префиксы pathInfo, исключённые из проверок.
     *               Пустой массив — взять из настроек (ключ except).
     */
    public array $except = [];

    /**
     * {@inheritdoc}
     */
    public function bootstrap($app): void
    {
        // Сервисы нужны и web-, и console-приложению (консольные команды
        // webguard/sync-nginx и webguard/clean работают через тот же контейнер).
        $this->registerServices();

        if ($app instanceof WebApplication) {
            $app->on(WebApplication::EVENT_BEFORE_REQUEST, [$this, 'guard']);
        }
    }

    /**
     * Регистрирует сервисы WebGuard как singleton'ы текущего процесса.
     *
     * Если приложение уже определило сервис (container.definitions),
     * он не переопределяется — это позволяет точечно подменять реализации.
     */
    protected function registerServices(): void
    {
        $container = Yii::$container;

        $register = static function (string $class, callable $factory) use ($container): void {
            if (!$container->has($class)) {
                $container->setSingleton($class, $factory);
            }
        };

        $register(Settings::class, static function (): Settings {
            /** @var array<string, mixed> $defaults */
            $defaults = Yii::$app->params['webguard'] ?? [];

            return new Settings([
                'defaults' => $defaults,
                'dbOverrides' => true,
            ]);
        });

        $register(Logger::class, static function (): Logger {
            $logger = new Logger();
            $logger->configureFrom(Yii::$container->get(Settings::class));

            return $logger;
        });

        $register(BypassCookie::class, static function (): BypassCookie {
            $cookie = new BypassCookie();
            $cookie->configureFrom(Yii::$container->get(Settings::class));

            return $cookie;
        });

        $register(BotCache::class, static function (): BotCache {
            /** @var Settings $settings */
            $settings = Yii::$container->get(Settings::class);

            return new BotCache(['ttl' => $settings->int('cache_ttl', 86400)]);
        });

        $register(BotVerifier::class, static fn(): BotVerifier => new BotVerifier());

        // HTTP-клиент для верификации капчи. Транспорт не форсируется: если
        // расширение curl недоступно, yii\httpclient выберет потоковый.
        $register(Client::class, static fn(): Client => new Client());

        $register(CaptchaService::class, static function (): CaptchaService {
            return new CaptchaService(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(BypassCookie::class),
                Yii::$container->get(Client::class),
            );
        });

        $register(Blocker::class, static function (): Blocker {
            return new Blocker(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(CaptchaService::class),
            );
        });

        $register(WhitelistGuard::class, static function (): WhitelistGuard {
            return new WhitelistGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(BypassCookie::class),
                Yii::$container->get(CaptchaService::class),
            );
        });

        $register(BlacklistGuard::class, static function (): BlacklistGuard {
            return new BlacklistGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(CaptchaService::class),
            );
        });

        $register(GeoblockGuard::class, static function (): GeoblockGuard {
            return new GeoblockGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(CaptchaService::class),
            );
        });

        $register(BotdetectGuard::class, static function (): BotdetectGuard {
            return new BotdetectGuard(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(Blocker::class),
                Yii::$container->get(BotVerifier::class),
                Yii::$container->get(BotCache::class),
                Yii::$container->get(CaptchaService::class),
            );
        });

        $register(NginxConfigBuilder::class, static function (): NginxConfigBuilder {
            /** @var Settings $settings */
            $settings = Yii::$container->get(Settings::class);

            $builder = new NginxConfigBuilder($settings);
            $builder->geoipVar = $settings->string('geoip_var', '$geoip2_data_country_code');

            return $builder;
        });

        $register(NginxSync::class, static function (): NginxSync {
            return new NginxSync(
                Yii::$container->get(Settings::class),
                Yii::$container->get(Logger::class),
                Yii::$container->get(NginxConfigBuilder::class),
                Yii::$container->get(CaptchaService::class),
            );
        });
    }

    /**
     * Конвейер проверок.
     *
     * ВНИМАНИЕ: блокировка выполняется внутри guard'ов через Blocker::block(),
     * который вызывает Yii::$app->end() — то есть метод не возвращается.
     *
     * @throws InvalidConfigException
     */
    public function guard(): void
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

        /** @var Settings $settings */
        $settings = Yii::$container->get(Settings::class);

        // Контекст собирается один раз и публикуется в единственном экземпляре
        // Logger — том же, который получают все guard'ы и Blocker.
        $ctx = ContextFactory::create($request, $settings);

        /** @var Logger $logger */
        $logger = Yii::$container->get(Logger::class);
        $logger->configureFrom($settings, $ctx);

        /** @var WhitelistGuard $whitelist */
        $whitelist = Yii::$container->get(WhitelistGuard::class);
        /** @var BlacklistGuard $blacklist */
        $blacklist = Yii::$container->get(BlacklistGuard::class);
        /** @var GeoblockGuard $geoblock */
        $geoblock = Yii::$container->get(GeoblockGuard::class);
        /** @var BotdetectGuard $botdetect */
        $botdetect = Yii::$container->get(BotdetectGuard::class);
        /** @var CaptchaService $captcha */
        $captcha = Yii::$container->get(CaptchaService::class);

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

        // --- 7. Поддельные роботы (самый тяжёлый — последним) ---------
        $botdetect->check($ctx);

        // Проверка хеша параметров (saveParamsHash/checkParamsHash) не перенесена:
        // рассинхрон конфига ловится событием Settings::EVENT_AFTER_SAVE,
        // которое запускает синхронизацию nginx.
    }

    /**
     * Прогон проверок в режиме dry-run: фиксирует то, что привело бы к блокировке,
     * не прерывая запрос. Тяжёлые DNS/WHOIS-проверки не выполняются.
     */
    protected function dryRunPass(
        RequestContext $ctx,
        Settings $settings,
        Logger $logger,
        WhitelistGuard $whitelist,
        BlacklistGuard $blacklist,
    ): void {
        $reasons = [];

        $urlWhitelisted = $settings->bool('wl_url_enabled') && $whitelist->matchesUrl($ctx);

        if (!$urlWhitelisted
            && $settings->bool('blacklist_enabled')
            && $settings->bool('bl_url_enabled')
            && $blacklist->matchesUrl($ctx)
        ) {
            $reasons[] = 'BLACKLIST_URL';
        }

        if ($whitelist->check($ctx)) {
            return; // белый список пропустил бы запрос
        }

        if ($settings->bool('blacklist_enabled') && $settings->bool('bl_ip_enabled') && $blacklist->matchesIp($ctx)) {
            $reasons[] = 'BLACKLIST_IP';
        }

        if ($settings->bool('geoblock_enabled')) {
            if ($ctx->country === '') {
                if ($settings->string('geoblock_missing_action', 'allow') === 'deny') {
                    $reasons[] = 'GEOBLOCK_MISSING';
                }
            } else {
                $countries = RequestContext::countries($settings->string('geoblock_countries', ''));
                $inList    = in_array($ctx->country, $countries, true);
                $mode      = $settings->string('geoblock_mode', 'blacklist');

                if (($mode === 'blacklist' && $inList)
                    || ($mode === 'whitelist' && $countries !== [] && !$inList)
                ) {
                    $reasons[] = 'GEOBLOCK_' . $ctx->country;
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
     * @throws InvalidConfigException
     */
    public function isExcepted(Request $request): bool
    {
        $except = $this->except;

        if ($except === []) {
            /** @var Settings $settings */
            $settings = Yii::$container->get(Settings::class);
            $except   = $settings->array('except', []);
        }

        if ($except === []) {
            return false;
        }

        $path = '/' . ltrim($request->getPathInfo(), '/');

        foreach ($except as $prefix) {
            $prefix = rtrim((string) $prefix, '/');
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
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
    public static function trackedParamKeys(): array
    {
        return Tracking::allParamKeys();
    }
}
