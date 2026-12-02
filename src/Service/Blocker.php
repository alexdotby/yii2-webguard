<?php

declare(strict_types=1);

namespace acme\webguard\Service;

use acme\webguard\Support\BlockHtml;
use Yii;
use yii\base\Component;
use yii\web\Response;

/**
 * Прерывание запроса со страницей блокировки.
 *
 * Заменяет пару колбэков blockRequest()/renderBlockPage() + jexit() из
 * Joomla-плагина: вместо header()+echo+jexit заполняется Yii::$app->response
 * и вызывается Yii::$app->end().
 *
 * ВАЖНО: send() до end() вызывать не нужно — базовый Application::end()
 * сам отправляет response и завершает процесс. Двойная отправка приведёт
 * к «headers already sent».
 *
 * @package acme\webguard\Service
 */
class Blocker extends Component
{
    /** @var array<string, string> Дополнительные заголовки страницы блокировки */
    public array $extraHeaders = [
        'Content-Type' => 'text/html; charset=UTF-8',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly ?CaptchaService $captcha = null,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    /**
     * Жёсткая блокировка: страница без виджета капчи.
     *
     * @param string      $event    Код события для журнала
     * @param string|null $template Шаблон (по умолчанию — block_page_template)
     */
    public function block(string $event, ?string $template = null): never
    {
        $template ??= $this->settings->string('block_page_template', '<p>Доступ ограничен.</p>');

        $this->send($event, BlockHtml::withoutCaptcha($template));
    }

    /**
     * Блокировка с показом виджета Яндекс SmartCaptcha.
     *
     * Вызывающий код обязан убедиться, что капча настроена; иначе виджет
     * подставит комментарий-заглушку.
     */
    public function blockWithCaptcha(string $event, ?string $template = null): never
    {
        $template ??= $this->settings->string('block_page_template', '<p>Доступ ограничен.</p>');
        $widget     = $this->captcha?->widget() ?? '<!-- SmartCaptcha not configured -->';

        $this->send($event, BlockHtml::withCaptcha($template, $widget));
    }

    /**
     * Заполняет response и завершает запрос.
     */
    protected function send(string $event, string $html): never
    {
        $this->logger->event($event, 'Blocked');

        $status = BlockHtml::normalizeStatus($this->settings->int('block_http_status', 403));

        $response = Yii::$app->getResponse();
        $response->setStatusCode($status);
        $response->format = Response::FORMAT_RAW;

        foreach ($this->extraHeaders as $name => $value) {
            $response->headers->set($name, $value);
        }

        $response->content = BlockHtml::build($html, $status);

        // Application::end() отправит response (см. yii\base\Application::end()).
        Yii::$app->end();
    }
}
