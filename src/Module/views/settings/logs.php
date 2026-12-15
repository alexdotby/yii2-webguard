<?php
/**
 * Журнал событий безопасности WebGuard.
 *
 * @var yii\web\View $this
 * @var yii\data\ActiveDataProvider $provider
 */

use yii\grid\GridView;
use yii\helpers\Html;

$this->title = 'Журнал событий WebGuard';
$this->params['breadcrumbs'][] = ['label' => 'Advanced WebGuard', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="webguard-logs">

    <h1><?= Html::encode($this->title) ?></h1>

    <p><?= Html::a('Назад к настройкам', ['index'], ['class' => 'btn btn-default']) ?></p>

    <?= GridView::widget([
        'dataProvider' => $provider,
        'filterModel' => null,
        'columns' => [
            'id',
            [
                'attribute' => 'created_at',
                'label' => 'Дата',
                'format' => 'datetime',
            ],
            [
                'attribute' => 'event',
                'label' => 'Событие',
                'contentOptions' => ['style' => 'white-space: nowrap'],
            ],
            'message:ntext',
            'ip',
            'country',
            [
                'attribute' => 'url',
                'label' => 'URL',
                'value' => function ($model) {
                    return mb_strimwidth((string) $model->url, 0, 120, '…');
                },
            ],
            [
                'attribute' => 'user_agent',
                'label' => 'User-Agent',
                'value' => function ($model) {
                    return mb_strimwidth((string) $model->user_agent, 0, 60, '…');
                },
            ],
        ],
    ]) ?>
</div>
