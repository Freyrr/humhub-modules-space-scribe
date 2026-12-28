<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

/**
 * One message of the conversation: a content of the stream, or a comment.
 * The texts are blocks, see RichTextParser.
 */
final class Message
{
    /**
     * @param array<int, array> $blocks
     * @param Attachment[] $attachments
     * @param Message[]|CommentThread $comments in the order of the page, each
     *   with its own answers; an empty array when there are none
     */
    public function __construct(
        public readonly string $author,
        public readonly string $date,
        /** Name of the type and state, such as "Poll" or "edited". */
        public readonly array $labels,
        /** Title of a content that is not a post. */
        public readonly string $title,
        public readonly string $url,
        public readonly array $blocks,
        public readonly array $attachments,
        public array|CommentThread $comments = [],
        /** The same for programs, see StructuredWriter: ids, ISO dates, the text as it is stored. */
        public readonly array $data = [],
    ) {
    }
}
