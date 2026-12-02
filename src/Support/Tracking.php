<?php

declare(strict_types=1);

namespace acme\webguard\Support;

/**
 * UTM-метки и клик-идентификаторы рекламных систем.
 *
 * Перенос статических массивов AdvancedWebGuardUtils. Единый источник правды:
 * при добавлении нового click-id достаточно поправить соответствующий массив,
 * и он автоматически попадёт и в ContextFactory, и в NginxConfigBuilder,
 * и в правила WhitelistGuard.
 *
 * @package acme\webguard\Support
 */
final class Tracking
{
    /** @var string[] Стандартные UTM-ключи */
    public const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /** @var string[] Google Ads click IDs */
    public const CLICK_GOOGLE = ['gclid', 'wbraid', 'gbraid'];

    /** @var string[] Яндекс.Директ click IDs */
    public const CLICK_YANDEX = ['yclid', 'ysclid'];

    /** @var string[] Facebook / Instagram click IDs */
    public const CLICK_FACEBOOK = ['fbclid'];

    /** @var string[] Прочие click IDs */
    public const CLICK_OTHER = [
        'dclid', 'twclid', 'msclkid', 'li_fat_id', 'ttclid', 'obclid', 'pbid', 'redclid', 'sccid',
    ];

    /** @var string Имя GET-параметра с токеном Яндекс SmartCaptcha */
    public const CAPTCHA_TOKEN = 'webguard_captcha_token';

    /** @var string Имя куки обхода блокировок */
    public const BYPASS_COOKIE = '_bypass';

    /**
     * Все click-ID ключи (для сбора контекста и генерации nginx-конфига).
     *
     * @return string[]
     */
    public static function allClickKeys(): array
    {
        return array_merge(self::CLICK_GOOGLE, self::CLICK_YANDEX, self::CLICK_FACEBOOK, self::CLICK_OTHER);
    }

    /**
     * Группы click-ID с привязкой к флагу настройки.
     *
     * @return array<string, string[]> [ключ_настройки => [click-id, ...]]
     */
    public static function clickGroups(): array
    {
        return [
            'wl_utm_detect_gclid'  => self::CLICK_GOOGLE,
            'wl_utm_detect_yclid'  => self::CLICK_YANDEX,
            'wl_utm_detect_fbclid' => self::CLICK_FACEBOOK,
            'wl_utm_detect_other'  => self::CLICK_OTHER,
        ];
    }

    /**
     * Все GET-параметры, которые собирает контекст запроса.
     *
     * @return string[]
     */
    public static function allParamKeys(): array
    {
        return array_merge(self::UTM_KEYS, self::allClickKeys(), [self::CAPTCHA_TOKEN]);
    }
}
