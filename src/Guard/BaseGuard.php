<?php

/**
 * Базовый guard с общим методом «заблокировать или показать капчу».
 *
 * Заменяет AdvancedWebGuardUtils::blockOrCaptcha() и абстрактный
 * AdvancedWebGuardBaseGuard: колбэки из Joomla-версии больше не нужны,
 * зависимости приходят через конструктор.
 *
 * @package alexdotby\webguard\Guard
 */

namespace alexdotby\webguard\Guard;

use alexdotby\webguard\Contract\GuardInterface;
use alexdotby\webguard\Service\Blocker;
use alexdotby\webguard\Service\CaptchaService;
use alexdotby\webguard\Service\Logger;
use alexdotby\webguard\Service\Settings;
use yii\base\Component;

abstract class BaseGuard extends Component implements GuardInterface
{
    /** @var Settings */
    protected $settings;

    /** @var Logger */
    protected $logger;

    /** @var Blocker */
    protected $blocker;

    /** @var CaptchaService|null */
    protected $captcha;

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
        $this->settings = $settings;
        $this->logger   = $logger;
        $this->blocker  = $blocker;
        $this->captcha  = $captcha;

        parent::__construct($config);
    }

    /**
     * Блокирует запрос жёстко либо показывает капчу — в зависимости от настроек.
     *
     * Если captcha_enabled=1, но ключи не заданы, происходит fallback на
     * жёсткую блокировку (поведение Joomla-плагина сохранено).
     *
     * @param string               $event
     * @param array<string, mixed> $data  Дополнительные данные для журнала (JSON)
     * @return void
     */
    protected function blockOrCaptcha($event, array $data = [])
    {
        if ($this->settings->bool('captcha_enabled') && $this->captcha !== null && $this->captcha->isConfigured()) {
            $this->blocker->blockWithCaptcha($event, null, $data);
        }

        $this->blocker->block($event, null, $data);
    }
}
