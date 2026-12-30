<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\spaceScribe\assets\SpaceScribeAsset;
use humhub\modules\spaceScribe\models\BulkForm;
use humhub\modules\spaceScribe\models\ConfigureForm;
use humhub\modules\spaceScribe\models\SpaceList;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\form\ActiveForm;
use yii\helpers\Url;

/* @var $this View */
/* @var $model BulkForm */
/* @var $spaces array see SpaceList::find(), without the chosen ones */
/* @var $chosen array[] see SpaceList::ofIds() */
/* @var $exports array[] */

SpaceScribeAsset::register($this);
$formats = array_intersect_key(ConfigureForm::formatOptions(), array_flip($model->module->getFormats()));
?>
<div class="panel panel-default">
    <div class="panel-heading">
        <?= Yii::t('SpaceScribeModule.base', '<strong>Space</strong> Scribe') ?>
    </div>
    <div class="panel-body">
        <?= $this->render('@space-scribe/views/admin/_tabs', ['active' => 'bulk']) ?>

        <?= $this->render('../_exports', ['module' => $model->module, 'exports' => $exports, 'started' => false, 'url' => static fn(string $action, array $params = []) => Url::to([$action] + $params)]) ?>

        <p class="text-body-secondary">
            <?= Yii::t('SpaceScribeModule.base', 'Exports several spaces in the order you choose. It is written in the background, without the limit of the single export, and holds what you can see: of the spaces marked "public content only" you are not a member, and their private content is left out.') ?>
        </p>

        <?php $form = ActiveForm::begin(['id' => 'space-scribe-bulk', 'action' => ['create'], 'options' => ['data-once' => 1, 'data-check' => Url::to(['check']), 'data-list-spaces' => 1]]) ?>
        <div class="form-label fw-bold" id="space-scribe-spaces-label"><?= Html::encode($model->getAttributeLabel('spaces')) ?></div>
        <?php if ($model->hasErrors('spaces')): ?>
            <div class="alert alert-danger" role="alert"><?= Html::encode($model->getFirstError('spaces')) ?></div>
        <?php endif ?>
        <div class="d-flex flex-wrap gap-2 mb-2">
            <input type="search" class="form-control flex-fill w-auto" id="space-scribe-filter" placeholder="<?= Html::encode(Yii::t('SpaceScribeModule.base', 'Find a space')) ?>" aria-label="<?= Html::encode(Yii::t('SpaceScribeModule.base', 'Find a space')) ?>">
            <?= Button::light(Yii::t('SpaceScribeModule.base', 'Select all'))->id('space-scribe-all')->loader(false) ?>
            <?= Button::light(Yii::t('SpaceScribeModule.base', 'Select none'))->id('space-scribe-none')->loader(false) ?>
        </div>
        <?php // One field for all of them: PHP takes only the first 1000 fields of a form. ?>
        <?= Html::hiddenInput('BulkForm[spaces]', implode(',', array_column($chosen, 'id')), ['id' => 'space-scribe-chosen']) ?>
        <?php // "Select all" of more spaces than the page can hold: what was searched, not the spaces. ?>
        <?= Html::hiddenInput('BulkForm[all]', $model->all === [] ? '' : json_encode($model->all, JSON_INVALID_UTF8_SUBSTITUTE), ['id' => 'space-scribe-selected']) ?>
        <?= Html::hiddenInput('BulkForm[except]', implode(',', $model->except), ['id' => 'space-scribe-except']) ?>
        <div class="alert alert-info d-none" role="status" id="space-scribe-selected-info">
            <?= Yii::t('SpaceScribeModule.base', 'All the spaces found are selected, in the order of their names after those you selected before.') ?>
            <span class="space-scribe-searched"><?= Yii::t('SpaceScribeModule.base', 'Searched:') ?> <strong></strong>.</span>
            <?= Yii::t('SpaceScribeModule.base', 'Left out:') ?> <strong class="space-scribe-left">0</strong>.
        </div>
        <ol aria-labelledby="space-scribe-spaces-label" class="space-scribe-list border rounded" id="space-scribe-list" data-url="<?= Html::encode(Url::to(['spaces'])) ?>" data-offset="<?= SpaceList::PAGE ?>">
            <?= $this->render('_rows', ['rows' => $chosen, 'chosen' => true]) ?>
            <?= $this->render('_rows', ['rows' => $spaces['rows'], 'chosen' => false, 'except' => $model->except]) ?>
        </ol>
        <?= Button::light(Yii::t('SpaceScribeModule.base', 'Show more spaces'))->id('space-scribe-more')->sm()->loader(false)->cssClass('mb-2' . ($spaces['more'] ? '' : ' d-none')) ?>
        <p class="text-body-secondary small">
            <?= Yii::t('SpaceScribeModule.base', 'The selected spaces go to the top, in the order you select them. Change it by dragging them or with the arrows.') ?>
        </p>

        <?= $form->field($model, 'layout')->radioList(BulkForm::layoutOptions()) ?>
        <?= $form->field($model, 'format')->radioList($formats) ?>
        <div class="row gx-3">
            <div class="col-sm-6"><?= $form->field($model, 'from')->input('date') ?></div>
            <div class="col-sm-6"><?= $form->field($model, 'to')->input('date') ?></div>
        </div>
        <?= $form->field($model, 'comments')->checkbox() ?>
        <?php if ($model->module->getIncludeImages()): ?>
            <?= $form->field($model, 'images')->checkbox() ?>
        <?php endif ?>
        <?= Button::primary(Yii::t('SpaceScribeModule.base', 'Export'))->icon('download')->submit() ?>
        <?php ActiveForm::end() ?>
        <?= $this->render('../_rightToLeft', ['module' => $model->module]) ?>
    </div>
</div>
