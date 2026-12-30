<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\modules\spaceScribe\assets\SpaceScribeAsset;
use humhub\modules\spaceScribe\models\ConfigureForm;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\form\ActiveForm;
use yii\helpers\Url;

/* @var $this View */
/* @var $model ConfigureForm */

SpaceScribeAsset::register($this);
?>
<div class="panel panel-default">
    <div class="panel-heading">
        <?= Yii::t('SpaceScribeModule.base', '<strong>Space</strong> Scribe') ?>
    </div>
    <div class="panel-body">
        <?= $this->render('_tabs', ['active' => 'admin']) ?>
        <p class="text-body-secondary">
            <?= Yii::t('SpaceScribeModule.base', 'Every space has "Export conversation" in the menu behind the gear icon of its header. The administrators of a space can deactivate the module there; its default state for all the spaces is chosen in Administration → Modules.') ?>
        </p>
        <p class="text-body-secondary">
            <?= Yii::t('SpaceScribeModule.base', 'The owner and the administrators of a space can export it. They can allow its moderators and members too, in the permissions of the space. Everybody exports only what they can see.') ?>
        </p>

        <?php $form = ActiveForm::begin(['id' => 'space-scribe-settings', 'acknowledge' => true]) ?>
        <?= $form->field($model, 'formats')->checkboxList(ConfigureForm::formatOptions()) ?>
        <?= $form->field($model, 'maxEntries')->input('number', ['min' => 0]) ?>
        <?= $form->field($model, 'includeImages')->checkbox() ?>
        <?= $form->field($model, 'description')->checkbox() ?>
        <?= $form->field($model, 'index')->checkbox() ?>
        <h4 class="mt-4"><?= Yii::t('SpaceScribeModule.base', 'PDF and Word') ?></h4>
        <div class="row gx-3">
            <div class="col-md-6"><?= $form->field($model, 'paperSize')->dropDownList(ConfigureForm::paperSizeOptions()) ?></div>
            <div class="col-md-6"><?= $form->field($model, 'orientation')->dropDownList(ConfigureForm::orientationOptions()) ?></div>
        </div>
        <?= $form->field($model, 'cover')->checkbox() ?>
        <?= $form->field($model, 'chapterBreak')->checkbox() ?>
        <?= $form->beginCollapsibleFields(Yii::t('SpaceScribeModule.base', 'Advanced'), !$model->hasErrors('margins') && !$model->hasErrors('textSize')
            && !$model->hasErrors('pageNumbers') && !$model->hasErrors('headerText') && !$model->hasErrors('footerText')) ?>
        <div class="row gx-3">
            <div class="col-md-6"><?= $form->field($model, 'margins')->dropDownList(ConfigureForm::marginOptions()) ?></div>
            <div class="col-md-6"><?= $form->field($model, 'textSize')->dropDownList(ConfigureForm::textSizeOptions()) ?></div>
        </div>
        <?= $form->field($model, 'pageNumbers')->dropDownList(ConfigureForm::pageNumberOptions()) ?>
        <?= $form->field($model, 'headerText')->textInput(['maxlength' => 200]) ?>
        <?= $form->field($model, 'footerText')->textInput(['maxlength' => 200]) ?>
        <?= $form->endCollapsibleFields() ?>
        <h4 class="mt-4"><?= Yii::t('SpaceScribeModule.base', 'Markdown and text') ?></h4>
        <?= $form->field($model, 'separators')->checkbox() ?>
        <h4 class="mt-4"><?= Yii::t('SpaceScribeModule.base', 'JSON and XML') ?></h4>
        <?= $form->field($model, 'embedLimit')->input('number', ['min' => 1, 'max' => 50]) ?>
        <?= Button::save()->submit() ?>
        <?= Button::light(Yii::t('SpaceScribeModule.base', 'Reset to defaults'))
            ->action('spaceScribe.reset', Url::to(['reset']))
            ->confirm(null, Yii::t('SpaceScribeModule.base', 'Put all the settings of this page back to their defaults? Your own values are lost.'), Yii::t('SpaceScribeModule.base', 'Reset to defaults')) ?>
        <?php ActiveForm::end() ?>
    </div>
</div>
