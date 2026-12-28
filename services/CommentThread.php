<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use Closure;
use IteratorAggregate;
use Traversable;

/**
 * Many comments, read from the database only while they are written.
 *
 * @implements IteratorAggregate<int, Message>
 */
final class CommentThread implements IteratorAggregate
{
    /** @param Closure(): iterable<Message> $read */
    public function __construct(private readonly Closure $read)
    {
    }

    public function getIterator(): Traversable
    {
        yield from ($this->read)();
    }
}
