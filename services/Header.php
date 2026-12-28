<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

/**
 * The first lines of an export, or of a space in an export of several.
 */
final class Header
{
    /**
     * @param array<string, string> $facts label => value
     * @param array $data the same for programs, see StructuredWriter: export
     *   (what the file is) and space (the space these lines are about)
     */
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly string $language,
        public readonly array $facts,
        public readonly string $description = '',
        public readonly array $data = [],
    ) {
    }
}
