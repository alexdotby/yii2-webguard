<?php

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
 *           'class' => \alexdotby\webguard\Module\WebguardAdminModule::class,
 *           'allowedRoles' => ['admin'],
 *       ],
 *   ],
 *
 * @package alexdotby\webguard\Module
 */

namespace alexdotby\webguard\Module;

use Yii;
use yii\base\Module as BaseModule;

class WebguardAdminModule extends BaseModule
{
    /**
     * @var string[] Роли (Yii::$app->user->identity->role или can()), которым
     *               разрешён доступ. Пустой массив — доступ не ограничивается
     *               модулем (контроль остаётся на приложении).
     */
    public $allowedRoles = ['admin'];

    /** @var bool Разрешить запись конфигов nginx из админки (exec всё равно запрещён) */
    public $allowNginxSync = true;

    /**
     * {@inheritdoc}
     * @return void
     */
    public function init()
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
     *
     * @return bool
     */
    public function canAccess()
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
