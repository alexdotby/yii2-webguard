<?php

declare(strict_types=1);

namespace acme\webguard\Module;

use Yii;
use yii\base\Module as BaseModule;

/**
 * Админка WebGuard: настройки, журнал событий, синхронизация nginx.
 *
 * Порт админ-части Joomla-плагина (XML-форма + onExtensionAfterSave):
 *   - SettingsForm с rules() вместо <config><fields>;
 *   - сохранение настроек запускает синхронизацию конфигов nginx;
 *   - подсказка с include-директивами выводится после сохранения.
 *
 * Подключение:
 *   'modules' => [
 *       'webguard' => [
 *           'class' => \acme\webguard\Module\WebguardAdminModule::class,
 *           'allowedRoles' => ['admin'],
 *       ],
 *   ],
 *
 * @package acme\webguard\Module
 */
class WebguardAdminModule extends BaseModule
{
    /**
     * @var string[] Роли (Yii::$app->user->identity->role или can()), которым
     *               разрешён доступ. Пустой массив — доступ не ограничивается
     *               модулем (контроль остаётся на приложении).
     */
    public array $allowedRoles = ['admin'];

    /** @var bool Разрешить запись конфигов nginx из админки (exec всё равно запрещён) */
    public bool $allowNginxSync = true;

    /**
     * {@inheritdoc}
     */
    public function init(): void
    {
        parent::init();

        if ($this->controllerNamespace === null) {
            $this->controllerNamespace = __NAMESPACE__ . '\\Controller';
        }
    }

    /**
     * Проверяет, разрешён ли текущему пользователю доступ к модулю.
     *
     * Проверка вынесена в модуль, чтобы не дублировать AccessControl
     * в каждом контроллере.
     */
    public function canAccess(): bool
    {
        if ($this->allowedRoles === []) {
            return true;
        }

        $user = Yii::$app->getUser();
        if ($user->getIsGuest()) {
            return false;
        }

        $identity = $user->getIdentity();

        foreach ($this->allowedRoles as $role) {
            // Поддерживаем оба распространённых варианта: свойство role и RBAC-право.
            if ($identity !== null && isset($identity->role) && $identity->role === $role) {
                return true;
            }

            if ($user->can($role)) {
                return true;
            }
        }

        return false;
    }
}
