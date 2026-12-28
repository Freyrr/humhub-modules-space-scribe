<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\CommentReader;
use humhub\modules\spaceScribe\services\ConversationReader;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use spaceScribe\ScribeTestCase;

/**
 * Which content and comments are exported, and in which order.
 */
class ConversationReaderTest extends ScribeTestCase
{
    private function texts(array $messages): array
    {
        return array_map(static fn($message) => $message->blocks[0]['runs'][0]['t'], $messages);
    }

    private function read(array $values = []): array
    {
        return iterator_to_array($this->form($values)->reader()->messages(), false);
    }

    public function testOldestFirstWithCommentsAndAnswers()
    {
        $second = $this->post('Second', '2026-03-02 10:00:00');
        $this->post('First', '2026-03-01 10:00:00');
        $question = $this->comment($second, 'Question');
        $this->comment($second, 'Other');
        $this->comment($second, 'Answer', $question);

        $messages = $this->read();
        $this->assertSame(['First', 'Second'], $this->texts($messages));
        $this->assertSame(['Question', 'Other'], $this->texts($messages[1]->comments));
        $this->assertSame(['Answer'], $this->texts($messages[1]->comments[0]->comments));
        $this->assertSame([], $this->read(['comments' => 0])[1]->comments);
    }

    public function testMoreThanOneBatch()
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->post('Post ' . $i, date('Y-m-d H:i:s', strtotime('2026-01-01') + $i * 60));
        }
        $texts = $this->texts($this->read());
        $this->assertCount(120, $texts);
        $this->assertSame(['Post 1', 'Post 120'], [$texts[0], $texts[119]]);
    }

    public function testOnlyWhatTheSpaceShows()
    {
        $this->post('Published');
        $this->post('Archived', '2026-03-02 10:00:00', ['archived' => 1]);
        $this->post('Draft', '2026-03-02 10:00:00', ['state' => Content::STATE_DRAFT]);
        $this->post('Deleted', '2026-03-02 10:00:00', ['state' => Content::STATE_DELETED]);
        $this->post('Hidden', '2026-03-02 10:00:00', ['hidden' => 1]);

        $messages = $this->read();
        $this->assertSame(['Published', 'Archived'], $this->texts($messages));
        $this->assertSame(['archived'], $messages[1]->labels);
        $this->assertSame(2, $this->form()->reader()->count());
    }

    public function testPrivateContentOnlyForThoseWhoCanReadIt()
    {
        $this->post('Public', '2026-03-01 10:00:00', ['visibility' => Content::VISIBILITY_PUBLIC]);
        $this->post('Private', '2026-03-02 10:00:00', ['visibility' => Content::VISIBILITY_PRIVATE]);
        $this->assertSame(['Public', 'Private'], $this->texts($this->read()));

        // Not a member of space 2.
        $this->becomeUser('User3');
        $this->assertFalse($this->space()->isMember());
        $this->assertSame(['Public'], $this->texts($this->read()));
        $this->assertSame(1, $this->form()->reader()->count());
    }

    public function testThePeriodHoldsItsLastDay()
    {
        $this->post('Before', '2026-02-10 12:00:00');
        $this->post('Inside', '2026-03-10 12:00:00');
        $this->post('After', '2026-04-10 12:00:00');

        $this->assertSame(['Inside'], $this->texts($this->read(['from' => '2026-03-10', 'to' => '2026-03-10'])));
        $this->assertSame(['Inside', 'After'], $this->texts($this->read(['from' => '2026-03-01'])));
        $this->assertSame(['Before', 'Inside'], $this->texts($this->read(['to' => '2026-03-31'])));
    }

    public function testTheDaysAreTheOnesOfTheUser()
    {
        \Yii::$app->formatter->timeZone = 'Pacific/Auckland';
        // The morning of the 11th in Auckland.
        $moment = (new \DateTime('2026-03-11 08:00:00', new \DateTimeZone('Pacific/Auckland')))->setTimezone(new \DateTimeZone(\Yii::$app->timeZone));
        $this->post('Morning', $moment->format('Y-m-d H:i:s'));

        $this->assertCount(1, $this->read(['from' => '2026-03-11', 'to' => '2026-03-11']));
        $this->assertCount(0, $this->read(['from' => '2026-03-10', 'to' => '2026-03-10']));
    }

    public function testOtherSpacesAreLeftOut()
    {
        $this->post('Mine');
        $other = new \humhub\modules\post\models\Post(Space::findOne(['id' => 3]), ['message' => 'Elsewhere']);
        $other->save(false);
        $this->assertSame(['Mine'], $this->texts($this->read()));
    }

    public function testContentOfADisabledModuleIsMentioned()
    {
        $this->post('Lost', '2026-03-01 10:00:00', ['object_model' => 'app\Missing']);
        $messages = $this->read();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('cannot be read', $messages[0]->blocks[0]['runs'][0]['t']);
    }

    /** Author, text and answers of all comments. */
    private function tree(iterable $comments): array
    {
        $tree = [];
        foreach ($comments as $comment) {
            $tree[] = [$comment->blocks[0]['runs'][0]['t'], $this->tree($comment->comments)];
        }

        return $tree;
    }

    /** The parts are an inner matter: whatever their size, the result is the same. */
    public function testThePartsChangeNothing()
    {
        // The same moments, no moment, and a damaged one.
        $dates = ['2026-03-02 10:00:00', '2026-03-01 10:00:00', '2026-03-02 10:00:00', '2026-03-02 10:00:00', null, '2026-03-03 10:00:00', '2026-03-01 10:00:00'];
        foreach ($dates as $i => $date) {
            $post = $this->post('Post ' . $i);
            Content::updateAll(['created_at' => $date], ['id' => $post->content->id]);
        }
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $comment = $this->comment($post, 'No ' . $i);
            // Answers of answers, too.
            $parent = $i % 4 === 0 ? null : $ids[intdiv($i, 2)];
            Comment::updateAll(['parent_comment_id' => $parent, 'created_at' => $i % 7 === 0 ? null : '2026-03-0' . (1 + $i % 3) . ' 10:00:00'], ['id' => $comment->id]);
            $ids[] = $comment->id;
        }
        // Its own answer.
        Comment::updateAll(['parent_comment_id' => $ids[0]], ['id' => $ids[0]]);

        $read = fn() => array_map(fn($message) => [$message->blocks[0]['runs'][0]['t'], $this->tree($message->comments)], $this->read());
        $page = ConversationReader::$page;
        $comments = ConversationReader::$comments;
        $expected = $read();
        $this->assertSame(['Post 4', 'Post 1', 'Post 6', 'Post 0', 'Post 2', 'Post 3', 'Post 5'], array_column($expected, 0));
        $this->assertSame(25, substr_count(json_encode($expected), 'No '));
        try {
            foreach ([[1, 0], [2, 3], [3, 8], [7, 1000], [5000, 0]] as [ConversationReader::$page, ConversationReader::$comments]) {
                $this->assertSame($expected, $read(), ConversationReader::$page . ' ' . ConversationReader::$comments);
            }
        } finally {
            ConversationReader::$page = $page;
            ConversationReader::$comments = $comments;
        }
    }

    public function testContentAddedMeanwhileIsLeftOut()
    {
        $this->post('First', '2026-03-01 10:00:00');
        $this->post('Second', '2026-03-02 10:00:00');
        $page = ConversationReader::$page;
        ConversationReader::$page = 1;
        try {
            $texts = [];
            foreach ($this->form()->reader()->messages() as $message) {
                $texts[] = $message->blocks[0]['runs'][0]['t'];
                $this->post('New', '2026-03-03 10:00:00');
            }
        } finally {
            ConversationReader::$page = $page;
        }
        $this->assertSame(['First', 'Second'], $texts);
    }

    public function testManyCommentsCanBeStopped()
    {
        $post = $this->post('Post');
        $this->comment($post, 'x', $this->comment($post, 'y'));
        $comments = ConversationReader::$comments;
        ConversationReader::$comments = 0;
        try {
            $calls = 0;
            foreach ($this->form()->reader()->messages(static function () use (&$calls): void {
                $calls++;
            }) as $message) {
                $calls = 0;
                $this->assertSame([['y', [['x', []]]]], $this->tree($message->comments));
            }
            $this->assertGreaterThan(1, $calls);
        } finally {
            ConversationReader::$comments = $comments;
        }
    }

    private function everyWay(callable $read): array
    {
        $before = [ConversationReader::$page, ConversationReader::$comments];
        $results = [];
        try {
            foreach ([[5000, 1000], [5000, 0], [2, 3], [1, 1], [7, 12]] as [ConversationReader::$page, ConversationReader::$comments]) {
                $results[] = $read();
            }
        } finally {
            [ConversationReader::$page, ConversationReader::$comments] = $before;
        }

        return $results;
    }

    private static function depth(array $tree): int
    {
        return $tree === [] ? 0 : 1 + max(array_map(static fn($node) => self::depth($node[1]), $tree));
    }

    private static function names(array $tree): array
    {
        return array_merge(...array_map(static fn($node) => [$node[0], ...self::names($node[1])], $tree), ...[[]]);
    }

    /** HumHub has one level of answers; its database can hold any number. */
    public function testAnswersOfAnyDepth()
    {
        $post = $this->post('Post');
        $parent = null;
        for ($i = 0; $i < 60; $i++) {
            $comment = $this->comment($post, 'No ' . $i);
            Comment::updateAll(['parent_comment_id' => $parent, 'created_at' => '2026-03-02 10:00:00'], ['id' => $comment->id]);
            if ($i % 5 === 3) {
                // A second answer to the same comment, with one of its own.
                $side = $this->comment($post, 'Side ' . $i);
                Comment::updateAll(['parent_comment_id' => $parent, 'created_at' => '2026-03-02 10:00:00'], ['id' => $side->id]);
                $own = $this->comment($post, 'Own ' . $i);
                Comment::updateAll(['parent_comment_id' => $side->id, 'created_at' => '2026-03-02 10:00:00'], ['id' => $own->id]);
            }
            $parent = $comment->id;
        }
        $trees = $this->everyWay(fn() => $this->tree($this->read()[0]->comments));
        foreach ($trees as $i => $tree) {
            $this->assertSame($trees[0], $tree, 'way ' . $i);
        }
        $this->assertSame(CommentReader::MAX_DEPTH, self::depth($trees[0]));
        $names = self::names($trees[0]);
        $this->assertCount(84, $names);
        $this->assertCount(84, array_unique($names));
        // Every answer comes after the one it answers.
        $this->assertSame(array_map(static fn($i) => 'No ' . $i, range(0, 59)), array_values(preg_grep('/^No/', $names)));
        $this->assertSame(1, array_search('Own 58', $names, true) - array_search('Side 58', $names, true));
    }

    /** Comments that answer each other: none may be lost, or read for ever. */
    public function testCirclesOfAnswers()
    {
        $post = $this->post('Post');
        $ids = [];
        foreach (range(0, 9) as $i) {
            $ids[$i] = $this->comment($post, 'No ' . $i)->id;
        }
        // 1 > 2 > 3 > 1 with 4 below 2; 5 > 6 > 5; 7 answers itself, with 8 below; 9 below 0.
        foreach ([1 => 3, 2 => 1, 3 => 2, 4 => 2, 5 => 6, 6 => 5, 7 => 7, 8 => 7, 9 => 0] as $i => $parent) {
            Comment::updateAll(['parent_comment_id' => $ids[$parent]], ['id' => $ids[$i]]);
        }
        $expected = [
            ['No 0', [['No 9', []]]],
            ['No 1', [['No 2', [['No 3', []], ['No 4', []]]]]],
            ['No 5', [['No 6', []]]],
            ['No 7', [['No 8', []]]],
        ];
        foreach ($this->everyWay(fn() => $this->tree($this->read()[0]->comments)) as $i => $tree) {
            $this->assertSame($expected, $tree, 'way ' . $i);
        }
        $this->assertSame([], CommentReader::circles([2 => 1, 3 => 2, 5 => 9]));
        // One long chain, which ends in a circle of its older half.
        $chain = [1 => 10000];
        for ($i = 2; $i <= 20000; $i++) {
            $chain[$i] = $i - 1;
        }
        $this->assertSame([1], CommentReader::circles($chain));
        $this->assertSame([1], CommentReader::circles([9 => 3, 3 => 2, 2 => 1, 1 => 3, 8 => 9]));
        foreach (Module::FORMATS as $format) {
            $this->assertNotSame('', $this->export(['format' => $format]));
        }
    }
}
