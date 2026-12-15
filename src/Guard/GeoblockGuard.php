<?php

/**
 * Гео-блокировка по коду страны из заголовка.
 *
 * Порт AdvancedWebGuardGeoblock. Поисковые роботы пропускаются в обход
 * гео-блокировки (проверка по списку botdetect_known_bots).
 *
 * Пресеты стран вынесены в публичную константу — Settings использует их для
 * подстановки в geoblock_countries, как это делал конструктор плагина.
 *
 * @package alexdotby\webguard\Guard
 */

namespace alexdotby\webguard\Guard;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use alexdotby\webguard\Support\BotMatcher;
use alexdotby\webguard\Support\Csv;

class GeoblockGuard extends BaseGuard
{
    /**
     * Пресеты стран для быстрой настройки geoblock_countries.
     *
     * @var array<string, string> [ключ_пресета => коды_стран_через_запятую]
     */
    const PRESETS = [
        'cis' => 'RU,BY,KZ,KG,TJ,TM,UZ,AZ,AM,MD,UA,GE,LT,LV,EE',
        'cis_border' => 'RU,BY,KZ,KG,TJ,TM,UZ,AZ,AM,MD,UA,GE,LT,LV,EE,CN,MN,KP,TR,IR,AF,PL,FI,NO,RO,BG,HU,SK,CZ,IN,PK',
        'all' => 'AF,AL,DZ,AS,AD,AO,AI,AQ,AG,AR,AM,AW,AU,AT,AZ,BS,BH,BD,BB,BY,BE,BZ,BJ,BM,BT,BO,BQ,BA,BW,BV,BR,IO,BN,BG,BF,BI,CV,KH,CM,CA,KY,CF,TD,CL,CN,CX,CC,CO,KM,CG,CD,CK,CR,CI,HR,CU,CW,CY,CZ,DK,DJ,DM,DO,EC,EG,SV,GQ,ER,EE,SZ,ET,FK,FO,FJ,FI,FR,GF,PF,TF,GA,GM,GE,DE,GH,GI,GR,GL,GD,GP,GU,GT,GG,GN,GW,GY,HT,HM,VA,HN,HK,HU,IS,IN,ID,IR,IQ,IE,IM,IL,IT,JM,JP,JE,JO,KZ,KE,KI,KP,KR,KW,KG,LA,LV,LB,LS,LR,LY,LI,LT,LU,MO,MG,MW,MY,MV,ML,MT,MH,MQ,MR,MU,YT,MX,FM,MD,MC,MN,ME,MS,MA,MZ,MM,NA,NR,NP,NL,NC,NZ,NI,NE,NG,NU,NF,MK,MP,NO,OM,PK,PW,PS,PA,PG,PY,PE,PH,PN,PL,PT,PR,QA,RE,RO,RU,RW,BL,SH,KN,LC,MF,PM,VC,WS,SM,ST,SA,SN,RS,SC,SL,SG,SX,SK,SI,SB,SO,ZA,GS,SS,ES,LK,SD,SR,SJ,SE,CH,SY,TW,TJ,TZ,TH,TL,TG,TK,TO,TT,TN,TR,TM,TC,TV,UG,UA,AE,GB,US,UM,UY,UZ,VU,VE,VN,VG,VI,WF,EH,YE,ZM,ZW',
    ];

    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param Blocker             $blocker
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        Blocker $blocker,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        parent::__construct($settings, $logger, $blocker, $captcha, $config);
    }

    /**
     * Проверяет страну посетителя и блокирует (или показывает капчу).
     *
     * @param RequestContext $ctx
     * @return bool всегда false: блокировка не возвращает управление
     */
    public function check(RequestContext $ctx)
    {
        if (!$this->settings->bool('geoblock_enabled')) {
            return false;
        }

        // Поисковые роботы пропускаются без проверки страны.
        $knownBots = Csv::knownBots($this->settings->string('botdetect_known_bots', ''));
        if (BotMatcher::isSearchBot($ctx->getUserAgent(), $knownBots)) {
            return false;
        }

        if ($ctx->getCountry() === '') {
            $this->logger->event('GEOBLOCK_MISSING', 'Country code header not present or empty');

            if ($this->settings->string('geoblock_missing_action', 'allow') === 'deny') {
                $this->blockOrCaptcha('GEOBLOCK_MISSING');
            }

            return false;
        }

        $countries = RequestContext::countries($this->settings->string('geoblock_countries', ''));
        if ($countries === []) {
            return false; // список пуст — блокировать нечего
        }

        $mode   = $this->settings->string('geoblock_mode', 'blacklist');
        $inList = in_array($ctx->getCountry(), $countries, true);

        $shouldBlock = ($mode === 'blacklist' && $inList)
            || ($mode === 'whitelist' && !$inList);

        if ($shouldBlock) {
            $this->blockOrCaptcha('GEOBLOCK_' . $ctx->getCountry());
        }

        return false;
    }
}
