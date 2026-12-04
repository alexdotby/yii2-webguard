<?php

/**
 * Контроллер админки WebGuard.
 *
 * Действия:
 *   index  — форма настроек (аналог XML-формы Joomla-плагина);
 *   save   — сохранение, инвалидация кэша, запись конфигов nginx и подсказка;
 *   logs   — журнал событий безопасности;
 *   sync   — принудительная запись конфигов nginx.
 *
 * Перезагрузка nginx из web-запроса не выполняется: после сохранения админка
 * лишь обновляет файлы, а `nginx -t` и `nginx -s reload` делает консольная
 * команда `yii webguard/sync-nginx` (cron или вручную).
 *
 * @package alexdotby\webguard\Module\Controller
 */

namespace alexdotby\webguard\Module\Controller;

use alexdotby\webguard\Model\SettingsForm;
use alexdotby\webguard\Model\WebguardLog;
use alexdotby\webguard\Module\WebguardAdminModule;
use alexdotby\webguard\Service\Nginx\NginxConfigBuilder;
use alexdotby\webguard\Service\Nginx\NginxSync;
use alexdotby\webguard\Service\Settings;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;

class SettingsController extends Controller
{
    /**
     * {@inheritdoc}
     * @param \yii\base\Action $action
     * @return bool
     * @throws ForbiddenHttpException
     */
    public function beforeAction($action)
    {
        if (!$this->webguardModule()->canAccess()) {
            throw new ForbiddenHttpException('Доступ к настройкам WebGuard запрещён.');
        }

        return parent::beforeAction($action);
    }

    /**
     * Типизированный доступ к модулю.
     *
     * Свойство Controller::$module намеренно не переопределяется: в разных
     * версиях Yii2 оно объявлено то без типа, то с типом, и повторное
     * объявление с типом даёт fatal error «Type of ... must not be defined».
     *
     * @return WebguardAdminModule
     * @throws ForbiddenHttpException
     */
    protected function webguardModule()
    {
        $module = $this->module;

        if (!$module instanceof WebguardAdminModule) {
            throw new ForbiddenHttpException('WebGuard-контроллер вызван вне своего модуля.');
        }

        return $module;
    }

    /**
     * Форма настроек.
     *
     * @return string
     */
    public function actionIndex()
    {
        return $this->render('index', [
            'form' => $this->loadForm(),
            'snippet' => $this->builder()->manualSnippet(),
        ]);
    }

    /**
     * Сохранение настроек.
     *
     * @return \yii\web\Response|string
     */
    public function actionSave()
    {
        $form = $this->loadForm();

        if (!$form->load(Yii::$app->request->post()) || !$form->validate()) {
            Yii::$app->session->setFlash('error', 'Настройки не сохранены: проверьте выделенные поля.');

            return $this->render('index', [
                'form' => $form,
                'snippet' => $this->builder()->manualSnippet(),
            ]);
        }

        $settings = Yii::$container->get(Settings::class);
        $settings->save($form->getAttributes());

        Yii::$app->session->setFlash('success', 'Настройки WebGuard сохранены.');

        if ($this->webguardModule()->allowNginxSync && $settings->bool('geoblock_sync_server')) {
            $sync   = Yii::$container->get(NginxSync::class);
            $result = $sync->syncFiles();

            if ($result['errors'] !== []) {
                Yii::$app->session->setFlash('error', 'Ошибки синхронизации: ' . implode('; ', $result['errors']));
            } else {
                Yii::$app->session->setFlash(
                    'warning',
                    'Файлы конфигов nginx обновлены. Примените их командой yii webguard/sync-nginx.'
                );
            }

            if ($settings->bool('geoblock_sync_show_hint', true)) {
                Yii::$app->session->setFlash('info', $result['snippet']);
            }
        }

        return $this->redirect(['index']);
    }

    /**
     * Журнал событий безопасности.
     *
     * @return string
     */
    public function actionLogs()
    {
        $query = WebguardLog::find();

        $event = (string) Yii::$app->request->get('event', '');
        if ($event !== '') {
            $query->andWhere(['like', 'event', $event]);
        }

        $ip = (string) Yii::$app->request->get('ip', '');
        if ($ip !== '') {
            $query->andWhere(['ip' => $ip]);
        }

        $provider = new ActiveDataProvider([
            'query' => $query,
            'pagination' => ['pageSize' => 50],
            'sort' => [
                'defaultOrder' => ['created_at' => SORT_DESC, 'id' => SORT_DESC],
                'attributes' => ['created_at', 'event', 'ip', 'country'],
            ],
        ]);

        return $this->render('logs', ['provider' => $provider]);
    }

    /**
     * Принудительная запись конфигов nginx.
     *
     * @return \yii\web\Response
     */
    public function actionSync()
    {
        $sync   = Yii::$container->get(NginxSync::class);
        $result = $sync->syncFiles();

        if ($result['errors'] !== []) {
            Yii::$app->session->setFlash('error', implode('; ', $result['errors']));
        } else {
            Yii::$app->session->setFlash('success', 'Файлы конфигов записаны.');
        }

        return $this->redirect(['index']);
    }

    /**
     * Собирает форму из сохранённых настроек.
     *
     * @return SettingsForm
     */
    protected function loadForm()
    {
        $form   = new SettingsForm();
        $values = Yii::$container->get(Settings::class)->all();

        foreach (array_keys($form->getAttributes()) as $attribute) {
            if (array_key_exists($attribute, $values)) {
                $form->$attribute = $values[$attribute];
            }
        }

        return $form;
    }

    /**
     * Генератор конфигов nginx.
     *
     * @return NginxConfigBuilder
     */
    protected function builder()
    {
        return Yii::$container->get(NginxConfigBuilder::class);
    }
}
