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
     * @var string[] Роли, которым разрешён доступ к админке.
     *
     * Роль ищется двумя способами:
     *   1. свойство `role` у identity (объект пользователя);
     *   2. RBAC-право с таким именем (`Yii::$app->user->can($role)`).
     *
     * Пустой массив — модуль доступ не ограничивает (контроль остаётся
     * на приложении: фильтры, правила доступа, basic auth на уровне nginx).
     *
     * ⚠️ Значение по умолчанию `['admin']` — «закрыто по умолчанию». Если в
     * вашей модели пользователя НЕТ свойства `role` и не настроен RBAC
     * (`authManager`), то доступ не получит НИКТО: `User::can()` без
     * authManager всегда возвращает false (проверено на yii2 2.0.18).
     * В этом случае либо задайте `allowedRoles => []`, либо настройте роль.
     * Модуль сообщит об этом в лог (см. canAccess()).
     */
    public $allowedRoles = ['admin'];

    /** @var bool Разрешить запись конфигов nginx из админки (exec всё равно запрещён) */
    public $allowNginxSync = true;

    /** @var bool Предупреждать в лог, если ACL заведомо не пропустит никого */
    public $warnOnUnusableAcl = true;

    /** @var bool Признак, что предупреждение уже записано (в рамках запроса) */
    private $aclWarningLogged = false;

    /**
     * {@inheritdoc}
     * @return void
     */
    public function init()
    {
        // ВАЖНО: controllerNamespace задаётся ДО parent::init().
        // yii\base\Module::init() заполняет это свойство сам, если оно null:
        //   substr(get_class($this), 0, strrpos(...)) . '\\controllers'
        // то есть для этого класса — 'alexdotby\webguard\Module\controllers'.
        // При обратном порядке (parent::init() первым) проверка «=== null»
        // ниже уже не срабатывала, и модуль искал контроллеры в несуществующем
        // namespace ...\Module\controllers вместо ...\Module\Controller —
        // любой маршрут вида /webguard/settings отдавал 404.
        if ($this->controllerNamespace === null) {
            $this->controllerNamespace = __NAMESPACE__ . '\\Controller';
        }

        parent::init();
    }

    /**
     * Проверяет, разрешён ли текущему пользователю доступ к модулю.
     *
     * Проверка вынесена в модуль, чтобы не дублировать AccessControl
     * в каждом контроллере.
     *
     * Если компонента `user` нет (консольное приложение), доступ считается
     * неразрешённым: админка — веб-интерфейс, а падать в CLI метод не должен.
     *
     * @return bool
     */
    public function canAccess()
    {
        if ($this->allowedRoles === []) {
            return true;
        }

        try {
            $user = Yii::$app->get('user', false);
        } catch (\Exception $e) {
            return false;
        }

        if ($user === null) {
            return false; // нет компонента user — судить о правах нечем
        }

        if ($user->getIsGuest()) {
            return false;
        }

        $identity = $user->getIdentity();

        foreach ($this->allowedRoles as $role) {
            if ($this->identityHasRole($identity, $role)) {
                return true;
            }

            if ($this->rbacAllows($user, $role)) {
                return true;
            }
        }

        $this->warnAboutUnusableAcl($identity);

        return false;
    }

    /**
     * Есть ли у identity свойство role с нужным значением.
     *
     * Проверяем через canGetProperty(), а не isset(): во-первых, Yii-модели
     * отдают свойства через магию (isset() на них ненадёжен), во-вторых,
     * isset() вернул бы false и при role === null.
     *
     * @param object|null $identity
     * @param string      $role
     * @return bool
     */
    protected function identityHasRole($identity, $role)
    {
        if ($identity === null) {
            return false;
        }

        if ($identity instanceof \yii\base\Component) {
            return $identity->canGetProperty('role') && $identity->role === $role;
        }

        return property_exists($identity, 'role') && $identity->role === $role;
    }

    /**
     * Разрешает ли RBAC право с указанным именем.
     *
     * Отдельная проверка нужна, чтобы не звать User::can() впустую: без
     * настроенного authManager (или accessChecker) метод всегда возвращает
     * false, а не бросает исключение — то есть тихо запрещает всё.
     *
     * @param \yii\web\User $user
     * @param string        $role
     * @return bool
     */
    protected function rbacAllows($user, $role)
    {
        $hasRbac = Yii::$app->has('authManager')
            || (isset($user->accessChecker) && $user->accessChecker !== null);

        return $hasRbac && $user->can($role);
    }

    /**
     * Пишет в лог объяснение, почему ACL никого не пропускает.
     *
     * Ситуация типовая: `allowedRoles => ['admin']` по умолчанию, а в проекте
     * нет ни свойства role, ни RBAC. Пользователь видит 403 и не понимает,
     * что именно не настроено. Предупреждение печатается один раз за запрос.
     *
     * @param object|null $identity
     * @return void
     */
    protected function warnAboutUnusableAcl($identity)
    {
        if (!$this->warnOnUnusableAcl || $this->aclWarningLogged) {
            return;
        }

        $this->aclWarningLogged = true;

        // getUser() недоступен в консольном приложении — берём безопасно.
        try {
            $user = Yii::$app->get('user', false);
        } catch (\Exception $e) {
            $user = null;
        }

        $hasRbac = Yii::$app->has('authManager')
            || ($user !== null && isset($user->accessChecker) && $user->accessChecker !== null);

        $hasRoleProperty = false;
        if ($identity !== null) {
            $hasRoleProperty = $identity instanceof \yii\base\Component
                ? $identity->canGetProperty('role')
                : property_exists($identity, 'role');
        }

        if ($hasRbac || $hasRoleProperty) {
            // Настройка рабочая — просто у этого пользователя нет нужной роли.
            return;
        }

        Yii::warning(
            'WebGuard: доступ к админке запрещён всем, потому что ACL не может сработать. '
            . 'allowedRoles = ' . json_encode($this->allowedRoles, JSON_UNESCAPED_UNICODE)
            . ', но у identity (' . ($identity !== null ? get_class($identity) : 'null')
            . ') нет свойства "role", и authManager не настроен — User::can() всегда false. '
            . 'Задайте allowedRoles => [] (контроль оставить приложению) '
            . 'или настройте роль/RBAC.',
            'webguard'
        );
    }

    /**
     * Диагностика ACL для команды `yii webguard/doctor`.
     *
     * Возвращает разбор того, почему доступ может быть запрещён всем.
     *
     * ВАЖНО: в консольном приложении компонента `user` нет — обращение к
     * Yii::$app->getUser() бросает UnknownMethodException. Поэтому все
     * проверки обёрнуты: метод обязан быть безопасным, он вызывается из
     * диагностической команды и не должен падать.
     *
     * @return array{roles: string[], hasRbac: bool, hasRole: bool|null, ignorable: bool}
     */
    public function explainAcl()
    {
        $roles   = $this->allowedRoles;
        $hasRbac = Yii::$app->has('authManager');
        $hasRole = null; // null — роль текущего пользователя неизвестна

        try {
            $user = Yii::$app->get('user', false);
        } catch (\Exception $e) {
            $user = null;
        }

        if ($user !== null) {
            $hasRbac = $hasRbac
                || (isset($user->accessChecker) && $user->accessChecker !== null);

            try {
                if (!$user->getIsGuest()) {
                    $identity = $user->getIdentity();
                    if ($identity !== null) {
                        $hasRole = $identity instanceof \yii\base\Component
                            ? $identity->canGetProperty('role')
                            : property_exists($identity, 'role');
                    }
                }
            } catch (\Exception $e) {
                $hasRole = null; // состояние пользователя не читается — не гадаем
            }
        }

        return [
            'roles'     => $roles,
            'hasRbac'   => $hasRbac,
            // Проверка «сломано наглухо» возможна, только если удалось
            // выяснить состояние identity: hasRole === false.
            'ignorable' => $roles !== [] && !$hasRbac && $hasRole === false,
        ];
    }
}
