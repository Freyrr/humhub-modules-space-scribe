<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\file\models\File;

/**
 * A file attached to a content or a comment.
 */
final class Attachment
{
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        public readonly int $size,
        /** The file, when it is an image. */
        public readonly ?File $image,
        public readonly string $guid = '',
        public readonly string $mimeType = '',
    ) {
    }
}
