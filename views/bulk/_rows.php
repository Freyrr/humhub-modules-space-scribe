<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\widgets\bootstrap\Button;

/* @var $this View */
/* @var $rows array[] see SpaceList */
/* @var $chosen bool */
/* @var $except int[] left out of "all" */
?>
<?php foreach ($rows as $space): ?>
    <?php $ofAll = $space['all'] && !in_array($space['id'], $except ?? [], true) ?>
    <li data-id="<?= $space['id'] ?>" data-name="<?= Html::encode(mb_strtolower($space['name'])) ?>"<?= $space['all'] ? ' data-all="1"' : '' ?><?= $chosen ? ' class="chosen"' : ($ofAll ? ' class="of-all"' : '') ?>>
        <label>
            <input type="checkbox"<?= $chosen || $ofAll ? ' checked' : '' ?>>
            <span class="space-scribe-number"></span>
            <span><?= Html::encode($space['name']) ?></span>
            <?php if ($space['publicOnly']): ?>
                <span class="badge bg-light text-body-secondary"><?= Yii::t('SpaceScribeModule.base', 'public content only') ?></span>
            <?php endif ?>
        </label>
        <span class="space-scribe-move">
            <?= Button::light()->icon('arrow-up')->sm()->loader(false)->options(['data-move' => 'up', 'aria-label' => Yii::t('SpaceScribeModule.base', 'Move up') . ': ' . $space['name']]) ?>
            <?= Button::light()->icon('arrow-down')->sm()->loader(false)->options(['data-move' => 'down', 'aria-label' => Yii::t('SpaceScribeModule.base', 'Move down') . ': ' . $space['name']]) ?>
        </span>
    </li>
<?php endforeach ?>
