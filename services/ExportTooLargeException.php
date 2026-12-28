<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use RuntimeException;

/**
 * The export was stopped before PHP would have ended it with a fatal error.
 */
class ExportTooLargeException extends RuntimeException
{
}
