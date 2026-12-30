<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\modules\space\widgets\HeaderControlsMenu;
use humhub\modules\spaceScribe\Events;
use humhub\modules\spaceScribe\Module;
use humhub\modules\user\models\User;

return [
    'id' => 'space-scribe',
    'class' => Module::class,
    'namespace' => 'humhub\modules\spaceScribe',
    'events' => [
        [
            'class' => HeaderControlsMenu::class,
            'event' => HeaderControlsMenu::EVENT_INIT,
            'callback' => [Events::class, 'onSpaceHeaderControlsMenuInit'],
        ],
        [
            'class' => User::class,
            'event' => User::EVENT_BEFORE_SOFT_DELETE,
            'callback' => [Events::class, 'onUserDelete'],
        ],
        [
            'class' => User::class,
            'event' => User::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onUserDelete'],
        ],
        [
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
];
