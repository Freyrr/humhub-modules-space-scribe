<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use RuntimeException;

/**
 * The user deleted the export while it was written.
 */
class ExportCancelledException extends RuntimeException
{
}
