<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\modules\space\widgets\Menu;
use humhub\modules\spaceScribe\Events;
use humhub\modules\spaceScribe\Module;

return [
    'id' => 'space-scribe',
    'class' => Module::class,
    'namespace' => 'humhub\modules\spaceScribe',
    'events' => [
        [
            'class' => Menu::class,
            'event' => Menu::EVENT_INIT,
            'callback' => [Events::class, 'onSpaceMenuInit'],
        ],
        [
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
];
