<?php

/**
 * Установка долгоживущей куки _bypass.
 *
 * В Joomla-плагине заголовок Set-Cookie формировался вручную, потому что
 * PHP 5.3 не умел SameSite. В Yii2 это делается штатным объектом Cookie —
 * с корректным SameSite=Lax и Secure только по HTTPS.
 *
 * Кука ставится в двух случаях:
 *   1. посетитель пришёл с UTM/click-id или с доверенного referrer'а;
 *   2. посетитель успешно прошёл SmartCaptcha.
 *
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use alexdotby\webguard\Support\Tracking;
use Yii;
use yii\base\Component;
use yii\web\Cookie;

class BypassCookie extends Component
{
    /** @var string Имя куки */
    public $name = Tracking::BYPASS_COOKIE;

    /** @var int Время жизни в секундах */
    public $ttl = 2592000; // 30 дней

    /** @var bool Ставить Secure только при HTTPS */
    public $secureOnly = true;

    /** @var string SameSite-политика. Lax обязателен: с Strict кука не отправится при внешнем переходе */
    public $sameSite = Cookie::SAME_SITE_LAX;

    /** @var string Путь */
    public $path = '/';

    /** @var bool HttpOnly (кука не нужна JS — так безопаснее) */
    public $httpOnly = true;

    /**
     * Настраивает куку из Settings.
     *
     * @param Settings $settings
     * @return void
     */
    public function configureFrom(Settings $settings)
    {
        $this->ttl        = $settings->int('wl_utm_cookie_ttl', 2592000);
        $this->secureOnly = $settings->bool('wl_utm_cookie_secure', true);
    }

    /**
     * Добавляет куку _bypass в текущий ответ.
     *
     * Повторный вызов в рамках одного запроса безопасен: Yii перезапишет
     * коллекцию по имени.
     *
     * @return void
     */
    public function set()
    {
        $secure = $this->secureOnly ? $this->isHttps() : false;

        Yii::$app->getResponse()->cookies->add(new Cookie([
            'name' => $this->name,
            'value' => '1',
            'expire' => time() + $this->ttl,
            'path' => $this->path,
            'secure' => $secure,
            'httpOnly' => $this->httpOnly,
            'sameSite' => $this->sameSite,
        ]));
    }

    /**
     * Проверяет, является ли текущее соединение HTTPS.
     *
     * Учитывает прокси-заголовки через Request::getIsSecureConnection(),
     * если в приложении настроены trustedHosts/secureHeaders.
     *
     * @return bool
     */
    public function isHttps()
    {
        $request = Yii::$app->getRequest();

        return method_exists($request, 'getIsSecureConnection') && $request->getIsSecureConnection();
    }
}
