<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\widgets\bootstrap\Tabs;

/* @var $this View */
/* @var $active string */

$items = [[
    'label' => Yii::t('SpaceScribeModule.base', 'Settings'),
    'url' => ['/space-scribe/admin'],
    'active' => $active === 'admin',
]];
if (Yii::$app->user->isAdmin()) {
    $items[] = [
        'label' => Yii::t('SpaceScribeModule.base', 'Export spaces'),
        'url' => ['/space-scribe/bulk'],
        'active' => $active === 'bulk',
    ];
}
?>
<?= Tabs::widget(['items' => $items, 'renderTabContent' => false, 'options' => ['class' => 'mb-3']]) ?>
