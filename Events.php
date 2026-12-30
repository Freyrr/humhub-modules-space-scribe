<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe;

use humhub\helpers\ControllerHelper;
use humhub\modules\space\models\Space;
use humhub\modules\space\widgets\HeaderControlsMenu;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\ui\menu\MenuLink;
use humhub\modules\user\models\User;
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
     * "Export conversation" in the menu behind the gear icon of a space, with the
     * other actions nobody needs every day.
     */
    public static function onSpaceHeaderControlsMenuInit(Event $event): void
    {
        try {
            $menu = $event->sender;
            $module = Yii::$app->getModule('space-scribe');
            if (!$module instanceof Module || !$menu instanceof HeaderControlsMenu || !$menu->space instanceof Space
                || !$module->canExport($menu->space)) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'space-scribe-export',
                'label' => Yii::t('SpaceScribeModule.base', 'Export conversation'),
                'url' => $menu->space->createUrl('/space-scribe/space/index'),
                'icon' => 'download',
                // Below the entries for administrators, above their divider (500).
                'sortOrder' => 450,
                'isActive' => ControllerHelper::isActivePath('space-scribe', 'space'),
            ]));
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
    }

    /**
     * The exports go with the user who made them; one that is still being
     * written stops.
     */
    public static function onUserDelete(Event $event): void
    {
        try {
            $module = Yii::$app->getModule('space-scribe');
            if ($module instanceof Module && $event->sender instanceof User) {
                (new BulkStore($module))->deleteAll((int)$event->sender->id);
            }
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
    }

    /**
     * Deletes the old exports, and what interrupted ones left behind.
     */
    public static function onCronDailyRun(Event $event): void
    {
        try {
            $module = Yii::$app->getModule('space-scribe');
            if ($module instanceof Module) {
                Exporter::remove(Yii::getAlias(Exporter::OLD_DIRECTORY));
                (new BulkStore($module))->cleanUp();
            }
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
    }
}
