<?php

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
 * ВАЖНО для тестов: Application::end() вызывает exit() только вне YII_ENV_TEST.
 * В тестовом окружении он возвращает управление, поэтому методы ниже не
 * помечены как «не возвращающие» и не используют exit() напрямую.
 *
 * @package alexdotby\webguard\Service
 */

namespace alexdotby\webguard\Service;

use alexdotby\webguard\Support\BlockHtml;
use Yii;
use yii\base\Component;
use yii\web\Response;

class Blocker extends Component
{
    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var CaptchaService|null */
    private $captcha;

    /** @var array<string, string> Дополнительные заголовки страницы блокировки */
    public $extraHeaders = [
        'Content-Type' => 'text/html; charset=UTF-8',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    /**
     * @param Settings            $settings
     * @param Logger              $logger
     * @param CaptchaService|null $captcha
     * @param array               $config
     */
    public function __construct(
        Settings $settings,
        Logger $logger,
        CaptchaService $captcha = null,
        array $config = []
    ) {
        $this->settings = $settings;
        $this->logger   = $logger;
        $this->captcha  = $captcha;

        parent::__construct($config);
    }

    /**
     * Жёсткая блокировка: страница без виджета капчи.
     *
     * @param string      $event
     * @param string|null $template Шаблон (по умолчанию — block_page_template)
     * @return void
     */
    public function block($event, $template = null, array $data = [])
    {
        if ($template === null) {
            $template = $this->settings->string('block_page_template', '<p>Доступ ограничен.</p>');
        }

        $this->send($event, BlockHtml::withoutCaptcha($template), $data);
    }

    /**
     * Блокировка с показом виджета Яндекс SmartCaptcha.
     *
     * Вызывающий код обязан убедиться, что капча настроена; иначе виджет
     * подставит комментарий-заглушку.
     *
     * @param string      $event
     * @param string|null $template
     * @return void
     */
    public function blockWithCaptcha($event, $template = null, array $data = [])
    {
        if ($template === null) {
            $template = $this->settings->string('block_page_template', '<p>Доступ ограничен.</p>');
        }

        $widget = $this->captcha !== null
            ? $this->captcha->widget()
            : '<!-- SmartCaptcha not configured -->';

        $this->send($event, BlockHtml::withCaptcha($template, $widget), $data);
    }

    /**
     * Заполняет response и завершает запрос.
     *
     * @param string $event
     * @param string $html
     * @return void
     */
    protected function send($event, $html, array $data = [])
    {
        $this->logger->event($event, 'Blocked', $data);

        $status = BlockHtml::normalizeStatus($this->settings->int('block_http_status', 403));

        $response = Yii::$app->getResponse();
        $response->setStatusCode($status);
        $response->format = Response::FORMAT_RAW;

        foreach ($this->extraHeaders as $name => $value) {
            $response->headers->set($name, $value);
        }

        $response->content = BlockHtml::build($html, $status);

        // Application::end() отправит response и (вне тестов) завершит процесс.
        Yii::$app->end();
    }
}
