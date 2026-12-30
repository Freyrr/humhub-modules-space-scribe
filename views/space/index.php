<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\ConfigureForm;
use humhub\modules\spaceScribe\models\ExportForm;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $space Space */
/* @var $model ExportForm */
/* @var $count int */
/* @var $exports array[] see BulkStore */
/* @var $started bool whether the first one was asked for just now */

$formats = array_intersect_key(ConfigureForm::formatOptions(), array_flip($model->module->getFormats()));
?>
<div class="panel panel-default">
    <div class="panel-heading">
        <?= Yii::t('SpaceScribeModule.base', '<strong>Export</strong> conversation') ?>
    </div>
    <div class="panel-body">
        <p class="text-body-secondary">
            <?= Yii::t('SpaceScribeModule.base', 'Downloads the conversation of this space as one file, from the oldest content to the newest. It holds what you can see here, the archived content included.') ?>
        </p>
        <p>
            <?= Yii::t('SpaceScribeModule.base', '{count, plural, =0{There is no content to export yet.} =1{One item can be exported.} other{# items can be exported.}}', ['count' => $count]) ?>
        </p>

        <?= $this->render('../_exports', ['module' => $model->module, 'exports' => $exports, 'started' => $started, 'url' => static fn(string $action, array $params = []) => $space->createUrl('/space-scribe/space/' . $action, $params)]) ?>

        <?php $form = ActiveForm::begin(['id' => 'space-scribe-export', 'action' => $space->createUrl('/space-scribe/space/export'), 'options' => ['data-once' => 1, 'data-check' => $space->createUrl('/space-scribe/space/check')]]) ?>
        <?= $form->field($model, 'format')->radioList($formats) ?>
        <div class="row gx-3">
            <div class="col-sm-6"><?= $form->field($model, 'from')->input('date') ?></div>
            <div class="col-sm-6"><?= $form->field($model, 'to')->input('date') ?></div>
        </div>
        <p class="text-body-secondary">
            <?= Yii::t('SpaceScribeModule.base', 'Leave the dates empty to export the whole conversation. The date of the content counts, not the one of its comments.') ?>
        </p>
        <?= $form->field($model, 'comments')->checkbox() ?>
        <?php if ($model->module->getIncludeImages()): ?>
            <?= $form->field($model, 'images')->checkbox() ?>
        <?php endif ?>
        <?= Button::primary(Yii::t('SpaceScribeModule.base', 'Export'))->icon('download')->submit() ?>
        <small class="text-body-secondary ms-2">
            <?= Yii::t('SpaceScribeModule.base', 'It is written in the background: stay on this page and the download starts by itself, or come back later.') ?>
        </small>
        <?php ActiveForm::end() ?>
        <?= $this->render('../_rightToLeft', ['module' => $model->module]) ?>
    </div>
</div>
