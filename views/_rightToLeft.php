<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\modules\spaceScribe\assets\SpaceScribeAsset;
use humhub\modules\spaceScribe\Module;
use humhub\widgets\bootstrap\Button;
use humhub\widgets\modal\Modal;

/**
 * The notice of humhub.spaceScribe.js before a PDF export with text written
 * from right to left. Without the script the export just starts.
 */

/* @var $this View */
/* @var $module Module */

SpaceScribeAsset::register($this);
$word = in_array(Module::FORMAT_DOCX, $module->getFormats(), true);
$footer = Button::light(Yii::t('SpaceScribeModule.base', 'Continue with PDF'))->loader(false)->options(['data-format' => 'pdf']);
if ($word) {
    $footer .= ' ' . Button::primary(Yii::t('SpaceScribeModule.base', 'Export to Word'))->loader(false)->options(['data-format' => 'docx']);
}
?>
<template id="space-scribe-right-to-left">
    <?php // The script opens a copy of it: nothing to start here. ?>
    <?php Modal::begin([
        'id' => 'space-scribe-notice',
        'title' => Yii::t('SpaceScribeModule.base', 'Text from right to left'),
        'footer' => $footer,
        'clientOptions' => false,
    ]) ?>
        <p>
            <?= Yii::t('SpaceScribeModule.base', 'This export has text in Arabic, Hebrew or another language written from right to left. PDF files do not show it correctly: its letters are not joined and stand in the wrong order.') ?>
            <?php if ($word): ?>
                <?= Yii::t('SpaceScribeModule.base', 'Word files show it correctly.') ?>
            <?php endif ?>
        </p>
        <div class="space-scribe-notice-spaces d-none">
            <strong><?= Yii::t('SpaceScribeModule.base', 'Spaces with this text:') ?></strong>
            <ul></ul>
        </div>
    <?php Modal::end() ?>
</template>
