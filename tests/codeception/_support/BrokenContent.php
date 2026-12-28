<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe;

use humhub\modules\content\components\ContentActiveRecord;
use RuntimeException;

/**
 * The content of a module whose code fails. Its record is the one of a post.
 */
class BrokenContent extends ContentActiveRecord
{
    public static bool $viewFails = false;
    public static bool $textFails = false;

    public static function tableName()
    {
        return 'post';
    }

    public function getContentName()
    {
        return 'Broken';
    }

    public function getContentDescription()
    {
        throw new RuntimeException('The other module fails.');
    }

    public function getAttribute($name)
    {
        return self::$textFails && $name === 'message' ? throw new RuntimeException('The other module fails.') : parent::getAttribute($name);
    }

    public function canView($user = null): bool
    {
        return self::$viewFails ? throw new RuntimeException('The other module fails.') : true;
    }
}
