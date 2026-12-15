<?php

/**
 * Форма настроек WebGuard.
 *
 * Заменяет <config><fields> из Joomla-манифеста: типы, дефолты и валидация
 * теперь в одном месте, а не размазаны между XML и кодом. Именно из-за
 * рассинхрона XML ↔ код в плагине возникали расхождения дефолтов
 * (whitelist_enabled=0 в XML против 1 в коде).
 *
 * В PHP 7.1 нет типизированных свойств, поэтому типы описываются в rules().
 *
 * @package alexdotby\webguard\Model
 */

namespace alexdotby\webguard\Model;

use alexdotby\webguard\Guard\GeoblockGuard;
use alexdotby\webguard\Support\Ip;
use yii\base\Model;

class SettingsForm extends Model
{
    // Общие
    public $cache_ttl = 86400;
    public $block_page_template = '';
    public $block_http_status = 403;

    // Гео
    public $geoblock_enabled = 0;
    public $geoblock_mode = 'blacklist';
    public $geoblock_preset = '';
    public $geoblock_countries = '';
    public $geoblock_header_key = 'X-Geoip-Country-Code';
    public $geoblock_missing_action = 'allow';

    // Белый список
    public $whitelist_enabled = 0;
    public $whitelist_log = 1;
    public $wl_utm_enabled = 1;
    public $wl_utm_mode = 'any';
    public $wl_utm_sources = '';
    public $wl_utm_case_sensitive = 0;
    public $wl_utm_cookie_ttl = 2592000;
    public $wl_utm_cookie_secure = 1;
    public $wl_utm_detect_gclid = 1;
    public $wl_utm_detect_yclid = 1;
    public $wl_utm_detect_fbclid = 1;
    public $wl_utm_detect_other = 1;
    public $wl_ip_enabled = 0;
    public $wl_ip_list = '';
    public $wl_ref_enabled = 0;
    public $wl_ref_domains = '';
    public $wl_url_enabled = 0;
    public $wl_url_list = '';

    // Чёрный список
    public $blacklist_enabled = 0;
    public $bl_ip_enabled = 0;
    public $bl_ip_list = '';
    public $bl_url_enabled = 0;
    public $bl_url_list = '';

    // Капча
    public $captcha_enabled = 0;
    public $captcha_server_key = '';
    public $captcha_client_key = '';
    public $captcha_lang = 'ru';
    public $captcha_invisible = 0;
    public $captcha_verify_timeout = 5;

    // Боты
    public $botdetect_enabled = 0;
    public $botdetect_dns_verify = 1;
    public $botdetect_whois_fallback = 1;
    public $botdetect_known_bots = '';
    public $botdetect_country_bypass = '';

    // Логирование
    public $logger_enabled = 1;
    public $logger_db_ttl = 30;
    public $logger_log_geoblock = 1;
    public $logger_log_fakebot = 1;
    public $logger_log_whitelist = 1;
    public $logger_log_blacklist = 1;
    public $logger_log_info = 0;
    public $logger_skip_static = 1;
    public $logger_static_ext = '';

    // Синхронизация nginx
    public $geoblock_sync_server = 0;
    public $geoblock_sync_conf_path = '';
    public $geoblock_sync_maps_path = '';
    public $geoblock_sync_test_cmd = 'nginx -t';
    public $geoblock_sync_reload_cmd = 'nginx -s reload';
    public $geoblock_sync_bypass = 1;
    public $geoblock_sync_bots = 1;
    public $geoblock_sync_block_page = 1;
    public $geoblock_sync_log_blocks = 1;
    public $geoblock_sync_log_path = '';
    public $geoblock_sync_log_skip_static = 1;
    public $geoblock_sync_show_hint = 1;
    public $webroot = '';

    public $geoip_var = '$geoip2_data_country_code';

    /**
     * {@inheritdoc}
     * @return array
     */
    public function rules()
    {
        return [
            // Числовые параметры
            [['cache_ttl', 'logger_db_ttl', 'wl_utm_cookie_ttl', 'captcha_verify_timeout'], 'integer', 'min' => 0],
            [['cache_ttl'], 'integer', 'min' => 60],

            // Статус блокировки — только 403/404/503
            [['block_http_status'], 'in', 'range' => [403, 404, 503]],

            // Флаги (0/1)
            [[
                'geoblock_enabled', 'whitelist_enabled', 'whitelist_log',
                'wl_utm_enabled', 'wl_utm_case_sensitive', 'wl_utm_cookie_secure',
                'wl_utm_detect_gclid', 'wl_utm_detect_yclid', 'wl_utm_detect_fbclid', 'wl_utm_detect_other',
                'wl_ip_enabled', 'wl_ref_enabled', 'wl_url_enabled',
                'blacklist_enabled', 'bl_ip_enabled', 'bl_url_enabled',
                'captcha_enabled', 'captcha_invisible',
                'botdetect_enabled', 'botdetect_dns_verify', 'botdetect_whois_fallback',
                'logger_enabled', 'logger_log_geoblock', 'logger_log_fakebot',
                'logger_log_whitelist', 'logger_log_blacklist', 'logger_log_info', 'logger_skip_static',
                'geoblock_sync_server', 'geoblock_sync_bypass', 'geoblock_sync_bots',
                'geoblock_sync_block_page', 'geoblock_sync_log_blocks', 'geoblock_sync_log_skip_static',
                'geoblock_sync_show_hint',
            ], 'boolean'],

            // Режимы
            [['geoblock_mode'], 'in', 'range' => ['blacklist', 'whitelist']],
            [['geoblock_missing_action'], 'in', 'range' => ['allow', 'deny']],
            [['wl_utm_mode'], 'in', 'range' => ['any', 'strict']],
            [['geoblock_preset'], 'in', 'range' => array_merge([''], array_keys(GeoblockGuard::PRESETS))],
            [['captcha_lang'], 'in', 'range' => ['ru', 'en', 'uk', 'tr', 'kk', 'uz', 'ka', 'az', 'hy', 'be']],

            // Строки
            [[
                'block_page_template', 'geoblock_countries', 'geoblock_header_key',
                'wl_utm_sources', 'wl_ip_list', 'wl_ref_domains', 'wl_url_list',
                'bl_ip_list', 'bl_url_list',
                'captcha_server_key', 'captcha_client_key',
                'botdetect_known_bots', 'botdetect_country_bypass',
                'logger_static_ext',
                'geoblock_sync_conf_path', 'geoblock_sync_maps_path',
                'geoblock_sync_test_cmd', 'geoblock_sync_reload_cmd', 'geoblock_sync_log_path',
                'geoip_var', 'webroot',
            ], 'string'],

            // Списки IP/CIDR — построчная проверка
            [['wl_ip_list', 'bl_ip_list'], 'validateIpList'],

            // Список ботов — формат
            // ИмяБота:домен1,домен2[;owner=токен1|токен2][;range=CIDR,CIDR]
            [['botdetect_known_bots'], 'validateKnownBots'],

            // Ключи капчи обязательны при включённой капче
            [['captcha_server_key', 'captcha_client_key'], 'required',
                'when' => function (SettingsForm $model) {
                    return (bool) (int) $model->captcha_enabled;
                },
                'whenClient' => 'function(){return $("#settingsform-captcha_enabled").val()==="1";}',
                'message' => 'При включённой SmartCaptcha нужно указать оба ключа.',
            ],

            // Пути синхронизации обязательны при включённой синхронизации
            [['geoblock_sync_conf_path', 'geoblock_sync_maps_path'], 'required',
                'when' => function (SettingsForm $model) {
                    return (bool) (int) $model->geoblock_sync_server;
                },
                'message' => 'Укажите пути к конфигам nginx.',
            ],
        ];
    }

    /**
     * Проверяет, что каждая непустая строка списка — валидный IP или CIDR.
     *
     * @param string $attribute
     * @return void
     */
    public function validateIpList($attribute)
    {
        $value = $this->$attribute;
        $split = preg_split('/\r\n|\r|\n/', (string) $value);
        if ($split === false) {
            return;
        }

        foreach ($split as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $ip = $line;
            if (strpos($line, '/') !== false) {
                $parts = explode('/', $line, 2);
                $ip    = $parts[0];
                $mask  = $parts[1];

                if (!ctype_digit($mask) || (int) $mask < 0 || (int) $mask > 128) {
                    $this->addError($attribute, 'Некорректная маска подсети: ' . $line);

                    return;
                }
            }

            if (!Ip::isValid($ip)) {
                $this->addError($attribute, 'Некорректный IP-адрес: ' . $line);

                return;
            }
        }
    }

    /**
     * Проверяет формат списка известных ботов.
     *
     * Ожидается «ИмяБота:домен1,домен2[;owner=слово1|слово2][;range=CIDR]».
     * Необязательные части проверяются отдельно: без этого `range=` с
     * CIDR или опечатка в `owner=` сохранялись бы молча, а робот потом
     * просто не опознавался.
     *
     * @param string $attribute
     * @return void
     */
    public function validateKnownBots($attribute)
    {
        $value = $this->$attribute;
        $split = preg_split('/\r\n|\r|\n/', (string) $value);
        if ($split === false) {
            return;
        }

        foreach ($split as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (strpos($line, ':') === false) {
                $this->addError($attribute, 'Ожидается формат «ИмяБота:домен1,домен2»: ' . $line);

                return;
            }

            $parts = explode(':', $line, 2);
            if (trim($parts[0]) === '' || trim($parts[1]) === '') {
                $this->addError($attribute, 'Пустое имя бота или пустой список доменов: ' . $line);

                return;
            }

            // Хвост после ';' — необязательные части owner=/range=.
            $chunks = explode(';', $parts[1]);
            $domains = trim(array_shift($chunks));

            foreach ($chunks as $chunk) {
                $chunk = trim($chunk);

                if ($chunk === '') {
                    continue;
                }

                if (strncmp($chunk, 'owner=', 6) === 0) {
                    if (trim(substr($chunk, 6)) === '') {
                        $this->addError($attribute, 'Пустой список владельцев в «owner=»: ' . $line);

                        return;
                    }

                    continue;
                }

                if (strncmp($chunk, 'range=', 6) === 0) {
                    if (!$this->hasValidRanges(substr($chunk, 6))) {
                        $this->addError($attribute, 'Некорректный IP/CIDR в «range=»: ' . $line);

                        return;
                    }

                    continue;
                }

                $this->addError($attribute, 'Неизвестная часть «' . $chunk . '» (ожидается owner= или range=): ' . $line);

                return;
            }

            // Доменов может не быть, если робот задан только сетью.
            if ($domains === '' && count($chunks) === 0) {
                $this->addError($attribute, 'Не указаны ни домены, ни owner=/range=: ' . $line);

                return;
            }
        }
    }

    /**
     * Проверяет список CIDR/адресов из части range=.
     *
     * @param string $raw
     * @return bool
     */
    protected function hasValidRanges($raw)
    {
        $items = explode(',', $raw);
        $seen  = 0;

        foreach ($items as $item) {
            $item = trim($item);

            if ($item === '') {
                continue;
            }

            $ip = $item;

            if (strpos($item, '/') !== false) {
                $pair = explode('/', $item, 2);
                $ip     = $pair[0];
                $mask   = $pair[1];

                if ($mask === '' || !ctype_digit($mask) || (int) $mask > 32) {
                    return false;
                }
            }

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return false;
            }

            $seen++;
        }

        return $seen > 0;
    }

    /**
     * {@inheritdoc}
     * @return array
     */
    public function attributeLabels()
    {
        return [
            'cache_ttl' => 'Время жизни кэша (сек)',
            'block_page_template' => 'Шаблон страницы блокировки',
            'block_http_status' => 'HTTP-статус блокировки',
            'geoblock_enabled' => 'Включить гео-блокировку',
            'geoblock_mode' => 'Режим',
            'geoblock_preset' => 'Пресет списка стран',
            'geoblock_countries' => 'Список стран',
            'geoblock_header_key' => 'Ключ заголовка страны',
            'geoblock_missing_action' => 'Действие при отсутствии заголовка',
            'whitelist_enabled' => 'Включить белый список',
            'whitelist_log' => 'Логировать пропуски',
            'wl_utm_enabled' => 'Включить UTM-проверку',
            'wl_utm_mode' => 'Режим UTM',
            'wl_utm_sources' => 'Разрешённые utm_source',
            'wl_utm_case_sensitive' => 'Регистрозависимое сравнение',
            'wl_utm_cookie_ttl' => 'Время жизни куки _bypass (сек)',
            'wl_utm_cookie_secure' => 'Кука только по HTTPS',
            'wl_ip_enabled' => 'Включить IP-проверку',
            'wl_ip_list' => 'Список IP/CIDR (белый)',
            'wl_ref_enabled' => 'Включить Referrer-проверку',
            'wl_ref_domains' => 'Список доменов',
            'wl_url_enabled' => 'Включить URL-проверку',
            'wl_url_list' => 'Список URL / масок (белый)',
            'blacklist_enabled' => 'Включить чёрный список',
            'bl_ip_enabled' => 'Включить IP-блокировку',
            'bl_ip_list' => 'Список IP/CIDR (чёрный)',
            'bl_url_enabled' => 'Включить URL-блокировку',
            'bl_url_list' => 'Список URL / масок (чёрный)',
            'captcha_enabled' => 'Включить SmartCaptcha',
            'captcha_server_key' => 'Серверный ключ',
            'captcha_client_key' => 'Клиентский ключ',
            'captcha_lang' => 'Язык виджета',
            'captcha_invisible' => 'Невидимая капча',
            'captcha_verify_timeout' => 'Таймаут верификации (сек)',
            'botdetect_enabled' => 'Включить проверку роботов',
            'botdetect_dns_verify' => 'DNS-проверка',
            'botdetect_whois_fallback' => 'WHOIS-фолбэк',
            'botdetect_known_bots' => 'Известные поисковые роботы',
            'botdetect_country_bypass' => 'Страны-исключения для ботов',
            'logger_enabled' => 'Включить логирование',
            'logger_db_ttl' => 'Срок хранения (дней)',
            'logger_log_geoblock' => 'Логировать гео-блокировку',
            'logger_log_fakebot' => 'Логировать фейк-ботов',
            'logger_log_whitelist' => 'Логировать белый список',
            'logger_log_blacklist' => 'Логировать чёрный список',
            'logger_log_info' => 'Логировать INFO',
            'logger_skip_static' => 'Исключить статику из лога БД',
            'logger_static_ext' => 'Расширения статики',
            'geoblock_sync_server' => 'Синхронизировать с nginx',
            'geoblock_sync_conf_path' => 'Путь к конфигу nginx (location)',
            'geoblock_sync_maps_path' => 'Путь к maps-конфигу nginx',
            'geoblock_sync_test_cmd' => 'Команда проверки nginx',
            'geoblock_sync_reload_cmd' => 'Команда reload nginx',
            'geoblock_sync_bypass' => 'UTM-bypass в nginx',
            'geoblock_sync_bots' => 'Пропуск ботов в nginx',
            'geoblock_sync_block_page' => 'Страница блокировки в nginx',
            'geoblock_sync_log_blocks' => 'Лог блокировок nginx',
            'geoblock_sync_log_path' => 'Путь к логу блокировок nginx (access_log; PHP сюда не пишет)',
            'geoblock_sync_log_skip_static' => 'Исключить статику из лога nginx',
            'geoblock_sync_show_hint' => 'Показывать подсказку',
            'geoip_var' => 'Переменная nginx с кодом страны',
            'webroot' => 'Каталог для страницы блокировки',
        ];
    }

    /**
     * {@inheritdoc}
     * @return string
     */
    public function formName()
    {
        return 'SettingsForm';
    }
}
