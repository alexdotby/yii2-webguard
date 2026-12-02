<?php

declare(strict_types=1);

namespace acme\webguard\Guard;

use acme\webguard\Contract\GuardInterface;
use acme\webguard\Service\Blocker;
use acme\webguard\Service\CaptchaService;
use acme\webguard\Service\Logger;
use acme\webguard\Service\Settings;
use yii\base\Component;

/**
 * Базовый guard с общим методом «заблокировать или показать капчу».
 *
 * Заменяет AdvancedWebGuardUtils::blockOrCaptcha() и абстрактный
 * AdvancedWebGuardBaseGuard: в PHP 8 это обычный базовый класс без костылей
 * вокруг callbacks.
 *
 * @package acme\webguard\Guard
 */
abstract class BaseGuard extends Component implements GuardInterface
{
    public function __construct(
        protected readonly Settings $settings,
        protected readonly Logger $logger,
        protected readonly Blocker $blocker,
        protected readonly ?CaptchaService $captcha = null,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    /**
     * Блокирует запрос жёстко либо показывает капчу — в зависимости от настроек.
     *
     * Если captcha_enabled=1, но ключи не заданы, происходит fallback на
     * жёсткую блокировку (поведение Joomla-плагина сохранено).
     */
    protected function blockOrCaptcha(string $event): never
    {
        if ($this->settings->bool('captcha_enabled') && $this->captcha?->isConfigured()) {
            $this->blocker->blockWithCaptcha($event);
        }

        $this->blocker->block($event);
    }
}
