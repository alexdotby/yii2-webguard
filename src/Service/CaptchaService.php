<?php

/**
 * Яндекс SmartCaptcha: рендер виджета и серверная верификация токена.
 *
 * Порт AdvancedWebGuardCaptcha. Отличия от Joomla-версии:
 *   - HTTP-запрос через yii\httpclient вместо file_get_contents + stream_context;
 *   - JS регистрируется через Yii::$app->view->registerJs();
 *   - URL берётся из Request, а не из JURI.
 *
 * Механика «не делать 302, а вернуть true и убрать токен из URL через
 * history.replaceState» перенесена без изменений: при редиректе кука _bypass,
 * установленная в том же ответе, нестабильно доходит до браузера
 * (SameSite=Lax + 302).
 *
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use alexdotby\webguard\Dto\RequestContext;
use alexdotby\webguard\Factory\ContextFactory;
use alexdotby\webguard\Support\Tracking;
use Yii;
use yii\base\Component;
use yii\helpers\Json;
use yii\httpclient\Client;
use yii\web\View;

class CaptchaService extends Component
{
    /** @var string Категория переводов пакета (см. registerTranslations в Webguard) */
    const MESSAGE_CATEGORY = 'alexdotby/webguard';

    /** @var string Эндпоинт верификации токена */
    const VERIFY_URL = 'https://smartcaptcha.yandexcloud.net/validate';

    /** @var string Источник скрипта виджета */
    const SCRIPT_URL = 'https://smartcaptcha.yandexcloud.net/captcha.js';

    /** @var string ID контейнера виджета */
    const CONTAINER_ID = 'webguard-captcha-container';

    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var BypassCookie */
    private $bypassCookie;

    /** @var Client|null */
    private $httpClient;

    /**
     * @param Settings      $settings
     * @param Logger        $logger
     * @param BypassCookie  $bypassCookie
     * @param Client|null   $httpClient
     * @param array         $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        BypassCookie $bypassCookie,
        Client $httpClient = null,
        array $config = []
    ) {
        $this->settings     = $settings;
        $this->logger       = $logger;
        $this->bypassCookie = $bypassCookie;
        $this->httpClient   = $httpClient;

        parent::__construct($config);
    }

    /**
     * Заданы ли оба ключа (иначе капча считается ненастроенной).
     *
     * @return bool
     */
    public function isConfigured()
    {
        return $this->serverKey() !== '' && $this->clientKey() !== '';
    }

    /**
     * Обрабатывает токен капчи из запроса.
     *
     * @param RequestContext $ctx
     * @return bool true — токен валиден, кука _bypass установлена,
     *              запрос нужно пропустить дальше без редиректа
     */
    public function handleVerification(RequestContext $ctx)
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $token = $ctx->param(Tracking::CAPTCHA_TOKEN);
        if ($token === '') {
            return false;
        }

        if (!$this->verifyToken($token, $ctx->getIp())) {
            return false;
        }

        $this->bypassCookie->set();
        $this->logger->event('CAPTCHA_OK', 'SmartCaptcha verified successfully');

        return true;
    }

    /**
     * Регистрирует JS-скрипт, убирающий токен капчи из адресной строки.
     *
     * history.replaceState() не вызывает навигацию и не мешает куке _bypass.
     *
     * @return void
     */
    public function registerUrlCleanup()
    {
        $js = '(function(){try{'
            . 'var H=window.location.href,q=H.indexOf("?");'
            . 'if(q===-1)return;'
            . 'var base=H.substring(0,q),hash="",h=H.indexOf("#",q);'
            . 'if(h!==-1){hash=H.substring(h);H=H.substring(0,h);}'
            . 'var p=H.substring(q+1).split("&"),o=[];'
            . 'for(var i=0;i<p.length;i++){'
            . 'if(p[i]!==""&&p[i].indexOf("' . Tracking::CAPTCHA_TOKEN . '=")!==0){o.push(p[i]);}'
            . '}'
            . 'var url=base+(o.length?"?"+o.join("&"):"")+hash;'
            . 'if(window.history&&window.history.replaceState){window.history.replaceState(null,"",url);}'
            . '}catch(e){}})();';

        Yii::$app->getView()->registerJs($js, View::POS_END, 'webguard-captcha-url-cleanup');
    }

    /**
     * HTML + JS виджета SmartCaptcha (вставляется вместо {{captcha_widget}}).
     *
     * @param bool $useCurrentLocation Заменить жёсткий URL на window.location.href.
     *                                 Нужно для статической страницы nginx, где URL
     *                                 запроса на момент генерации неизвестен.
     * @return string
     */
    public function widget($useCurrentLocation = false)
    {
        if (!$this->isConfigured()) {
            return '<!-- SmartCaptcha not configured -->';
        }

        $lang      = $this->settings->string('captcha_lang', 'ru');
        $invisible = $this->settings->bool('captcha_invisible', false);
        $clientKey = $this->clientKey();

        // Уникальное имя колбэка — на случай нескольких виджетов на странице.
        $callbackName = 'awgCaptchaLoad_' . substr(md5($clientKey), 0, 8);

        // URL текущей страницы без токена капчи — как JS-строка.
        $targetUrl = $useCurrentLocation
            ? 'window.location.href'
            : Json::htmlEncode($this->currentUrl());

        $siteKey = Json::htmlEncode($clientKey);
        $hl      = Json::htmlEncode($lang);
        $inv     = $invisible ? 'true' : 'false';

        return '<script src="' . self::SCRIPT_URL . '?render=onload&onload=' . $callbackName . '" defer></script>' . "\n"
            . '<p>' . Yii::t(self::MESSAGE_CATEGORY, 'Пройдите проверку, чтобы продолжить:') . '</p>' . "\n"
            . '<div id="' . self::CONTAINER_ID . '"></div>' . "\n"
            . '<script>' . "\n"
            . 'function ' . $callbackName . '() {' . "\n"
            . '  if (window.smartCaptcha) {' . "\n"
            . '    var widget = window.smartCaptcha.render(' . Json::htmlEncode(self::CONTAINER_ID) . ', {' . "\n"
            . '      sitekey: ' . $siteKey . ',' . "\n"
            . '      hl: ' . $hl . ',' . "\n"
            . '      invisible: ' . $inv . ',' . "\n"
            . '      callback: function(token) {' . "\n"
            . '        var sep = ' . $targetUrl . '.indexOf("?") === -1 ? "?" : "&";' . "\n"
            . '        location.href = ' . $targetUrl . ' + sep + "' . Tracking::CAPTCHA_TOKEN . '=" + encodeURIComponent(token);' . "\n"
            . '      }' . "\n"
            . '    });' . "\n"
            . ($invisible ? '    widget.execute();' . "\n" : '')
            . '  }' . "\n"
            . '}' . "\n"
            . '</script>' . "\n";
    }

    /**
     * Текущий URL без параметра с токеном капчи.
     *
     * @return string
     */
    public function currentUrl()
    {
        $request = Yii::$app->getRequest();
        $url     = ContextFactory::requestUri($request);

        $parts = explode('?', $url, 2);
        if (count($parts) === 1) {
            return $url;
        }

        $path  = $parts[0];
        $query = $parts[1];

        parse_str($query, $params);
        unset($params[Tracking::CAPTCHA_TOKEN]);

        $query = http_build_query($params);

        return $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Отправляет токен на /validate и проверяет ответ.
     *
     * @param string $token
     * @param string $ip
     * @return bool
     */
    public function verifyToken($token, $ip)
    {
        $client  = $this->httpClient !== null ? $this->httpClient : new Client();
        $timeout = $this->settings->int('captcha_verify_timeout', 5);

        try {
            $response = $client->createRequest()
                ->setMethod('POST')
                ->setUrl(self::VERIFY_URL)
                ->setData([
                    'secret' => $this->serverKey(),
                    'token' => $token,
                    'ip' => $ip,
                ])
                ->setOptions(['timeout' => $timeout])
                ->send();

            if (!$this->isSuccessfulResponse($response)) {
                $this->logger->event(
                    'CAPTCHA_FAIL',
                    'SmartCaptcha API returned status ' . $response->getStatusCode()
                );

                return false;
            }

            $data = $response->getData();

            if (!is_array($data)) {
                $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha invalid JSON response');

                return false;
            }

            if (isset($data['status']) && $data['status'] === 'ok') {
                return true;
            }

            $message = isset($data['message']) ? $data['message'] : Json::encode($data);
            $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha rejected: ' . (string) $message);

            return false;
        } catch (\Exception $e) {
            $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha API unreachable: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Успешен ли HTTP-ответ (любой 2xx).
     *
     * Намеренно НЕ используется $response->isOk: до yii2-httpclient 2.0.16
     * он реализован как strncmp('20', $statusCode, 2), то есть считает
     * успешными только 200–209, а 201/202/204 и прочие 2xx — ошибкой
     * (bug #240, исправлен в 2.0.16). Своя проверка по диапазону делает
     * пакет независимым от версии httpclient и снимает требование ^2.0.16.
     *
     * @param \yii\httpclient\Response $response
     * @return bool
     */
    protected function isSuccessfulResponse($response)
    {
        $statusCode = (int) $response->getStatusCode();

        return $statusCode >= 200 && $statusCode < 300;
    }

    /**
     * Серверный ключ.
     *
     * @return string
     */
    public function serverKey()
    {
        return $this->settings->string('captcha_server_key', '');
    }

    /**
     * Клиентский ключ (site key).
     *
     * @return string
     */
    public function clientKey()
    {
        return $this->settings->string('captcha_client_key', '');
    }
}
