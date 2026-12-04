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
 * СОВМЕСТИМОСТЬ: поддержка SameSite в yii\web\Cookie появилась только в
 * yii2 2.0.21 (CHANGELOG: Enh #17353). Более ранние версии играют роль
 * «чёрного ящика», который молча теряет свойство и отдаёт Set-Cookie без
 * SameSite, поэтому там заголовок формируется вручную — как это делал
 * исходный Joomla-плагин. Проверка выполняется по факту (property_exists),
 * а не по номеру версии.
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

    /**
     * @var string SameSite-политика.
     *
     * Значение задано ЛИТЕРАЛОМ, а не через Cookie::SAME_SITE_LAX: эта
     * константа есть только с yii2 2.0.21, и обращение к ней в объявлении
     * свойства уронило бы приложение на 2.0.13–2.0.18 с
     * «Undefined class constant».
     *
     * Lax обязателен: со Strict кука не отправится при внешнем переходе,
     * а именно по внешним переходам и работают UTM-метки.
     */
    public $sameSite = 'Lax';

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

        if ($this->supportsSameSite()) {
            Yii::$app->getResponse()->cookies->add(new Cookie([
                'name' => $this->name,
                'value' => '1',
                'expire' => time() + $this->ttl,
                'path' => $this->path,
                'secure' => $secure,
                'httpOnly' => $this->httpOnly,
                'sameSite' => $this->sameSite,
            ]));

            return;
        }

        // yii2 < 2.0.21: SameSite в Cookie отсутствует, формируем заголовок сами.
        Yii::$app->getResponse()->headers->add('Set-Cookie', $this->buildSetCookieHeader($secure));
    }

    /**
     * Поддерживает ли установленный yii\web\Cookie политику SameSite.
     *
     * @return bool
     */
    public function supportsSameSite()
    {
        return property_exists(Cookie::class, 'sameSite');
    }

    /**
     * Заголовок Set-Cookie для версий Yii без поддержки SameSite.
     *
     * Повторяет формат из AdvancedWebGuardUtils::setBypassCookie().
     *
     * @param bool $secure
     * @return string
     */
    protected function buildSetCookieHeader($secure)
    {
        $header = $this->name . '=1; Path=' . $this->path;

        if ($this->httpOnly) {
            $header .= '; HttpOnly';
        }

        if ($this->ttl > 0) {
            $header .= '; Max-Age=' . $this->ttl;
        }

        if ($secure) {
            $header .= '; Secure';
        }

        if ($this->sameSite !== '') {
            $header .= '; SameSite=' . $this->sameSite;
        }

        return $header;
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
