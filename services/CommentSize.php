<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

/**
 * Counts comments that would be loaded together. Their length matters as much
 * as their number: ready to be written, a text with much formatting takes
 * more than 100 times its length.
 */
final class CommentSize
{
    /** Bytes of text loaded together, unless one comment alone is longer. */
    private const LENGTH = 65536;

    private int $number = 0;
    private int $length = 0;

    /**
     * @param array{int, int} $more number and length
     * @return bool false when they are too many with those: they are not counted then
     */
    public function add(array $more): bool
    {
        if ($this->number + $more[0] > ConversationReader::$comments || $this->length + $more[1] > self::LENGTH) {
            return false;
        }
        $this->number += $more[0];
        $this->length += $more[1];

        return true;
    }
}
