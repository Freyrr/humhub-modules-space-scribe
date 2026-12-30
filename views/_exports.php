<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\spaceScribe\models\ConfigureForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\BulkExporter;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\widgets\bootstrap\Button;

/**
 * The exports of the user, which humhub.spaceScribe.js keeps up to date.
 */

/* @var $this View */
/* @var $module Module */
/* @var $exports array[] see BulkStore */
/* @var $started bool whether the page downloads the first one as soon as it is ready */
/* @var $url callable the address of an action of the page: (string $action, array $params) */

$store = new BulkStore($module);
$running = array_filter($exports, static fn($export) => in_array($export['status'], [BulkStore::WAITING, BulkStore::RUNNING], true)) !== [];
?>
<?php // Only administrators can set it. ?>
<?php if (Yii::$app->user->isAdmin() && !BulkStore::knowsAddress()): ?>
    <div class="alert alert-warning" id="space-scribe-address">
        <?= Yii::t('SpaceScribeModule.base', 'The links to HumHub in these files will not work: the base URL of the platform is missing or is a local address. Set it in Administration → Settings → General.') ?>
    </div>
<?php endif ?>
<div id="space-scribe-exports" data-url="<?= Html::encode($url('index')) ?>"<?= $running ? ' data-running="1"' : '' ?><?= $started ? ' data-started="1"' : '' ?>>
    <?php foreach ($exports as $export): ?>
        <?php
        $total = count($export['spaces']);
        $problems = array_filter($export['spaces'], static fn($entry) => $entry['problem'] !== null);
        ?>
        <div class="border rounded p-3 mb-3 space-scribe-export space-scribe-export-<?= Html::encode($export['status']) ?>" data-status="<?= Html::encode($export['status']) ?>">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div class="space-scribe-export-text">
                    <?php if ($export['space'] === null): ?>
                        <strong><?= Html::encode(Yii::t('SpaceScribeModule.base', '{count, plural, =1{One space} other{# spaces}}', ['count' => $total])) ?></strong> ·
                    <?php endif ?>
                    <?= Html::encode(ConfigureForm::formatOptions()[$export['options']['format'] ?? ''] ?? '') ?>
                    · <?= Yii::$app->formatter->asDatetime($export['createdAt'], 'short') ?>
                    <br>
                    <?php if ($export['status'] === BulkStore::WAITING): ?>
                        <?= Yii::t('SpaceScribeModule.base', 'Waiting for the background jobs of HumHub.') ?>
                    <?php elseif ($export['status'] === BulkStore::RUNNING && $export['space'] !== null): ?>
                        <?= Yii::t('SpaceScribeModule.base', 'The file is being written. You can leave this page and come back.') ?>
                    <?php elseif ($export['status'] === BulkStore::RUNNING): ?>
                        <?= Yii::t('SpaceScribeModule.base', '{done} of {total} spaces written. You can leave this page and come back.', ['done' => $export['current'], 'total' => $total]) ?>
                    <?php elseif ($export['status'] === BulkStore::DONE): ?>
                        <?= Yii::t('SpaceScribeModule.base', 'Ready ({size}). Deleted by itself on {date}.', [
                            'size' => Yii::$app->formatter->asShortSize($export['size'], 1),
                            'date' => Yii::$app->formatter->asDate($store->deletedAt($export), 'medium'),
                        ]) ?>
                    <?php else: ?>
                        <span class="text-danger"><?= Html::encode(BulkExporter::problem((string)$export['error'])) ?></span>
                    <?php endif ?>
                </div>
                <div class="d-flex gap-2">
                    <?php if ($export['status'] === BulkStore::DONE): ?>
                        <?= Button::primary(Yii::t('SpaceScribeModule.base', 'Download'))->icon('download')->link($url('download', ['token' => $export['token']]), false)->options(['data-download' => $export['space'] === null ? null : 1])->sm()->loader(false) ?>
                    <?php endif ?>
                    <?= Html::beginForm($url('delete', ['token' => $export['token']])) ?>
                    <?= in_array($export['status'], [BulkStore::WAITING, BulkStore::RUNNING], true)
                        ? Button::light(Yii::t('SpaceScribeModule.base', 'Cancel'))->sm()->confirm(null, Yii::t('SpaceScribeModule.base', 'Stop this export? What is written so far is deleted.'))->submit()
                        : Button::light(Yii::t('SpaceScribeModule.base', 'Delete'))->sm()->confirm(null, Yii::t('SpaceScribeModule.base', 'Delete this export? Its file cannot be downloaded any more.'))->submit() ?>
                    <?= Html::endForm() ?>
                </div>
            </div>
            <?php foreach (array_slice($problems, 0, 20) as $entry): ?>
                <div class="text-danger small"><?= Html::encode($entry['name'] . ': ' . BulkExporter::problem($entry['problem'])) ?></div>
            <?php endforeach ?>
            <?php if (count($problems) > 20): ?>
                <div class="text-danger small">… +<?= count($problems) - 20 ?></div>
            <?php endif ?>
        </div>
    <?php endforeach ?>
</div>
<div class="visually-hidden" role="status" id="space-scribe-status"></div>
