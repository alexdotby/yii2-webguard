<?php

/**
 * Генератор конфигов nginx для WebGuard.
 *
 * Порт AdvancedWebGuardNginxSync, разделённый на две части:
 *   - этот класс — ЧИСТЫЕ функции «настройки → строки конфига» (тестируемо);
 *   - NginxSync — запись файлов, nginx -t и reload (I/O).
 *
 * Генерируются три артефакта:
 *   1. maps-конфиг — map/geo/log_format, подключается на уровне http{};
 *   2. server-конфиг — set/if/rewrite плюс location{} страницы блокировки,
 *      вставляется в дополнительные директивы Plesk (уровень server{});
 *   3. статический HTML-файл страницы блокировки.
 *
 * ВАЖНО про страницу блокировки. URI и файл связываются ЯВНО — генерируется
 *   location = <uri> { root <каталог>; }
 * поэтому файл может лежать вне document root, а nginx root сайта на отдачу
 * страницы не влияет. Раньше связь была неявной (rewrite + root сайта), из-за
 * чего при неверно вычисленном пути страница отдавала 404.
 *
 * Используется root, а НЕ alias: alias в location, где URI был переписан
 * (rewrite), nginx запрещает и пишет в лог `"alias" cannot be used in location
 * ... where URI was rewritten` (см. resolveBlockHtmlPath).
 *
 * Следствие: конфиг содержит блок location{}, поэтому его НЕЛЬЗЯ включать
 * внутрь другого location{} — только на уровень server{}.
 *
 * @package alexdotby\webguard\Service\Nginx
 */

namespace alexdotby\webguard\Service\Nginx;

use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\BlockHtml;
use alexdotby\webguard\Support\Csv;
use alexdotby\webguard\Support\Tracking;
use alexdotby\webguard\Support\UrlMatcher;
use yii\base\Component;

class NginxConfigBuilder extends Component
{
    /** @var int[] Поддерживаемые HTTP-статусы блокировки */
    const STATUSES = [403, 404, 503];

    /** @var Settings */
    private $settings;

    /** @var string Переменная nginx с кодом страны (настраивается: geoip2, geoip_country…) */
    public $geoipVar = '$geoip2_data_country_code';

    /**
     * @param Settings $settings
     * @param array    $config
     */
    public function __construct(Settings $settings, array $config = [])
    {
        $this->settings = $settings;

        parent::__construct($config);
    }

    /**
     * Собирает конфиг для уровня http{} (map, geo, log_format).
     *
     * @return string
     */
    public function mapsConfig()
    {
        $opts  = $this->options();
        $lines = $this->header('maps', $opts);

        $lines = array_merge($lines, $this->geoMap($opts));
        $lines[] = '';
        if ($opts['whitelistEnabled'] && $opts['wlIpEnabled'] && $opts['wlIpList'] !== []) {
            $lines = array_merge($lines, $this->ipGeoMap('$webguard_ip_whitelist', $opts['wlIpList'], 'IP Whitelist (geo)'));
            $lines[] = '';
        }

        if ($opts['blacklistEnabled'] && $opts['blIpEnabled'] && $opts['blIpList'] !== []) {
            $lines = array_merge($lines, $this->ipGeoMap('$webguard_ip_blacklist', $opts['blIpList'], 'IP Blacklist (geo)'));
            $lines[] = '';
        }

        if ($opts['botsEnabled']) {
            $lines = array_merge($lines, $this->botMap());
            $lines[] = '';
        }

        if ($opts['whitelistEnabled'] && $opts['wlRefEnabled'] && $opts['wlRefDomains'] !== []) {
            $lines = array_merge($lines, $this->referrerWhitelistMap($opts['wlRefDomains']));
            $lines[] = '';
        }

        if ($opts['blacklistEnabled'] && $opts['blUrlEnabled'] && $opts['blUrlList'] !== []) {
            $lines = array_merge($lines, $this->urlMap('$webguard_url_blacklist', $opts['blUrlList'], 'URL Blacklist map'));
            $lines[] = '';
        }

        if ($opts['whitelistEnabled'] && $opts['wlUrlEnabled'] && $opts['wlUrlList'] !== []) {
            $lines = array_merge($lines, $this->urlMap('$webguard_url_whitelist', $opts['wlUrlList'], 'URL Whitelist map'));
            $lines[] = '';
        }

        if ($opts['logBlocks'] && $opts['skipStatic']) {
            $lines = array_merge($lines, $this->staticMap($opts['staticExt']));
            $lines[] = '';
        }

        if ($opts['logBlocks']) {
            $lines = array_merge($lines, $this->blockLogFormat());
            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Собирает конфиг для уровня server{} (безопасен для Plesk).
     *
     * @return string
     */
    public function locationConfig()
    {
        $opts  = $this->options();
        $lines = $this->header('location', $opts);

        $lines = array_merge($lines, $this->selfExclusion($opts));
        $lines[] = '';

        $lines = array_merge($lines, $this->bypassLogic($opts));
        $lines[] = '';

        if ($opts['logBlocks']) {
            $lines = array_merge($lines, $this->blockLogLogic($opts['skipStatic']));
            $lines[] = '';
        }

        $lines = array_merge($lines, $this->selfExclusionReset());
        $lines[] = '';

        $lines = array_merge($lines, $this->locationBlock($opts));
        $lines[] = '';

        $lines = array_merge($lines, $this->blockPageLocation($opts));

        return implode("\n", $lines) . "\n";
    }

    /**
     * Собирает статический HTML страницы блокировки.
     *
     * Если капча включена и настроена, виджет подставляется в шаблон,
     * причём URL берётся из window.location.href: на момент генерации файла
     * конкретный запрошенный URL неизвестен.
     *
     * @param string $captchaWidget
     * @return string
     */
    public function blockHtml($captchaWidget = '')
    {
        $opts     = $this->options();
        $template = $opts['message'];

        if ($opts['captchaEnabled'] && $captchaWidget !== '') {
            $template = BlockHtml::withCaptcha($template, $captchaWidget);
        } else {
            $template = BlockHtml::withoutCaptcha($template);
        }

        return BlockHtml::build($template, $opts['status']);
    }

    /**
     * Сниппет include-директив для ручной вставки в nginx/Plesk.
     *
     * Файлы различаются по ДОПУСТИМОМУ КОНТЕКСТУ, и это не косметика —
     * проверено на реальном nginx 1.24:
     *
     *   webguard-maps.*.conf    map / geo / log_format          → только http{}
     *   webguard-blocked.*.conf set / if / rewrite + location{} → только server{}
     *
     * Подключить второй файл на уровне http{} нельзя: nginx завершается с
     * `"set" directive is not allowed here`. Поэтому maps кладётся в
     * /etc/nginx/conf.d (он целиком включается в http{}), а blocked — в
     * дополнительные директивы сайта (Plesk: «Дополнительные директивы nginx»,
     * это уровень server{}; вручную — внутрь блока server{}).
     *
     * ВАЖНО: внутрь другого location{} его тоже класть нельзя — в файле есть
     * блок location{} для страницы блокировки (см. blockPageLocation), а
     * nginx запрещает вложенные location («"location" directive is not
     * allowed here»). Раньше файл состоял только из set/if/rewrite и был
     * безопасен и для location{}.
     *
     * @return string
     */
    public function manualSnippet()
    {
        $opts = $this->options();

        $mapsDir = dirname($opts['mapsPath']);
        $confDir = dirname($opts['confPath']);

        $mapsFile = basename($opts['mapsPath']);
        $confFile = basename($opts['confPath']);

        // glob-маска: имя вида webguard-maps.auto.conf -> webguard-maps.*.conf
        $mapsGlob = preg_replace('/\.[^.]+\.conf$/', '.*.conf', $mapsFile);
        $confGlob = preg_replace('/\.[^.]+\.conf$/', '.*.conf', $confFile);
        if ($mapsGlob === null || strpos($mapsGlob, '*') === false) {
            $mapsGlob = 'webguard-maps.*.conf';
        }
        if ($confGlob === null || strpos($confGlob, '*') === false) {
            $confGlob = 'webguard-blocked.*.conf';
        }

        // Страница блокировки пишется отдельным файлом, а location задаёт для
        // неё собственный root, поэтому путь и URI стоит показать.
        $blockInfo = [];
        if ($opts['blockPage']) {
            $blockInfo = [
                '#',
                '# 3) Страница блокировки (location с собственным root)',
                '#      файл : ' . $opts['blockHtmlPath'],
                '#      URI  : ' . $opts['blockHtmlUri'],
                '#      root : ' . $opts['blockHtmlRoot'],
                '#    Путь настраивается ключом webroot; задавать его не обязательно.',
            ];
        }

        return implode("\n", array_merge([
            '# === Куда положить файлы ===',
            '#',
            '# 1) MAPS-конфиг (map / geo / log_format) — уровень http{}',
            '#    Положите файл в каталог:',
            '#      ' . $mapsDir . '/',
            '#    и один раз добавьте include в http{} (обычно /etc/nginx/nginx.conf',
            '#    или отдельный файл в /etc/nginx/conf.d/, который целиком',
            '#    подключается внутрь http{}):',
            'include ' . $mapsDir . '/' . $mapsGlob . ';',
            '#',
            '# 2) BLOCKED-конфиг (set / if / rewrite + location{}) — уровень server{}',
            '#    На уровне http{} эти директивы ЗАПРЕЩЕНЫ (nginx: "set directive',
            '#    is not allowed here), поэтому файл НЕ кладётся в conf.d.',
            '#    Внутрь location{} его тоже нельзя: в файле есть свой location{}.',
            '#',
            '#    Plesk: вставьте директиву в',
            '#      Домены → ваш домен → Дополнительные директивы nginx (server{})',
            'include ' . $confDir . '/' . $confGlob . ';',
            '#',
            '#    Без Plesk: положите файл рядом с конфигом сайта и подключите',
            '#    внутри его блока server{}:',
            '#      server {',
            '#          ...',
            '#          include ' . $confDir . '/' . $confFile . ';',
            '#      }',
        ], $blockInfo, [
            '#',
            '# Пока файлов нет, glob-маска не роняет nginx: отсутствующие',
            '# совпадения игнорируются.',
            '',
            '# === Права (выполнить один раз на сервере) ===',
            '# maps: отдаётся nginx, писать может и веб-сервер (автосинхронизация)',
            'chown root:www-data ' . $opts['mapsPath'],
            'chmod 664 ' . $opts['mapsPath'],
            '# blocked: отдаётся nginx, писать может и веб-сервер',
            'chown root:www-data ' . $opts['confPath'],
            'chmod 664 ' . $opts['confPath'],
        ]));
    }

    // -----------------------------------------------------------------
    //  Сбор параметров
    // -----------------------------------------------------------------

    /**
     * Нормализованный набор параметров генерации.
     *
     * @return array<string, mixed>
     */
    public function options()
    {
        $status = $this->settings->int('block_http_status', 403);
        if (!in_array($status, self::STATUSES, true)) {
            $status = 403;
        }

        // ВАЖНО про пути по умолчанию:
        //   maps   — map/geo/log_format, контекст http{}  -> можно в conf.d
        //   blocked — set/if/rewrite, контекст server{}   -> НЕЛЬЗЯ в conf.d
        // nginx подключает /etc/nginx/conf.d/*.conf ВНУТРЬ http{}, поэтому
        // blocked-файл там даёт `"set" directive is not allowed here` и
        // nginx -t падает (проверено на nginx 1.24). Для blocked берём
        // каталог, который подключается в server{} вручную или через Plesk.
        $confPath = $this->settings->string(
            'geoblock_sync_conf_path',
            '/etc/nginx/webguard/webguard-blocked.auto.conf'
        );
        $mapsPath = $this->settings->string(
            'geoblock_sync_maps_path',
            '/etc/nginx/conf.d/webguard-maps.auto.conf'
        );
        $htmlPath = $this->resolveBlockHtmlPath($confPath);

        return [
            // ГЛАВНЫЕ выключатели разделов. PHP-конвейер проверяет их первым
            // делом (GeoblockGuard, WhitelistGuard::check, BlacklistGuard), и
            // nginx обязан вести себя так же — иначе, выключив раздел в
            // настройках, получаешь работающую блокировку на уровне nginx.
            'geoblockEnabled' => $this->settings->bool('geoblock_enabled'),
            'whitelistEnabled' => $this->settings->bool('whitelist_enabled'),
            'blacklistEnabled' => $this->settings->bool('blacklist_enabled'),
            'utmEnabled' => $this->settings->bool('wl_utm_enabled', true),
            'utmKeys' => Tracking::UTM_KEYS,
            'clickKeys' => $this->enabledClickKeys(),
            'mode' => $this->settings->string('geoblock_mode', 'blacklist'),
            'countries' => Csv::parse($this->settings->string('geoblock_countries', '')),
            'missingAction' => $this->settings->string('geoblock_missing_action', 'allow'),
            'bypassEnabled' => $this->settings->bool('geoblock_sync_bypass', true),
            'botsEnabled' => $this->settings->bool('geoblock_sync_bots', true),
            'blockPage' => $this->settings->bool('geoblock_sync_block_page', true),
            'logBlocks' => $this->settings->bool('geoblock_sync_log_blocks', true),
            'skipStatic' => $this->settings->bool('geoblock_sync_log_skip_static', true),
            'staticExt' => Csv::staticExtensions($this->settings->string('logger_static_ext', '')),
            'logPath' => $this->settings->string('geoblock_sync_log_path', '/var/log/nginx/webguard-block.log'),
            'status' => $status,
            'message' => $this->settings->string('block_page_template', '<p>Доступ ограничен.</p>'),
            'captchaEnabled' => $this->settings->bool('captcha_enabled'),
            'confPath' => $confPath,
            'mapsPath' => $mapsPath,
            'blockHtmlPath' => $htmlPath[0],
            'blockHtmlUri' => $htmlPath[1],
            'blockHtmlRoot' => $htmlPath[2],
            'testCmd' => $this->settings->string('geoblock_sync_test_cmd', 'nginx -t'),
            'reloadCmd' => $this->settings->string('geoblock_sync_reload_cmd', 'nginx -s reload'),
            'wlIpEnabled' => $this->settings->bool('wl_ip_enabled'),
            'wlIpList' => Csv::multiline($this->settings->string('wl_ip_list', '')),
            'blIpEnabled' => $this->settings->bool('bl_ip_enabled'),
            'blIpList' => Csv::multiline($this->settings->string('bl_ip_list', '')),
            'wlRefEnabled' => $this->settings->bool('wl_ref_enabled'),
            'wlRefDomains' => Csv::multiline($this->settings->string('wl_ref_domains', '')),
            'blUrlEnabled' => $this->settings->bool('bl_url_enabled'),
            'blUrlList' => Csv::multiline($this->settings->string('bl_url_list', '')),
            'wlUrlEnabled' => $this->settings->bool('wl_url_enabled'),
            'wlUrlList' => Csv::multiline($this->settings->string('wl_url_list', '')),
        ];
    }

    /**
     * Вычисляет путь, URI и корень статической страницы блокировки.
     *
     * Возвращает ТРИ согласованных значения, потому что nginx связывает URI
     * с файлом как `root + URI`. Инвариант, который обязан соблюдаться:
     *
     *     $path === $root . $uri
     *
     * Именно он отвязывает отдачу страницы от root сайта: location получает
     * собственный root, и каталог conf-файла может лежать где угодно.
     *
     * ПОЧЕМУ root, А НЕ alias. Очевидное решение — `location = <uri> { alias
     * <файл>; }` — в этом случае НЕ РАБОТАЕТ: rewrite выставляет uri_changed,
     * а nginx запрещает alias в таком location. Проверка в исходниках
     * (ngx_http_map_uri_to_path, ngx_http_core_module.c):
     *
     *   if (alias && (!r->valid_location || r->uri_changed)) {
     *       ngx_log_error(NGX_LOG_ALERT, ..., "\"alias\" cannot be used in
     *                     location \"%V\" where URI was rewritten");
     *       return NULL;
     *   }
     *
     * У root такой проверки нет, поэтому используется root. URI при этом
     * делается ПЛОСКИМ (/webguard-blocked.html), чтобы путь не зависел от
     * подкаталогов и root вычислялся однозначно.
     *
     * @param string $confPath
     * @return array{0: string, 1: string, 2: string} [путь, URI, корень]
     */
    protected function resolveBlockHtmlPath($confPath)
    {
        $confDir = rtrim(dirname($confPath), '/\\');

        // Каталог для HTML: явная настройка webroot, иначе — рядом с conf-файлом.
        //
        // webroot означает ИМЕННО каталог, куда кладётся файл, без каких-либо
        // добавляемых сегментов. Раньше код дописывал '/webguard', из-за чего
        // при webroot, уже указывающем на каталог webguard (боевая настройка:
        // confPath = .../frontend/config/webguard/…), путь превращался в
        // .../webguard/webguard/… и файл молча переезжал.
        //
        // Алиас @webroot здесь СОЗНАТЕЛЬНО не используется: его ставит только
        // yii\web\Application, поэтому в CLI он пуст, и результат зависел бы от
        // того, кто запустил синхронизацию. Это и порождало рассинхрон:
        // админка писала файл в одно место, cron — в другое.
        $webroot = rtrim($this->settings->string('webroot', ''), '/\\');

        $uri = '/webguard-blocked.html';
        $dir = $webroot !== '' ? $webroot : $confDir;

        if ($dir === '') {
            $dir = '/';
        }

        return [$dir . $uri, $uri, $dir];
    }

    /**
     * click-id-key, включённые групповыми флагами wl_utm_detect_*.
     *
     * Согласовано с PHP (WhitelistGuard::hasAnyClickId + Tracking::clickGroups):
     * выключенная группа не должна пропускать запрос и в nginx.
     *
     * @return string[]
     */
    protected function enabledClickKeys()
    {
        $keys = [];

        foreach (Tracking::clickGroups() as $flag => $groupKeys) {
            if ($this->settings->bool($flag, true)) {
                $keys = array_merge($keys, $groupKeys);
            }
        }

        return $keys;
    }

    /**
     * Шапка конфига с диагностическими комментариями.
     *
     * @param string               $kind
     * @param array<string, mixed> $opts
     * @return string[]
     */
    protected function header($kind, array $opts)
    {
        $lines   = [];
        $lines[] = '# Auto-generated by Advanced WebGuard (' . $kind . ') - ' . date('Y-m-d H:i:s');
        $lines[] = '# Не редактируйте вручную: файл перезаписывается при синхронизации.';
        // Главные выключатели показываются первыми: именно их расхождение
        // с PHP-конвейером давало «выключено, а nginx блокирует».
        $lines[] = '# Geo blocking: ' . ($opts['geoblockEnabled'] ? 'enabled' : 'DISABLED (geoblock_enabled = 0)');
        $lines[] = '# Whitelist: ' . ($opts['whitelistEnabled'] ? 'enabled' : 'DISABLED (whitelist_enabled = 0)');
        $lines[] = '# Blacklist: ' . ($opts['blacklistEnabled'] ? 'enabled' : 'DISABLED (blacklist_enabled = 0)');
        $lines[] = '# GeoIP mode: ' . $opts['mode'];
        $lines[] = '# IP whitelist: ' . $this->describe($opts['wlIpEnabled'], $opts['wlIpList']);
        $lines[] = '# IP blacklist: ' . $this->describe($opts['blIpEnabled'], $opts['blIpList']);
        $lines[] = '# Referrer whitelist: ' . $this->describe($opts['wlRefEnabled'], $opts['wlRefDomains']);
        $lines[] = '# URL blacklist: ' . $this->describe($opts['blUrlEnabled'], $opts['blUrlList']);
        $lines[] = '# URL whitelist: ' . $this->describe($opts['wlUrlEnabled'], $opts['wlUrlList']);
        $lines[] = '# Bot bypass: ' . ($opts['botsEnabled'] ? 'enabled (search bots allowed)' : 'disabled');
        $lines[] = '# Block page: ' . ($opts['blockPage'] ? 'enabled' : 'disabled');
        $lines[] = '# Block log: ' . ($opts['logBlocks'] ? 'enabled' : 'disabled');
        $lines[] = $kind === 'maps'
            ? '# NOTE: This file must be included at http{} level'
            : ($opts['blockPage']
                // blockPage включает генерацию location{} — см. blockPageLocation().
                ? '# NOTE: This file contains a location{} block — include it at server{} level, NOT inside another location{}.'
                : '# NOTE: This file is safe for server{} and location{} context (no location block inside).');
        $lines[] = '';

        return $lines;
    }

    /**
     * @param bool     $enabled
     * @param string[] $list
     * @return string
     */
    protected function describe($enabled, array $list)
    {
        return $enabled && $list !== []
            ? 'enabled (' . count($list) . ' entries)'
            : 'disabled';
    }

    // -----------------------------------------------------------------
    //  Строители map/geo-блоков
    // -----------------------------------------------------------------

    /**
     * Geo-блок для списка IP/CIDR (директива geo работает с $remote_addr).
     *
     * @param string   $varName
     * @param string[] $ipList
     * @param string   $title
     * @return string[]
     */
    protected function ipGeoMap($varName, array $ipList, $title)
    {
        $lines   = [];
        $lines[] = '# === ' . $title . ' ===';
        $lines[] = 'geo ' . $varName . ' {';
        $lines[] = '    default 0;';

        foreach ($ipList as $entry) {
            $entry = trim((string) $entry);
            if ($entry !== '') {
                $lines[] = '    ' . $entry . ' 1;';
            }
        }

        $lines[] = '}';

        return $lines;
    }

    /**
     * GeoIP map: страна → признак блокировки.
     *
     * При выключенной гео-блокировке (geoblock_enabled = 0) map НЕ
     * генерируется. Это принципиально: раньше раздел не читал свой главный
     * выключатель, и nginx продолжал блокировать по странам даже тогда, когда
     * в настройках гео-блокировка была выключена. PHP-конвейер при этом её
     * пропускал (GeoblockGuard::check), то есть PHP и nginx расходились.
     *
     * Без map переменная $webguard_geo_block не определена, поэтому
     * соответствующее условие в location не генерируется вовсе.
     *
     * @param array<string, mixed> $opts
     * @return string[]
     */
    protected function geoMap(array $opts)
    {
        if (!$opts['geoblockEnabled']) {
            return [
                '# === GeoIP map: ОТКЛЮЧЕНА (geoblock_enabled = 0) ===',
                '# Блокировка по странам не применяется — как и в PHP-конвейере.',
            ];
        }

        $lines   = [];
        $lines[] = '# === GeoIP map ===';
        $lines[] = 'map ' . $this->geoipVar . ' $webguard_geo_block {';

        if ($opts['mode'] === 'blacklist') {
            $lines[] = '    default 0;';
            if ($opts['missingAction'] === 'deny') {
                $lines[] = '    "" 1;  # missing GEOIP header → block';
            }

            foreach ($opts['countries'] as $cc) {
                $cc = strtoupper(trim((string) $cc));
                if ($cc !== '') {
                    $lines[] = '    ' . $cc . ' 1;';
                }
            }
        } else {
            $lines[] = '    default 1;';
            $lines[] = '    "" ' . ($opts['missingAction'] === 'deny' ? '1' : '0') . ';  # missing GEOIP header';

            foreach ($opts['countries'] as $cc) {
                $cc = strtoupper(trim((string) $cc));
                if ($cc !== '') {
                    $lines[] = '    ' . $cc . ' 0;';
                }
            }
        }

        $lines[] = '}';

        return $lines;
    }

    /**
     * Map известных поисковых роботов по User-Agent.
     *
     * @return string[]
     */
    protected function botMap()
    {
        $lines   = [];
        $lines[] = '# === Bot detection map ===';
        $lines[] = '# Определяет, является ли User-Agent легитимным поисковым роботом';
        $lines[] = 'map $http_user_agent $webguard_is_bot {';
        $lines[] = '    default 0;';

        foreach (array_keys(Csv::knownBots($this->settings->string('botdetect_known_bots', ''))) as $botName) {
            $lines[] = '    ~*' . preg_quote((string) $botName, '/') . ' 1;';
        }

        $lines[] = '}';

        return $lines;
    }

    /**
     * Referrer Whitelist map с поддержкой wildcard и частичных доменов.
     *
     * @param string[] $domains
     * @return string[]
     */
    protected function referrerWhitelistMap(array $domains)
    {
        $lines   = [];
        $lines[] = '# === Referrer Whitelist map ===';
        $lines[] = '# Поддержка частичных доменов: "yandex" матчит yandex.ru, yandex.com, sub.yandex.kz';
        $lines[] = 'map $http_referer $webguard_ref_whitelist {';
        $lines[] = '    default 0;';

        foreach ($domains as $domain) {
            $domain = strtolower(trim((string) $domain));
            if ($domain === '') {
                continue;
            }

            // Ведущий '*.' уже покрыт шаблоном ([^/]*\.)?
            if (strpos($domain, '*.') === 0) {
                $domain = substr($domain, 2);
            }

            $escaped = preg_quote($domain, '/');

            $lines[] = strpos($domain, '.') !== false
                ? '    ~*//([^/]*\\.)?' . $escaped . ' 1;'
                : '    ~*//([^/]*\\.)?' . $escaped . '\\. 1;';
        }

        $lines[] = '}';

        return $lines;
    }

    /**
     * Map для URL-масок (чёрный и белый списки).
     *
     * Семантика согласована с UrlMatcher::match():
     *   - без '*' — совпадение по вхождению (regex не заякорен);
     *   - с '*'   — полное совпадение маски ^...$.
     *
     * @param string   $varName
     * @param string[] $urlList
     * @param string   $label
     * @return string[]
     */
    protected function urlMap($varName, array $urlList, $label)
    {
        $lines   = [];
        $lines[] = '# === ' . $label . ' ===';
        $lines[] = '# Поддержка wildcard *. Семантика согласована с PHP (UrlMatcher::match).';
        $lines[] = 'map $request_uri ' . $varName . ' {';
        $lines[] = '    default 0;';

        foreach ($urlList as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }

            $escaped = UrlMatcher::maskToNginxRegex($entry);
            $lines[] = UrlMatcher::hasWildcard($entry)
                ? '    ~*^' . $escaped . '$ 1;'
                : '    ~*' . $escaped . ' 1;';
        }

        $lines[] = '}';

        return $lines;
    }

    /**
     * Map «статический файл» — исключение статики из лога блокировок.
     *
     * @param string[] $extensions
     * @return string[]
     */
    protected function staticMap(array $extensions)
    {
        $regex = implode('|', $extensions);

        return [
            '# === Skip static in block-log ===',
            'map $uri $webguard_is_static {',
            '    default 0;',
            '    ~*\\.(?:' . $regex . ')$ 1;',
            '}',
        ];
    }

    /**
     * Определение log_format для журнала блокировок (уровень http{}).
     *
     * @return string[]
     */
    protected function blockLogFormat()
    {
        return [
            '# === Block log format ===',
            'log_format webguard_block \'$remote_addr - ' . $this->geoipVar . ' '
                . '[$time_local] "$host" "$request" $status $body_bytes_sent '
                . '"$http_referer" "$http_user_agent"\';',
        ];
    }

    // -----------------------------------------------------------------
    //  Строители location-логики
    // -----------------------------------------------------------------

    /**
     * Self-exclusion: запросы к самой странице блокировки не блокируются.
     *
     * Используется regex (~) вместо точного (=) — защита от цикла
     * внутренних редиректов (Plesk добавляет префикс при proxy_pass).
     *
     * @param array<string, mixed> $opts
     * @return string[]
     */
    protected function selfExclusion(array $opts)
    {
        $blockUriRegex = preg_quote((string) $opts['blockHtmlUri'], '/');

        return [
            '# === Self-exclusion: не блокировать страницу блокировки ===',
            'set $webguard_is_block_page 0;',
            'if ($uri ~ "' . $blockUriRegex . '$") {',
            '    set $webguard_is_block_page 1;',
            '}',
        ];
    }

    /**
     * Сброс $webguard_block для страницы блокировки.
     *
     * ВАЖНО: идёт ПОСЛЕ blockLogLogic, иначе $webguard_log_block не успеет
     * зафиксироваться и access_log не запишет страницу блокировки.
     *
     * @return string[]
     */
    protected function selfExclusionReset()
    {
        return [
            '# === Self-exclusion reset (after log_block capture) ===',
            'if ($webguard_is_block_page = 1) {',
            '    set $webguard_block 0;',
            '}',
        ];
    }

    /**
     * Логика вычисления $webguard_block.
     *
     * Порядок условий соответствует приоритетам PHP-конвейера:
     * geo → IP-чёрный → IP-белый → URL-чёрный → URL-белый → боты →
     * referrer → кука/UTM/click-id → токен капчи.
     *
     * @param array<string, mixed> $opts
     * @return string[]
     */
    protected function bypassLogic(array $opts)
    {
        $lines   = [];
        $lines[] = '# === Bypass logic ===';
        $lines[] = 'set $webguard_block 0;';

        // Гео-блокировка: условие генерируется ТОЛЬКО при включённом разделе.
        // При geoblock_enabled = 0 нет и map, поэтому ссылаться на
        // $webguard_geo_block нельзя — nginx не стартует с unknown variable.
        if ($opts['geoblockEnabled']) {
            $lines[] = 'if ($webguard_geo_block = 1) {';
            $lines[] = '    set $webguard_block 1;';
            $lines[] = '}';
        }

        if ($opts['blacklistEnabled'] && $opts['blIpEnabled']) {
            $lines[] = '';
            $lines[] = '# IP Blacklist: форсирует блокировку независимо от GeoIP';
            $lines = array_merge($lines, $this->setFlag('$webguard_ip_blacklist', '1'));
        }

        if ($opts['whitelistEnabled'] && $opts['wlIpEnabled']) {
            $lines[] = '';
            $lines[] = '# IP Whitelist: сбрасывает блокировку';
            $lines = array_merge($lines, $this->setFlag('$webguard_ip_whitelist', '0'));
        }

        if ($opts['blacklistEnabled'] && $opts['blUrlEnabled']) {
            $lines[] = '';
            $lines[] = '# URL Blacklist: форсирует блокировку (приоритет выше GeoIP и IP-whitelist)';
            $lines = array_merge($lines, $this->setFlag('$webguard_url_blacklist', '1'));
        }

        if ($opts['whitelistEnabled'] && $opts['wlUrlEnabled']) {
            $lines[] = '';
            $lines[] = '# URL Whitelist: сбрасывает блокировку для заданных URL/масок';
            $lines = array_merge($lines, $this->setFlag('$webguard_url_whitelist', '0'));
        }

        if ($opts['botsEnabled']) {
            $lines = array_merge($lines, $this->setFlag('$webguard_is_bot', '0'));
        }

        if ($opts['whitelistEnabled'] && $opts['wlRefEnabled']) {
            $lines = array_merge($lines, $this->setFlag('$webguard_ref_whitelist', '0'));
        }

        if ($opts['bypassEnabled']) {
            $lines = array_merge($lines, $this->setNotEmptyFlag('$cookie__bypass'));

            // UTM и click-id уважают wl_utm_enabled, whitelist_enabled и
            // групповые флаги wl_utm_detect_* — ровно как в PHP
            // (WhitelistGuard::checkUtm + Tracking::clickGroups).
            if ($opts['whitelistEnabled'] && $opts['utmEnabled']) {
                foreach ($opts['utmKeys'] as $key) {
                    $lines = array_merge($lines, $this->setNotEmptyFlag('$arg_' . $key));
                }

                foreach ($opts['clickKeys'] as $key) {
                    $lines = array_merge($lines, $this->setNotEmptyFlag('$arg_' . $key));
                }
            }
        }

        if ($opts['captchaEnabled']) {
            $lines = array_merge($lines, $this->setNotEmptyFlag('$arg_' . Tracking::CAPTCHA_TOKEN));
        }

        return $lines;
    }

    /**
     * Генерирует блок, сбрасывающий блокировку при НЕПУСТОМ значении.
     *
     * ПОЧЕМУ НЕ '= 1'. Раньше для GET-параметров стояло
     *
     *     if ($arg_utm_source = 1) { set $webguard_block 0; }
     *
     * то есть требовалось, чтобы параметр БЫЛ РАВЕН единице. Настоящие значения
     * другие: `?utm_source=google`, `?gclid=CjwKCA...`, `?webguard_captcha_token=
     * <длинная строка>`. Условие не срабатывало никогда, поэтому после успешно
     * пройденной капчи блокировка СОХРАНЯЛАСЬ. Проверено на настоящем
     * nginx 1.27.4; в Joomla-эталоне стояла проверка наличия.
     *
     * ПОЧЕМУ НЕ ПРОСТО 'if ($var)'. В nginx ложью считаются И пустая строка,
     * И строка "0" — а PHP (`RequestContext::param()`) сравнивает с '', поэтому
     * `?utm_source=0` в PHP пропускает, а `if ($var)` — нет. Форма `!= ""`
     * совпадает с PHP на всех значениях, включая "0".
     *
     * ПОЧЕМУ ЭТО ЖЕ ДЛЯ КУКИ _bypass. `Response::sendCookies()` при включённой
     * валидации (значение по умолчанию) ПОДПИСЫВАЕТ значение куки:
     *
     *     $value = Security::hashData(serialize([$name, $value]), $key);
     *
     * поэтому браузер хранит не '1', а подпись длиной около 100 символов.
     * Условие `if ($cookie__bypass = "1")` не выполнялось НИКОГДА — nginx куку
     * «не видел», и посетитель после капчи снова получал блокировку. Проверено
     * на настоящем nginx: с `= "1"` подпись не пропускается, с `!= ""` —
     * пропускается, а без куки запрос по-прежнему блокируется.
     *
     * БЕЗОПАСНОСТЬ. nginx НЕ МОЖЕТ проверить подпись: ключ есть только у PHP.
     * Подделанная кука пройдёт nginx, но `Request::loadCookies()` отбросит
     * значение без валидной подписи, и PHP-конвейер заблокирует запрос по тем
     * же правилам (nginx и PHP генерируются из одних настроек). Это не ослабление:
     * в Joomla-оригинале кука и вовсе была сырой '1', то есть подделывалась
     * тривиально.
     *
     * Кавычки обязательны: без них nginx попытается разобрать значение как
     * выражение.
     *
     * @param string $variable Имя переменной nginx (с '$')
     * @return string[]
     */
    protected function setNotEmptyFlag($variable)
    {
        // Условие формируется ЗДЕСЬ, а не через setFlag(): setFlag() подставляет
        // знак '=', и получается 'if ($var = != "")' — невалидный конфиг
        // (nginx не стартует: «unexpected "!="»). Проверено.
        return [
            'if (' . $variable . ' != "") {',
            '    set $webguard_block 0;',
            '}',
        ];
    }

    /**
     * Генерирует блок if, сбрасывающий $webguard_block в 0.
     *
     * @param string      $variable
     * @param string      $value
     * @param string|null $condition
     * @return string[]
     */
    protected function setFlag($variable, $value, $condition = null)
    {
        return [
            'if (' . $variable . ' = ' . ($condition !== null ? $condition : '1') . ') {',
            '    set $webguard_block ' . $value . ';',
            '}',
        ];
    }

    /**
     * Логика переменной $webguard_log_block.
     *
     * @param bool $skipStatic
     * @return string[]
     */
    protected function blockLogLogic($skipStatic)
    {
        $lines   = [];
        $lines[] = '# === Block logging switch ===';
        $lines[] = 'set $webguard_log_block 0;';
        $lines[] = 'if ($webguard_block = 1) {';
        $lines[] = '    set $webguard_log_block 1;';
        $lines[] = '}';

        if ($skipStatic) {
            $lines[] = 'if ($webguard_is_static = 1) {';
            $lines[] = '    set $webguard_log_block 0;';
            $lines[] = '}';
        }

        return $lines;
    }

    /**
     * Финальная директива блокировки.
     *
     * Используется rewrite ... break вместо return + error_page: в
     * location-контексте Plesk серверный error_page переопределяет кастомную
     * страницу, поэтому HTML отдаётся напрямую, минуя proxy_pass.
     *
     * @param array<string, mixed> $opts
     * @return string[]
     */
    protected function locationBlock(array $opts)
    {
        $lines   = [];
        $lines[] = '# === Location-level block directive ===';
        $lines[] = '';
        $lines[] = 'if ($webguard_block) {';

        if ($opts['blockPage']) {
            $lines[] = '    rewrite ^ ' . $opts['blockHtmlUri'] . ' break;';
        } else {
            $lines[] = '    return ' . $opts['status'] . ';';
        }

        $lines[] = '}';
        $lines[] = '';

        if ($opts['logBlocks']) {
            $lines[] = 'access_log ' . $opts['logPath'] . ' webguard_block if=$webguard_log_block;';
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * Генерирует location{} страницы блокировки с СОБСТВЕННЫМ root.
     *
     * Зачем это нужно. Раньше связь «URI → файл» была неявной: rewrite менял
     * URI, а nginx искал файл относительно root САЙТА. Любое расхождение между
     * вычисленным путём и URI (например, лишний подкаталог webguard/ при
     * консольном запуске, когда @webroot неизвестен) давало 404 на странице
     * блокировки, причём синхронизация рапортовала об успехе.
     *
     * Теперь location задаёт собственный root, поэтому:
     *   - root сайта на отдачу страницы не влияет;
     *   - файл можно держать вне document root (рекомендуется /etc/nginx/):
     *     он больше не отдаётся по HTTP как обычная статика;
     *   - настройку webroot можно не задавать.
     *
     * ПОЧЕМУ root, А НЕ alias: alias в location, где URI был переписан
     * (rewrite), nginx запрещает — см. resolveBlockHtmlPath(). Проверяется
     * инвариант path === root . uri.
     *
     * ВАЖНО: это блок location{}, поэтому весь server-конфиг обязан
     * подключаться на уровне server{}. Вложить его в другой location{}
     * нельзя — nginx ответит «location directive is not allowed here».
     *
     * @param array<string, mixed> $opts
     * @return string[]
     */
    protected function blockPageLocation(array $opts)
    {
        if (!$opts['blockPage']) {
            return []; // жёсткая блокировка отдаёт return <status>, файла нет
        }

        $uri  = (string) $opts['blockHtmlUri'];
        $root = (string) $opts['blockHtmlRoot'];

        if ($uri === '' || $root === '') {
            return [];
        }

        // access_log ВНУТРЬ location НЕ добавляется, хотя это и кажется
        // логичным. Проверено на nginx 1.27.4: строка внутри location
        // ОТМЕНЯЕТ унаследованную из server{}, а не дополняет её. Тогда
        // заблокированные запросы исчезают из ОСНОВНОГО журнала сайта
        // (у Plesk это /var/www/vhosts/<сайт>/logs/access_log) — владелец
        // теряет статистику. Замер: до правки наш журнал 1 + журнал сайта 1,
        // после — наш 1, журнал сайта 0.
        //
        // Наследование и так работает: rewrite ... break завершает запрос
        // в этом location, где своего access_log нет, поэтому действует
        // строка из locationBlock() на уровне server{}.
        return [
            '# === Block page: URI -> файл (root сайта не используется) ===',
            'location = ' . $uri . ' {',
            '    root "' . str_replace('"', '', $root) . '";',
            '}',
        ];
    }
}
