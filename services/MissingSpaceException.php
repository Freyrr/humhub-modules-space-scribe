<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use RuntimeException;

/**
 * The space was deleted after the export was asked for.
 */
class MissingSpaceException extends RuntimeException
{
}
