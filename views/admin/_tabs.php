<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;

/* @var $this View */
/* @var $active string */

$tabs = ['admin' => [Yii::t('SpaceScribeModule.base', 'Settings'), ['/space-scribe/admin']]];
if (Yii::$app->user->isAdmin()) {
    $tabs['bulk'] = [Yii::t('SpaceScribeModule.base', 'Export spaces'), ['/space-scribe/bulk']];
}
?>
<ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $id => [$label, $route]): ?>
        <li class="nav-item"><?= Html::a(Html::encode($label), $route, ['class' => 'nav-link' . ($id === $active ? ' active' : ''), 'aria-current' => $id === $active ? 'page' : null]) ?></li>
    <?php endforeach ?>
</ul>
