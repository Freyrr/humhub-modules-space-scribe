<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use Closure;
use Generator;
use humhub\modules\comment\models\Comment;
use yii\db\ActiveQuery;

/**
 * The comments of a content that has too many to be loaded together: each
 * CommentThread reads its own part while it is written.
 *
 * HumHub knows comments and their answers. Its database can hold more: long
 * chains of answers to answers, and even comments that answer each other in a
 * circle, left by old versions, imports or damage. Both are written, and
 * neither with a recursion as deep as the data.
 */
final class CommentReader
{
    /** Answers that stand deeper follow, at this depth, the one they answer. */
    public const MAX_DEPTH = 8;

    /** @var int[] see circles() */
    private readonly array $circles;

    /**
     * @param Closure $progress called between two parts; it can stop the export with an exception
     * @param Closure $messages turns comments into messages, both by id
     */
    public function __construct(
        private readonly int $contentId,
        private readonly Closure $progress,
        private readonly Closure $messages,
    ) {
        $this->circles = self::find(...$this->nested());
    }

    /** The comments that are no answer. */
    public function comments(): CommentThread
    {
        // An answer to a comment that does not exist any more stands alone.
        $query = self::withParent(Comment::find()->where(['comment.content_id' => $this->contentId]), 'LEFT JOIN')
            ->andWhere(['or', ['parent.id' => null], ['comment.id' => $this->circles]]);

        return new CommentThread(function () use ($query): iterable {
            foreach ($this->load($query) as $messages) {
                $this->answer($messages, 1);
                yield from array_values($messages);
            }
        });
    }

    /**
     * Where a circle of answers is opened: its oldest comment stands alone,
     * or none of them would be found from the comments that are no answer.
     *
     * @param array<int, int> $parents comment => the one it answers; only
     *   those whose parent is an answer too are needed
     * @return int[]
     */
    public static function circles(array $parents): array
    {
        ksort($parents);
        $edges = ['', ''];
        foreach ($parents as $id => $parent) {
            $edges[0] .= pack('J', $id);
            $edges[1] .= pack('J', $parent);
        }

        return self::find(...$edges);
    }

    /**
     * The same with ids and parents of 8 bytes each, sorted by id: a damaged
     * database can have very many, and an array takes five times as much.
     *
     * @return int[]
     */
    private static function find(string $ids, string $parents): array
    {
        $count = intdiv(strlen($ids), 8);
        $next = static function (int $i) use ($ids, $parents, $count): ?int {
            $wanted = substr($parents, $i * 8, 8);
            for ($low = 0, $high = $count - 1; $low <= $high;) {
                $middle = ($low + $high) >> 1;
                $order = strcmp(substr($ids, $middle * 8, 8), $wanted);
                if ($order === 0) {
                    return $middle;
                }
                $order < 0 ? $low = $middle + 1 : $high = $middle - 1;
            }

            return null;
        };
        $circles = [];
        // 0: not seen, 1: on the way from this start, 2: done.
        $seen = str_repeat('0', $count);
        for ($start = 0; $start < $count; $start++) {
            for ($i = $start; $i !== null && $seen[$i] === '0'; $i = $next($i)) {
                $seen[$i] = '1';
            }
            if ($i !== null && $seen[$i] === '1') {
                $oldest = $i;
                for ($j = $next($i); $j !== $i; $j = $next($j)) {
                    $oldest = min($oldest, $j);
                }
                $circles[] = unpack('J', $ids, $oldest * 8)[1];
            }
            for ($i = $start; $i !== null && $seen[$i] === '1'; $i = $next($i)) {
                $seen[$i] = '2';
            }
        }

        return $circles;
    }

    /** @return array{string, string} the answers to answers, for find(); none in what HumHub writes itself */
    private function nested(): array
    {
        $ids = $parents = '';
        $last = 0;
        do {
            ($this->progress)();
            $rows = self::withParent(Comment::find()->where(['comment.content_id' => $this->contentId]), 'INNER JOIN')
                ->select(['comment.id', 'comment.parent_comment_id'])
                ->andWhere(['not', ['parent.parent_comment_id' => null]])
                ->andWhere(['>', 'comment.id', $last])->orderBy(['comment.id' => SORT_ASC])
                ->limit(ConversationReader::$page)->asArray()->all();
            foreach ($rows as $row) {
                $last = (int)$row['id'];
                $ids .= pack('J', $last);
                $parents .= pack('J', $row['parent_comment_id']);
            }
        } while ($rows !== [] && count($rows) === ConversationReader::$page);

        return [$ids, $parents];
    }

    private static function withParent(ActiveQuery $query, string $join): ActiveQuery
    {
        return $query->join($join, ['parent' => Comment::tableName()], 'parent.id = comment.parent_comment_id AND parent.content_id = comment.content_id AND parent.id <> comment.id');
    }

    /** @param int|int[] $parents */
    private function answersTo(int|array $parents): ActiveQuery
    {
        return Comment::find()
            ->where(['comment.content_id' => $this->contentId, 'comment.parent_comment_id' => $parents])
            ->andWhere('comment.id <> comment.parent_comment_id')
            ->andWhere(['not in', 'comment.id', $this->circles]);
    }

    /**
     * Gives some comments their answers: at once when they are few, in parts
     * where there are many.
     *
     * @param array<int, Message> $messages by id
     * @param int $depth of these comments
     */
    private function answer(array $messages, int $depth): void
    {
        $few = [];
        $size = new CommentSize();
        foreach ($this->sizes(array_keys($messages)) as $id => $own) {
            if ($depth + 1 < self::MAX_DEPTH && $size->add($own)) {
                $few[] = $id;
            } else {
                $messages[$id]->comments = $this->thread($id, $depth + 1);
            }
        }
        if ($few === []) {
            return;
        }
        ($this->progress)();
        $comments = $this->answersTo($few)->with('createdBy')
            ->orderBy(['comment.created_at' => SORT_ASC, 'comment.id' => SORT_ASC])->indexBy('id')->all();
        $answers = $comments === [] ? [] : ($this->messages)($comments);
        foreach ($answers as $id => $answer) {
            $messages[$comments[$id]->parent_comment_id]->comments[] = $answer;
        }
        unset($comments);
        $this->answer($answers, $depth + 1);
    }

    /** The answers to one comment, which stand at this depth. */
    private function thread(int $parent, int $depth): CommentThread
    {
        return new CommentThread(function () use ($parent, $depth): iterable {
            if ($depth >= self::MAX_DEPTH) {
                yield from $this->below($parent);

                return;
            }
            foreach ($this->load($this->answersTo($parent)) as $messages) {
                $this->answer($messages, $depth);
                yield from array_values($messages);
            }
        });
    }

    /** All that is below a comment, each answer followed by its own ones. */
    private function below(int $parent): Generator
    {
        $open = [$this->children($parent)];
        while ($open !== []) {
            $answers = end($open);
            if (!$answers->valid()) {
                array_pop($open);
                continue;
            }
            $id = $answers->key();
            [$message, $answered] = $answers->current();
            $answers->next();
            if (!$answers->valid()) {
                // Not kept: a long chain would keep one for each answer.
                array_pop($open);
            }
            yield $message;
            unset($message);
            if ($answered) {
                $open[] = $this->children($id);
            }
        }
    }

    /** @return Generator<int, array{Message, bool}> by id, with whether it has answers */
    private function children(int $parent): Generator
    {
        foreach ($this->load($this->answersTo($parent)) as $messages) {
            $answered = $this->sizes(array_keys($messages));
            foreach ($messages as $id => $message) {
                yield $id => [$message, isset($answered[$id])];
            }
        }
    }

    /**
     * @param int[] $ids
     * @return array<int, array{int, int}> number and length of the answers, of those that have some
     */
    private function sizes(array $ids): array
    {
        $rows = $ids === [] ? [] : $this->answersTo($ids)
            ->select(['parent' => 'comment.parent_comment_id', 'number' => 'COUNT(*)', 'length' => 'SUM(LENGTH(comment.message))'])
            ->groupBy('comment.parent_comment_id')->asArray()->all();

        return array_map(static fn($row) => [(int)$row['number'], (int)$row['length']], array_column($rows, null, 'parent'));
    }

    /**
     * @return iterable<array<int, Message>> by id, some at a time, from the oldest
     */
    private function load(ActiveQuery $query): iterable
    {
        foreach (ConversationReader::ids($query) as $ids) {
            foreach (array_chunk($ids, 200) as $chunk) {
                $lengths = Comment::find()->select(['LENGTH(message)', 'id'])->where(['id' => $chunk])->indexBy('id')->column();
                $part = [];
                $size = new CommentSize();
                foreach ($chunk as $id) {
                    if (!$size->add([1, (int)($lengths[$id] ?? 0)]) && $part !== []) {
                        yield $this->loadPart($part);
                        $part = [];
                        $size = new CommentSize();
                        $size->add([1, (int)($lengths[$id] ?? 0)]);
                    }
                    $part[] = $id;
                }
                yield $this->loadPart($part);
            }
        }
    }

    /** @return array<int, Message> */
    private function loadPart(array $ids): array
    {
        ($this->progress)();
        $comments = Comment::find()->where(['comment.id' => $ids])->with('createdBy')
            ->orderBy(['comment.created_at' => SORT_ASC, 'comment.id' => SORT_ASC])->indexBy('id')->all();

        return $comments === [] ? [] : ($this->messages)($comments);
    }
}
