<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use DateTimeImmutable;
use DateTimeZone;
use humhub\components\behaviors\PolymorphicRelation;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\content\widgets\richtext\converter\RichTextToPlainTextConverter;
use humhub\modules\file\models\File;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\Module;
use humhub\modules\stream\models\StreamQuery;
use humhub\modules\user\models\User;
use Throwable;
use Yii;
use yii\db\ActiveQuery;
use yii\helpers\Url;

/**
 * Reads the conversation of a space, from the oldest content to the newest,
 * as the current user can see it.
 *
 * It is what the stream of the space shows, plus the archived content, which
 * the stream only shows with a filter. Left out, as in the stream: drafts,
 * scheduled and deleted content, content hidden from the stream and, unless
 * the platform shows it, content of disabled users. Unlike the stream it
 * does not leave out the people the user has blocked: an export with silent
 * holes would be worse.
 */
class ConversationReader
{
    /** Content loaded together, to keep the memory low. */
    private const BATCH = 50;

    /** Comments loaded together; a content with more is read in parts. See also CommentSize. */
    public static int $comments = 1000;

    /** Rows that are only counted or put in order, taken from the database together. */
    public static int $page = 5000;

    /** The first moment a database can compare; older ones are damaged. */
    private const FIRST = '1000-01-01 00:00:00';

    private readonly RichTextParser $parser;

    /**
     * @param string|null $from first moment, as stored in the database
     * @param string|null $before first moment left out
     */
    public function __construct(
        private readonly Module $module,
        private readonly Space $space,
        private readonly ?string $from = null,
        private readonly ?string $before = null,
        private readonly bool $withComments = true,
    ) {
        $this->parser = new RichTextParser();
    }

    public function count(): int
    {
        return (int)$this->query()->count();
    }

    /**
     * @param callable|null $progress called while a content with many
     *   comments is read; it can stop the export with an exception
     * @return iterable<Message>
     */
    public function messages(?callable $progress = null): iterable
    {
        $progress ??= static fn() => Exporter::checkResources();
        foreach (self::ids($this->query()) as $ids) {
            foreach ($this->batches($ids) as [$batch, $many]) {
                $contents = Content::find()->where(['content.id' => $batch])->with('createdBy')->indexBy('id')->all();
                $comments = $this->withComments && !$many ? $this->comments($batch) : [];
                foreach ($batch as $id) {
                    // The query already asks for readable content. This is the
                    // check of HumHub itself, for whatever it does not know.
                    if (isset($contents[$id]) && $this->canView($contents[$id])) {
                        yield $this->message($contents[$id], $many ? $this->manyComments((int)$id, $progress) : $comments[$id] ?? []);
                    }
                }
            }
        }
    }

    /**
     * The ids of content or comments from the oldest to the newest, some at a
     * time: a space can have hundreds of thousands. What is added meanwhile
     * is left out, and moves nothing.
     *
     * @return iterable<int[]>
     */
    public static function ids(ActiveQuery $query): iterable
    {
        $table = $query->modelClass::tableName();
        $date = $table . '.created_at';
        $id = $table . '.id';
        $query = (clone $query)->select([$id, $date])->andWhere(['<=', $id, (int)$query->modelClass::find()->max($id)])->limit(self::$page)->asArray();

        // Without a date, or with one no database compares: by their id.
        $last = 0;
        do {
            $rows = (clone $query)->andWhere(['or', [$date => null], ['<', $date, self::FIRST]])->andWhere(['>', $id, $last])->orderBy([$id => SORT_ASC])->all();
            if ($rows !== []) {
                $last = (int)end($rows)['id'];
                yield array_map('intval', array_column($rows, 'id'));
            }
        } while (count($rows) === self::$page);

        $moment = self::FIRST;
        $last = 0;
        do {
            $rows = (clone $query)
                ->andWhere(['>=', $date, $moment])
                ->andWhere(['or', ['>', $date, $moment], ['>', $id, $last]])
                ->orderBy([$date => SORT_ASC, $id => SORT_ASC])
                ->all();
            if ($rows !== []) {
                $last = (int)end($rows)['id'];
                $moment = end($rows)['created_at'];
                yield array_map('intval', array_column($rows, 'id'));
            }
        } while (count($rows) === self::$page);
    }

    /**
     * Whether an export would hold text written from right to left. It reads
     * only the texts, and stops at the first one.
     *
     * @throws ExportTooLargeException when it is not done at $end
     */
    public function hasRightToLeft(float $end): bool
    {
        if (RightToLeft::in($this->space->name . ' ' . $this->space->description)) {
            return true;
        }
        $authors = [];
        $last = 0;
        do {
            Exporter::checkResources($end);
            $rows = $this->query()->select(['content.id', 'content.object_model', 'content.object_id', 'content.created_by'])
                ->andWhere(['>', 'content.id', $last])->orderBy(['content.id' => SORT_ASC])->limit(100)->asArray()->all();
            if ($rows === []) {
                break;
            }
            $last = (int)end($rows)['id'];
            $posts = $others = [];
            foreach ($rows as $row) {
                $authors[$row['created_by']] = true;
                if ($row['object_model'] === Post::class) {
                    $posts[] = $row['object_id'];
                } else {
                    $others[] = $row['id'];
                }
            }
            foreach ($posts === [] ? [] : Post::find()->select('message')->where(['id' => $posts])->column() as $text) {
                if (RightToLeft::in((string)$text)) {
                    return true;
                }
            }
            if ($this->withComments && $this->commentsHaveRightToLeft(array_column($rows, 'id'), $authors, $end)) {
                return true;
            }
            foreach ($others === [] ? [] : Content::find()->where(['content.id' => $others])->all() as $content) {
                Exporter::checkResources($end);
                if ($this->canView($content) && RightToLeft::in($this->otherText($content))) {
                    return true;
                }
            }
        } while (count($rows) === 100);
        foreach (array_chunk(array_keys($authors), 200) as $ids) {
            Exporter::checkResources($end);
            foreach (User::find()->where(['user.id' => $ids])->with('profile')->all() as $user) {
                if (RightToLeft::in($this->author($user))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<int, true> $authors gets the authors of the comments */
    private function commentsHaveRightToLeft(array $contentIds, array &$authors, float $end): bool
    {
        $last = 0;
        do {
            Exporter::checkResources($end);
            $rows = Comment::find()->select(['id', 'message', 'created_by'])->where(['content_id' => $contentIds])
                ->andWhere(['>', 'id', $last])->orderBy(['id' => SORT_ASC])->limit(100)->asArray()->all();
            foreach ($rows as $row) {
                $last = (int)$row['id'];
                $authors[$row['created_by']] = true;
                if (RightToLeft::in((string)$row['message'])) {
                    return true;
                }
            }
        } while (count($rows) === 100);

        return false;
    }

    /** Title and text of a content of another module. */
    private function otherText(Content $content): string
    {
        return $this->guarded(function () use ($content): string {
            $model = class_exists((string)$content->object_model) ? $content->getModel() : null;

            return $model instanceof ContentActiveRecord ? $model->getContentDescription() . ' ' . $this->text($model) : '';
        }, '', 'content ' . $content->id);
    }

    /**
     * @param int[] $ids
     * @return iterable<array{int[], bool}> ids of content, and whether it is
     *   one alone with too many comments to load them together
     */
    private function batches(array $ids): iterable
    {
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            $rows = $this->withComments
                ? Comment::find()->select(['content_id', 'number' => 'COUNT(*)', 'length' => 'SUM(LENGTH(message))'])
                    ->where(['content_id' => $chunk])->groupBy('content_id')->indexBy('content_id')->asArray()->all()
                : [];
            $batch = [];
            $size = new CommentSize();
            foreach ($chunk as $id) {
                $own = [(int)($rows[$id]['number'] ?? 0), (int)($rows[$id]['length'] ?? 0)];
                if (!$size->add($own)) {
                    if ($batch !== []) {
                        yield [$batch, false];
                    }
                    $batch = [];
                    $size = new CommentSize();
                    if (!$size->add($own)) {
                        yield [[$id], true];
                        continue;
                    }
                }
                $batch[] = $id;
            }
            if ($batch !== []) {
                yield [$batch, false];
            }
        }
    }

    /**
     * The content belongs to other modules, whose code can fail: that must
     * cost one text, not the export. The failure goes to the log.
     */
    private function guarded(callable $read, mixed $otherwise, string $what): mixed
    {
        try {
            return $read();
        } catch (ExportTooLargeException $e) {
            throw $e;
        } catch (Throwable $e) {
            Yii::error('Cannot read ' . $what . ': ' . $e, 'space-scribe');

            return $otherwise;
        }
    }

    /** Whoever cannot be asked says no: nothing is shown by mistake. */
    private function canView(Content $content): bool
    {
        return (bool)$this->guarded(static function () use ($content): bool {
            if (!$content->canView()) {
                return false;
            }
            // Some modules have rules of their own, which Content does not ask.
            $model = class_exists((string)$content->object_model) ? $content->getModel() : null;

            return !$model instanceof ContentActiveRecord || !method_exists($model, 'canView') || $model->canView();
        }, false, 'the access to content ' . $content->id);
    }

    private static function unreadable(): array
    {
        return [RichTextParser::paragraph(Yii::t('SpaceScribeModule.base', 'This content cannot be read because of an error.'))];
    }

    /** Whether the user can read the private content of the space too. */
    public function seesEverything(): bool
    {
        $user = Yii::$app->user->getIdentity();

        return $this->space->canAccessPrivateContent($user) || $user?->canManageAllContent();
    }

    private function query(): ActiveQuery
    {
        $query = Content::find()
            ->where([
                'content.contentcontainer_id' => $this->space->contentcontainer_id,
                'content.state' => Content::STATE_PUBLISHED,
                'content.stream_channel' => StreamQuery::CHANNEL_DEFAULT,
                'content.hidden' => 0,
            ])
            ->andFilterWhere(['>=', 'content.created_at', $this->from])
            ->andFilterWhere(['<', 'content.created_at', $this->before]);

        $user = Yii::$app->user->getIdentity();
        if (!$this->seesEverything()) {
            $query->andWhere(['OR',
                ['content.visibility' => Content::VISIBILITY_PUBLIC],
                ['content.created_by' => $user?->id ?? 0],
            ]);
        }
        if (!Yii::$app->getModule('stream')->showDeactivatedUserContent) {
            $query->leftJoin('user', 'user.id = content.created_by')
                ->andWhere(['user.status' => User::STATUS_ENABLED]);
        }

        return $query;
    }

    private function message(Content $content, array|CommentThread $comments): Message
    {
        try {
            $model = $content->getModel();
        } catch (Throwable) {
            $model = null;
        }
        $labels = [];
        $title = '';
        $blocks = [];
        $source = null;
        if (!$model instanceof ContentActiveRecord) {
            // Say so, instead of leaving a hole in the conversation.
            $blocks[] = RichTextParser::paragraph(Yii::t('SpaceScribeModule.base', 'This content cannot be read: its module is not enabled any more.'));
        } elseif ($model instanceof Post) {
            $source = (string)$model->message;
            $blocks = $this->guarded(fn() => $this->parser->parse($source), self::unreadable(), 'content ' . $content->id);
        } else {
            [$labels, $title, $blocks] = $this->guarded(function () use ($model, &$source): array {
                $text = $source = $this->text($model);
                $title = $this->plain((string)$model->getContentDescription());

                return [
                    [(string)$model->getContentName()],
                    $title === $this->plain($text) ? '' : $title,
                    $this->parser->parse($text),
                ];
            }, [[], '', self::unreadable()], 'content ' . $content->id);
        }
        if ($content->isUpdated()) {
            $labels[] = Yii::t('SpaceScribeModule.base', 'edited');
        }
        if ($content->isArchived()) {
            $labels[] = Yii::t('SpaceScribeModule.base', 'archived');
        }

        return new Message(
            $this->author($content->createdBy),
            $this->date($content->created_at),
            $labels,
            $title,
            // Works for every type of content, also when its module is disabled.
            Url::to(['/content/perma', 'id' => $content->id], true),
            $blocks,
            $model === null ? [] : $this->guarded(fn() => $this->attachments($model->fileManager->findStreamFiles()), [], 'the files of content ' . $content->id),
            $comments,
            [
                'id' => (int)$content->id,
                'type' => $model instanceof Post ? 'post' : self::type($content),
                'created' => $this->iso($content->created_at),
                'updated' => $content->isUpdated() ? $this->iso($content->updated_at) : null,
                'authorId' => $content->createdBy?->guid,
                'visibility' => $content->isPublic() ? 'public' : 'private',
                'archived' => $content->isArchived(),
                'text' => $source,
            ],
        );
    }

    /** The text of a content of another module, from its usual attributes. */
    private function text(ContentActiveRecord $model): string
    {
        foreach ($this->module->textAttributes as $name) {
            if ($model->hasAttribute($name) && is_string($model->getAttribute($name)) && trim($model->getAttribute($name)) !== '') {
                return $model->getAttribute($name);
            }
        }

        return '';
    }

    private function plain(string $text): string
    {
        return $text === '' ? '' : trim(preg_replace('/\s+/u', ' ', RichTextToPlainTextConverter::process($text)) ?? '');
    }

    /**
     * The comments of some content, with their answers.
     *
     * @param int[] $contentIds
     * @return array<int, Message[]> content id => comments
     */
    private function comments(array $contentIds): array
    {
        $query = Comment::find()
            ->where(['comment.content_id' => $contentIds])
            ->with('createdBy')
            ->orderBy(['comment.created_at' => SORT_ASC, 'comment.id' => SORT_ASC])
            ->indexBy('id');
        $messages = [];
        $places = [];
        foreach ($query->batch(200) as $comments) {
            Exporter::checkResources();
            $messages += $this->commentMessages($comments);
            foreach ($comments as $id => $comment) {
                $places[$id] = [$comment->content_id, $comment->parent_comment_id];
            }
        }

        // As CommentReader does with many of them.
        $parents = [];
        foreach ($places as $id => [$contentId, $parentId]) {
            // An answer to a comment that does not exist any more stands alone.
            if ($parentId !== null && $parentId !== $id && ($places[$parentId][0] ?? null) === $contentId) {
                $parents[$id] = $parentId;
            }
        }
        $parents = array_diff_key($parents, array_flip(CommentReader::circles($parents)));
        $answers = [];
        foreach ($parents as $id => $parentId) {
            $answers[$parentId][] = $id;
        }

        $result = [];
        foreach ($places as $id => [$contentId]) {
            if (isset($parents[$id])) {
                continue;
            }
            $result[$contentId][] = $messages[$id];
            // Each with its depth and the one it is written below.
            $open = array_map(static fn($answer) => [$answer, 2, $id], array_reverse($answers[$id] ?? []));
            while ($open !== []) {
                [$answer, $depth, $above] = array_pop($open);
                $messages[$above]->comments[] = $messages[$answer];
                $next = $depth < CommentReader::MAX_DEPTH ? [$depth + 1, $answer] : [$depth, $above];
                foreach (array_reverse($answers[$answer] ?? []) as $below) {
                    $open[] = [$below, ...$next];
                }
            }
        }

        return $result;
    }

    private function manyComments(int $contentId, callable $progress): CommentThread
    {
        return (new CommentReader($contentId, $progress(...), $this->commentMessages(...)))->comments();
    }

    /**
     * @param array<int, Comment> $comments by id
     * @return array<int, Message> by id, without their answers
     */
    private function commentMessages(array $comments): array
    {
        $files = [];
        $query = File::find()->where([
            'object_model' => PolymorphicRelation::getObjectModel(reset($comments)),
            'object_id' => array_keys($comments),
            'show_in_stream' => 1,
        ]);
        foreach ($query->all() as $file) {
            $files[$file->object_id][] = $file;
        }

        $messages = [];
        foreach ($comments as $id => $comment) {
            $messages[$id] = new Message(
                $this->author($comment->createdBy),
                $this->date($comment->created_at),
                $comment->isUpdated() ? [Yii::t('SpaceScribeModule.base', 'edited')] : [],
                '',
                Url::to(['/comment/perma', 'id' => $id], true),
                $this->guarded(fn() => $this->parser->parse((string)$comment->message), self::unreadable(), 'comment ' . $id),
                $this->guarded(fn() => $this->attachments($files[$id] ?? []), [], 'the files of comment ' . $id),
                [],
                [
                    'id' => (int)$id,
                    'type' => 'comment',
                    'created' => $this->iso($comment->created_at),
                    'updated' => $comment->isUpdated() ? $this->iso($comment->updated_at) : null,
                    'authorId' => $comment->createdBy?->guid,
                    'text' => (string)$comment->message,
                ],
            );
        }

        return $messages;
    }

    /**
     * @param File[] $files
     * @return Attachment[]
     */
    private function attachments(array $files): array
    {
        $result = [];
        foreach ($files as $file) {
            if ($file->canView()) {
                $result[] = new Attachment(
                    (string)$file->file_name,
                    $file->getUrl(),
                    (int)$file->size,
                    str_starts_with((string)$file->mime_type, 'image/') ? $file : null,
                    (string)$file->guid,
                    (string)$file->mime_type,
                );
            }
        }

        return $result;
    }

    private function author(?User $user): string
    {
        return $user === null ? Yii::t('SpaceScribeModule.base', 'Deleted user') : (string)$user->getDisplayName();
    }

    private function date($value): string
    {
        return $value === null ? '' : Yii::$app->formatter->asDatetime($value, 'medium');
    }

    /** With the time zone, for programs. */
    private function iso($value): ?string
    {
        return $value === null ? null : (new DateTimeImmutable((string)$value, new DateTimeZone(Yii::$app->timeZone)))->format(DATE_ATOM);
    }

    /** Short name of the class of a content, such as "poll". */
    private static function type(Content $content): string
    {
        $parts = explode('\\', (string)$content->object_model);

        return strtolower(end($parts));
    }
}
