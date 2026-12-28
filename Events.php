<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe;

use humhub\helpers\ControllerHelper;
use humhub\modules\space\models\Space;
use humhub\modules\space\widgets\Menu;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\ui\menu\MenuLink;
use Throwable;
use Yii;
use yii\base\Event;

/**
 * Event handlers.
 *
 * No error of this module may ever break a page of a space or the cron:
 * whatever escapes a handler is logged, and the menu has no entry.
 */
class Events
{
    /**
     * "Export conversation" in the menu of a space, right below the stream.
     */
    public static function onSpaceMenuInit(Event $event): void
    {
        try {
            $menu = $event->sender;
            $module = Yii::$app->getModule('space-scribe');
            if (!$module instanceof Module || !$menu instanceof Menu || !$menu->space instanceof Space
                || !$module->canExport($menu->space)) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'space-scribe-export',
                'label' => Yii::t('SpaceScribeModule.base', 'Export conversation'),
                'url' => $menu->space->createUrl('/space-scribe/space/index'),
                'icon' => 'download',
                // The stream has 100, the entries of the other modules more.
                'sortOrder' => 101,
                'isActive' => ControllerHelper::isActivePath('space-scribe', 'space'),
            ]));
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
    }

    /**
     * Deletes the old exports of several spaces, and what exports that were
     * interrupted left behind.
     */
    public static function onCronDailyRun(Event $event): void
    {
        try {
            $module = Yii::$app->getModule('space-scribe');
            if ($module instanceof Module) {
                Exporter::removeLeftovers();
                (new BulkStore($module))->cleanUp();
            }
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
    }
}
