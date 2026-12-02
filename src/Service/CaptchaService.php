<?php

declare(strict_types=1);

namespace acme\webguard\Service;

use acme\webguard\Dto\RequestContext;
use acme\webguard\Factory\ContextFactory;
use acme\webguard\Support\Tracking;
use Yii;
use yii\base\Component;
use yii\helpers\Json;
use yii\httpclient\Client;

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
 * @package acme\webguard\Service
 */
class CaptchaService extends Component
{
    /** @var string Эндпоинт верификации токена */
    public const VERIFY_URL = 'https://smartcaptcha.yandexcloud.net/validate';

    /** @var string Источник скрипта виджета */
    public const SCRIPT_URL = 'https://smartcaptcha.yandexcloud.net/captcha.js';

    /** @var string ID контейнера виджета */
    public const CONTAINER_ID = 'webguard-captcha-container';

    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly BypassCookie $bypassCookie,
        private ?Client $httpClient = null,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    /**
     * Заданы ли оба ключа (иначе капча считается ненастроенной).
     */
    public function isConfigured(): bool
    {
        return $this->serverKey() !== '' && $this->clientKey() !== '';
    }

    /**
     * Обрабатывает токен капчи из запроса.
     *
     * @return bool true — токен валиден, кука _bypass установлена,
     *              запрос нужно пропустить дальше без редиректа
     */
    public function handleVerification(RequestContext $ctx): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $token = $ctx->param(Tracking::CAPTCHA_TOKEN);
        if ($token === '') {
            return false;
        }

        if (!$this->verifyToken($token, $ctx->ip)) {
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
     */
    public function registerUrlCleanup(): void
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

        Yii::$app->getView()->registerJs($js, \yii\web\View::POS_END, 'webguard-captcha-url-cleanup');
    }

    /**
     * HTML + JS виджета SmartCaptcha (вставляется вместо {{captcha_widget}}).
     *
     * @param bool $useCurrentLocation Заменить жёсткий URL на window.location.href.
     *                                 Нужно для статической страницы nginx, где URL
     *                                 запроса на момент генерации неизвестен.
     */
    public function widget(bool $useCurrentLocation = false): string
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
            . '<p>' . Yii::t('webguard', 'Или подтвердите, что вы не робот:') . '</p>' . "\n"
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
     */
    public function currentUrl(): string
    {
        $request = Yii::$app->getRequest();
        $url     = ContextFactory::requestUri($request);

        $parts = explode('?', $url, 2);
        if (count($parts) === 1) {
            return $url;
        }

        [$path, $query] = $parts;

        parse_str($query, $params);
        unset($params[Tracking::CAPTCHA_TOKEN]);

        $query = http_build_query($params);

        return $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Отправляет токен на /validate и проверяет ответ.
     */
    public function verifyToken(string $token, string $ip): bool
    {
        $client = $this->httpClient ?? new Client();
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

            if (!$response->isOk) {
                $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha API returned status ' . $response->statusCode);

                return false;
            }

            $data = $response->getData();

            if (!is_array($data)) {
                $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha invalid JSON response');

                return false;
            }

            if (($data['status'] ?? '') === 'ok') {
                return true;
            }

            $message = $data['message'] ?? Json::encode($data);
            $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha rejected: ' . (string) $message);

            return false;
        } catch (\Throwable $e) {
            $this->logger->event('CAPTCHA_FAIL', 'SmartCaptcha API unreachable: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Серверный ключ.
     */
    public function serverKey(): string
    {
        return $this->settings->string('captcha_server_key', '');
    }

    /**
     * Клиентский ключ (site key).
     */
    public function clientKey(): string
    {
        return $this->settings->string('captcha_client_key', '');
    }
}
