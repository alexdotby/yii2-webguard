<?php
/**
 * Форма настроек WebGuard.
 *
 * @var yii\web\View $this
 * @var alexdotby\webguard\Model\SettingsForm $form
 * @var string $snippet
 */

use yii\helpers\Html;
use yii\widgets\ActiveForm;

$this->title = 'Advanced WebGuard';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="webguard-settings">

    <h1><?= Html::encode($this->title) ?></h1>

    <p>
        <?= Html::a('Журнал событий', ['logs'], ['class' => 'btn btn-default']) ?>
        <?= Html::a('Записать конфиги nginx', ['sync'], [
            'class' => 'btn btn-default',
            'data' => ['method' => 'post', 'confirm' => 'Записать файлы конфигов nginx?'],
        ]) ?>
    </p>

    <?php $active = ActiveForm::begin(['id' => 'webguard-settings-form']); ?>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Общие</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'cache_ttl') ?>
            <?= $active->field($form, 'block_http_status')->dropDownList([403 => '403 Forbidden', 404 => '404 Not Found', 503 => '503 Service Unavailable']) ?>
            <?= $active->field($form, 'block_page_template')->textarea(['rows' => 10]) ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Гео-блокировка</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'geoblock_enabled')->checkbox() ?>
            <?= $active->field($form, 'geoblock_mode')->dropDownList(['blacklist' => 'Чёрный список (блокировать)', 'whitelist' => 'Белый список (разрешить)']) ?>
            <?= $active->field($form, 'geoblock_preset')->dropDownList([
                '' => '— не использовать пресет —',
                'cis' => 'Страны СНГ',
                'cis_border' => 'СНГ и приграничье',
                'all' => 'Все страны',
            ]) ?>
            <?= $active->field($form, 'geoblock_countries')->textarea(['rows' => 4])->hint('Коды ISO 3166-1 alpha-2 через запятую') ?>
            <?= $active->field($form, 'geoblock_header_key')->textInput()->hint('Например: X-Geoip-Country-Code или HTTP_GEOIP_COUNTRY_CODE') ?>
            <?= $active->field($form, 'geoblock_missing_action')->dropDownList(['allow' => 'Пропустить', 'deny' => 'Заблокировать']) ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Белый список</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'whitelist_enabled')->checkbox() ?>
            <?= $active->field($form, 'whitelist_log')->checkbox() ?>

            <hr>
            <h4>UTM и клик-идентификаторы</h4>
            <?= $active->field($form, 'wl_utm_enabled')->checkbox() ?>
            <?= $active->field($form, 'wl_utm_mode')->dropDownList(['any' => 'Любой UTM/клик-ID', 'strict' => 'Только из списка']) ?>
            <?= $active->field($form, 'wl_utm_sources')->textarea(['rows' => 4]) ?>
            <?= $active->field($form, 'wl_utm_case_sensitive')->checkbox() ?>
            <?= $active->field($form, 'wl_utm_cookie_ttl') ?>
            <?= $active->field($form, 'wl_utm_cookie_secure')->checkbox() ?>
            <?= $active->field($form, 'wl_utm_detect_gclid')->checkbox() ?>
            <?= $active->field($form, 'wl_utm_detect_yclid')->checkbox() ?>
            <?= $active->field($form, 'wl_utm_detect_fbclid')->checkbox() ?>
            <?= $active->field($form, 'wl_utm_detect_other')->checkbox() ?>

            <hr>
            <h4>IP / CIDR</h4>
            <?= $active->field($form, 'wl_ip_enabled')->checkbox() ?>
            <?= $active->field($form, 'wl_ip_list')->textarea(['rows' => 4]) ?>

            <hr>
            <h4>Referrer</h4>
            <?= $active->field($form, 'wl_ref_enabled')->checkbox() ?>
            <?= $active->field($form, 'wl_ref_domains')->textarea(['rows' => 4]) ?>

            <hr>
            <h4>URL / маски</h4>
            <?= $active->field($form, 'wl_url_enabled')->checkbox() ?>
            <?= $active->field($form, 'wl_url_list')->textarea(['rows' => 5]) ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Чёрный список</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'blacklist_enabled')->checkbox() ?>
            <?= $active->field($form, 'bl_ip_enabled')->checkbox() ?>
            <?= $active->field($form, 'bl_ip_list')->textarea(['rows' => 4]) ?>
            <?= $active->field($form, 'bl_url_enabled')->checkbox() ?>
            <?= $active->field($form, 'bl_url_list')->textarea(['rows' => 5]) ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Яндекс SmartCaptcha</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'captcha_enabled')->checkbox() ?>
            <?= $active->field($form, 'captcha_server_key') ?>
            <?= $active->field($form, 'captcha_client_key') ?>
            <?= $active->field($form, 'captcha_lang')->dropDownList([
                'ru' => 'Русский', 'en' => 'English', 'uk' => 'Українська', 'tr' => 'Türkçe',
                'kk' => 'Қазақша', 'uz' => 'Oʻzbekcha', 'ka' => 'ქართული', 'az' => 'Azərbaycanca',
                'hy' => 'Հայերեն', 'be' => 'Беларуская',
            ]) ?>
            <?= $active->field($form, 'captcha_invisible')->checkbox() ?>
            <?= $active->field($form, 'captcha_verify_timeout') ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Обнаружение фейк-ботов</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'botdetect_enabled')->checkbox() ?>
            <?= $active->field($form, 'botdetect_dns_verify')->checkbox() ?>
            <?= $active->field($form, 'botdetect_whois_fallback')->checkbox() ?>
            <?= $active->field($form, 'botdetect_known_bots')->textarea(['rows' => 12])->hint(
                'По одному роботу в строке: «ИмяБота:домен1,домен2». '
                . 'Дополнительно можно указать владельца сети и диапазон IP: '
                . '«ИмяБота:домен;owner=слово1|слово2;range=1.2.3.0/24». '
                . 'owner= сравнивается с названием организации в WHOIS (когда обратная зона не подтверждается), '
                . 'range= пропускает робота без проверок DNS/WHOIS.'
            ) ?>
            <?= $active->field($form, 'botdetect_country_bypass')->textarea(['rows' => 3]) ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Логирование</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'logger_enabled')->checkbox() ?>
            <?= $active->field($form, 'logger_db_ttl') ?>
            <?= $active->field($form, 'logger_log_geoblock')->checkbox() ?>
            <?= $active->field($form, 'logger_log_fakebot')->checkbox() ?>
            <?= $active->field($form, 'logger_log_whitelist')->checkbox() ?>
            <?= $active->field($form, 'logger_log_blacklist')->checkbox() ?>
            <?= $active->field($form, 'logger_log_info')->checkbox() ?>
            <?= $active->field($form, 'logger_skip_static')->checkbox() ?>
            <?= $active->field($form, 'logger_static_ext') ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Синхронизация с nginx</strong></div>
        <div class="panel-body">
            <?= $active->field($form, 'geoblock_sync_server')->checkbox() ?>
            <?= $active->field($form, 'geoblock_sync_maps_path') ?>
            <?= $active->field($form, 'geoblock_sync_conf_path') ?>
            <?= $active->field($form, 'webroot')->hint('Необязательно. Каталог, куда кладётся HTML страницы блокировки; файл будет <этот каталог>/webguard-blocked.html. Пусто — рядом с conf-файлом (рекомендуется). Указывайте ровно каталог, без лишних сегментов.') ?>
            <?= $active->field($form, 'geoip_var')->hint('Например: $geoip2_data_country_code') ?>
            <?= $active->field($form, 'geoblock_sync_test_cmd')->hint('Без sudo: права выдаются sudoers-правилом') ?>
            <?= $active->field($form, 'geoblock_sync_reload_cmd') ?>
            <?= $active->field($form, 'geoblock_sync_bypass')->checkbox() ?>
            <?= $active->field($form, 'geoblock_sync_bots')->checkbox() ?>
            <?= $active->field($form, 'geoblock_sync_block_page')->checkbox() ?>
            <?= $active->field($form, 'geoblock_sync_log_blocks')->checkbox() ?>
            <?= $active->field($form, 'geoblock_sync_log_path')->hint('Путь для директивы access_log NGINX. PHP в этот файл не пишет: события PHP идут в журнал webguard_log (раздел «Журнал событий»). Файл создаст сам nginx — каталог должен быть доступен на запись пользователю nginx.') ?>
            <?= $active->field($form, 'geoblock_sync_log_skip_static')->checkbox() ?>
            <?= $active->field($form, 'geoblock_sync_show_hint')->checkbox() ?>
        </div>
    </div>

    <div class="form-group">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    </div>

    <?php ActiveForm::end(); ?>

    <div class="panel panel-info">
        <div class="panel-heading"><strong>Директивы include для nginx</strong></div>
        <div class="panel-body">
            <pre style="white-space: pre-wrap"><?= Html::encode($snippet) ?></pre>
        </div>
    </div>
</div>
