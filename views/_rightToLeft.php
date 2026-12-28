<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\modules\spaceScribe\assets\SpaceScribeAsset;
use humhub\modules\spaceScribe\Module;
use humhub\widgets\bootstrap\Button;

/**
 * The notice of humhub.spaceScribe.js before a PDF export with text written
 * from right to left. Without the script the export just starts.
 */

/* @var $this View */
/* @var $module Module */

SpaceScribeAsset::register($this);
$word = in_array(Module::FORMAT_DOCX, $module->getFormats(), true);
?>
<template id="space-scribe-right-to-left">
    <div class="modal fade" tabindex="-1" aria-labelledby="space-scribe-notice-title">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title" id="space-scribe-notice-title"><?= Yii::t('SpaceScribeModule.base', 'Text from right to left') ?></h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= Yii::t('SpaceScribeModule.base', 'Cancel') ?>"></button>
                </div>
                <div class="modal-body">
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
                </div>
                <div class="modal-footer">
                    <?= Button::light(Yii::t('SpaceScribeModule.base', 'Continue with PDF'))->loader(false)->options(['data-format' => 'pdf']) ?>
                    <?php if ($word): ?>
                        <?= Button::primary(Yii::t('SpaceScribeModule.base', 'Export to Word'))->loader(false)->options(['data-format' => 'docx']) ?>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </div>
</template>
