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
            <?= Yii::t('SpaceScribeModule.base', '{count, plural, =0{There is no content to export yet.} =1{One content can be exported.} other{# content can be exported.}}', ['count' => $count]) ?>
        </p>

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
        <?php // No loader: the page stays open after the download, and it would turn forever. ?>
        <?= Button::primary(Yii::t('SpaceScribeModule.base', 'Export'))->icon('download')->submit()->loader(false) ?>
        <small class="text-body-secondary ms-2">
            <?= Yii::t('SpaceScribeModule.base', 'A long conversation can take a few minutes: the download starts by itself.') ?>
        </small>
        <div role="status">
            <div class="alert alert-info mt-3 mb-0 d-none" id="space-scribe-preparing">
                <i class="fa fa-spinner fa-spin" aria-hidden="true"></i>
                <?= Yii::t('SpaceScribeModule.base', 'The file is being prepared. Stay on this page: the download starts by itself.') ?>
            </div>
        </div>
        <?php ActiveForm::end() ?>
        <?= $this->render('../_rightToLeft', ['module' => $model->module]) ?>
    </div>
</div>
