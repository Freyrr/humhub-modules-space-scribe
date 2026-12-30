<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use humhub\modules\spaceScribe\services\MissingSpaceException;
use humhub\commands\CronController;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\Events;
use humhub\modules\spaceScribe\jobs\BulkExportJob;
use humhub\modules\spaceScribe\models\BulkForm;
use humhub\modules\spaceScribe\models\SpaceList;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\ExportCancelledException;
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\user\models\User;
use spaceScribe\ScribeTestCase;
use Yii;
use yii\base\Event;
use yii\helpers\FileHelper;
use yii\log\Logger;
use ZipArchive;

/**
 * Several spaces in one export.
 */
class BulkTest extends ScribeTestCase
{
    protected function _before()
    {
        parent::_before();
        Content::updateAll(['state' => Content::STATE_DELETED]);
        FileHelper::removeDirectory(Yii::getAlias($this->module()->bulkDirectory));
        $this->becomeUser('Admin');
        foreach ([1, 2, 3] as $id) {
            $this->postIn($id, 'Text of ' . $id, Content::VISIBILITY_PUBLIC);
        }
    }

    protected function _after()
    {
        FileHelper::removeDirectory(Yii::getAlias($this->module()->bulkDirectory));
        parent::_after();
    }

    private function postIn(int $space, string $message, int $visibility): void
    {
        $post = new Post(Space::findOne(['id' => $space]), $visibility, ['message' => $message]);
        $this->assertTrue($post->save(), json_encode($post->getErrors()));
        // By somebody else: the author can always read it.
        Content::updateAll(['created_by' => 2, 'visibility' => $visibility], ['id' => $post->content->id]);
    }

    private function store(): BulkStore
    {
        return new BulkStore($this->module());
    }

    private function create(array $values): array
    {
        $form = new BulkForm($this->module());
        $form->setAttributes($values);
        $this->assertTrue($form->validate(), json_encode($form->getErrors()));

        return $this->store()->create((int)Yii::$app->user->id, $form->options(), $form->entries());
    }

    /** Runs the job as the queue does: with nobody signed in. */
    private function finish(array $state): array
    {
        $user = Yii::$app->user->getIdentity();
        Yii::$app->user->setIdentity(null);
        (new BulkExportJob(['token' => $state['token']]))->run();
        $this->assertNull(Yii::$app->user->getIdentity());
        Yii::$app->user->setIdentity($user);

        return $this->store()->find($state['token']);
    }

    private function data(array $state): string
    {
        $this->assertSame(BulkStore::DONE, $state['status'], (string)$state['error']);

        return file_get_contents($this->store()->directory($state['token']) . '/' . $state['file']);
    }

    private function zip(array $state): ZipArchive
    {
        $this->data($state);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->store()->directory($state['token']) . '/' . $state['file']));

        return $zip;
    }

    public function testOneFileForEachSpaceInTheOrderChosen()
    {
        foreach (Module::FORMATS as $format) {
            $state = $this->finish($this->create(['spaces' => ['3', '1', '2'], 'format' => $format]));
            $zip = $this->zip($state);
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = $zip->getNameIndex($i);
            }
            $this->assertSame(['index.txt', '01-space-3.' . $format, '02-space-1.' . $format, '03-space-2.' . $format], $names);
            $this->assertStringContainsString("02-space-1.$format  Space 1 (1)\r\n", $zip->getFromName('index.txt'));
            if ($format === Module::FORMAT_MD) {
                $this->assertStringContainsString('Text of 1', $zip->getFromName('02-space-1.md'));
                $this->assertStringNotContainsString('Text of 2', $zip->getFromName('02-space-1.md'));
            }
            $zip->close();
            // Only the state and the result are left.
            $this->assertCount(2, glob($this->store()->directory($state['token']) . '/*'));
        }
    }

    public function testOneDocument()
    {
        $text = $this->data($this->finish($this->create(['spaces' => [2, 3], 'format' => 'md', 'layout' => 'document'])));
        $this->assertStringContainsString("1. [Space 2](#space-1)\n2. [Space 3](#space-2)\n", $text);
        $this->assertLessThan(strpos($text, 'Text of 3'), strpos($text, 'Text of 2'));
        $this->assertStringContainsString('<a id="space-2"></a>', $text);

        $pdf = $this->data($this->finish($this->create(['spaces' => [2, 3, 1], 'format' => 'pdf', 'layout' => 'document'])));
        $this->assertStringContainsString('/Type/Outlines', $pdf);
        // Title, index and one page for each space.
        $this->assertStringContainsString('/Count 5/Kids[', $pdf);
        $this->assertStringNotContainsString('[0 0 R', $pdf);
        $this->assertStringNotContainsString(' 0 0 R', $pdf);

        $state = $this->finish($this->create(['spaces' => [2, 3], 'format' => 'docx', 'layout' => 'document']));
        $zip = $this->zip($state);
        $xml = $zip->getFromName('word/document.xml');
        $this->assertSame(1, substr_count($xml, 'w:anchor="space_2"'));
        $this->assertSame(1, substr_count($xml, 'w:name="space_2"'));
        $zip->close();
        copy($this->store()->directory($state['token']) . '/' . $state['file'], self::sample('bulk.docx'));
        file_put_contents(self::sample('bulk.pdf'), $pdf);
    }

    public function testEveryFormatHoldsSeveralSpaces()
    {
        $values = ['spaces' => [2, 3], 'layout' => 'document'];
        $json = json_decode($this->data($this->finish($this->create($values + ['format' => 'json']))), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['Space 2', 'Space 3'], array_column($json['spaces'], 'name'));
        $this->assertTrue($json['spaces'][0]['publicContentOnly']);
        $xml = simplexml_load_string($this->data($this->finish($this->create($values + ['format' => 'xml']))));
        $this->assertSame('Space 3', (string)$xml->spaces->space[1]->name);
        $this->assertStringContainsString("Index\n\n1. Space 2\n2. Space 3\n", $this->data($this->finish($this->create($values + ['format' => 'txt']))));
    }

    public function testDocumentsWithoutIndexAndPageBreaks()
    {
        $settings = $this->module()->settings;
        // Pages: title and index, one for each of the two spaces.
        foreach ([[1, 1, 0, 4], [0, 1, 0, 3], [1, 0, 0, 3], [0, 0, 0, 1], [1, 1, 1, 4], [0, 1, 1, 3], [0, 0, 1, 2]] as [$index, $break, $cover, $pages]) {
            $settings->set('index', $index);
            $settings->set('chapterBreak', $break);
            $settings->set('cover', $cover);
            $pdf = $this->data($this->finish($this->create(['spaces' => [2, 3], 'format' => 'pdf', 'layout' => 'document'])));
            $this->assertStringContainsString('/Count ' . $pages . '/Kids[', $pdf, "$index $break $cover");
            $docx = $this->zip($this->finish($this->create(['spaces' => [2, 3], 'format' => 'docx', 'layout' => 'document'])));
            $this->assertSame($index === 1, str_contains($docx->getFromName('word/document.xml'), 'w:anchor='));
            $this->assertSame($break === 1, str_contains($docx->getFromName('word/styles.xml'), 'pageBreakBefore'));
            $docx->close();
            $text = $this->data($this->finish($this->create(['spaces' => [2, 3], 'format' => 'md', 'layout' => 'document'])));
            $this->assertSame($index === 1, str_contains($text, '](#space-1)'));
        }
    }

    public function testAnIndexOfSeveralPages()
    {
        $ids = [];
        for ($i = 0; $i < 70; $i++) {
            $space = new Space(['name' => str_repeat('Long name ', $i % 9) . $i, 'visibility' => Space::VISIBILITY_ALL, 'join_policy' => Space::JOIN_POLICY_FREE]);
            $this->assertTrue($space->save(false));
            $ids[] = $space->id;
        }
        $pdf = $this->data($this->finish($this->create(['spaces' => $ids, 'format' => 'pdf', 'layout' => 'document'])));
        $this->assertStringContainsString('/Count 73/Kids[', $pdf);
        file_put_contents(self::sample('index.pdf'), $pdf);
    }

    public function testOnlyWhatTheUserCanSee()
    {
        // The administrator of the platform is not a member of space 2.
        $this->assertFalse($this->space()->isMember());
        $this->postIn(2, 'Private of 2', Content::VISIBILITY_PRIVATE);
        $text = $this->data($this->finish($this->create(['spaces' => [2], 'format' => 'md', 'layout' => 'document'])));
        $this->assertStringContainsString('Text of 2', $text);
        $this->assertStringNotContainsString('Private of 2', $text);
        $this->assertStringContainsString('only the public content', $text);
    }

    public function testADeletedSpaceDoesNotStopTheOthers()
    {
        $state = $this->create(['spaces' => [1, 2], 'format' => 'md']);
        $state['spaces'][0]['id'] = 999999;
        $this->store()->update($state, []);
        $state = $this->finish($state);
        $zip = $this->zip($state);
        $this->assertSame('missing', $state['spaces'][0]['problem']);
        $this->assertStringContainsString('does not exist any more', $zip->getFromName('index.txt'));
        $this->assertNotFalse($zip->getFromName('02-space-2.md'));
        $zip->close();

        $state = $this->create(['spaces' => [1, 2], 'format' => 'pdf', 'layout' => 'document']);
        $state['spaces'][0]['id'] = 999999;
        $this->store()->update($state, []);
        $this->data($this->finish($state));

        $state = $this->create(['spaces' => [1], 'format' => 'pdf', 'layout' => 'document']);
        $state['spaces'][0]['id'] = 999999;
        $this->store()->update($state, []);
        $this->assertSame(BulkStore::FAILED, $this->finish($state)['status']);
    }

    public function testFailuresAreToldAndLeaveNoFiles()
    {
        // Out of time.
        $this->module()->bulkMaxSeconds = 1;
        $state = $this->create(['spaces' => [1, 2, 3], 'format' => 'md']);
        for ($i = 0; $i < 60; $i++) {
            $this->postIn(1, 'More ' . $i, Content::VISIBILITY_PUBLIC);
        }
        $slow = static function () {
            usleep(60000);
        };
        Event::on(Content::class, Content::EVENT_AFTER_FIND, $slow);
        try {
            $state = $this->finish($state);
        } finally {
            Event::off(Content::class, Content::EVENT_AFTER_FIND, $slow);
            $this->module()->bulkMaxSeconds = 3300;
        }
        $this->assertSame([BulkStore::FAILED, 'large'], [$state['status'], $state['error']]);
        $this->assertCount(1, glob($this->store()->directory($state['token']) . '/*'));

        // The user is not an administrator any more.
        $state = $this->create(['spaces' => [1], 'format' => 'md']);
        $state['userId'] = 2;
        $this->store()->update($state, []);
        $this->assertSame(BulkStore::FAILED, $this->finish($state)['status']);

        // Unknown or broken exports.
        (new BulkExportJob(['token' => '../../x']))->run();
        (new BulkExportJob(['token' => null]))->run();
        file_put_contents($this->store()->directory($state['token']) . '/state.json', '{"token":');
        (new BulkExportJob(['token' => $state['token']]))->run();
        $this->assertNull($this->store()->find($state['token']));
    }

    public function testDeletingStopsTheJob()
    {
        $state = $this->create(['spaces' => [1], 'format' => 'md']);
        $this->store()->delete($state['token']);
        (new BulkExportJob(['token' => $state['token']]))->run();
        $this->assertDirectoryDoesNotExist($this->store()->directory($state['token']));
        $this->expectException(ExportCancelledException::class);
        $this->store()->update($state, []);
    }

    /** "Cancel" while a file is being written is no error for the log. */
    public function testDeletingWhileItIsWritten()
    {
        foreach (BulkForm::layoutOptions() as $layout => $label) {
            foreach (['md', 'docx'] as $format) {
                $state = $this->create(['spaces' => [1, 2], 'format' => $format, 'layout' => $layout]);
                $delete = fn() => $this->store()->delete($state['token']);
                Event::on(Content::class, Content::EVENT_AFTER_FIND, $delete);
                $before = count(Yii::getLogger()->messages);
                try {
                    (new BulkExportJob(['token' => $state['token']]))->run();
                } finally {
                    Event::off(Content::class, Content::EVENT_AFTER_FIND, $delete);
                }
                $this->assertDirectoryDoesNotExist($this->store()->directory($state['token']));
                $errors = array_filter(array_slice(Yii::getLogger()->messages, $before), static fn($message) => $message[1] === Logger::LEVEL_ERROR);
                $this->assertSame([], array_column($errors, 0), $layout . ' ' . $format);
            }
        }
    }

    public function testAJobIsRunOnce()
    {
        $state = $this->finish($this->create(['spaces' => [1], 'format' => 'md']));
        $this->assertSame($state, $this->finish($state));
    }

    public function testSilentJobsAndOldExports()
    {
        $new = $this->create(['spaces' => [1], 'format' => 'md']);
        $dead = $this->create(['spaces' => [1], 'format' => 'md']);
        $path = $this->store()->directory($dead['token']) . '/state.json';
        file_put_contents($path, json_encode(['status' => BulkStore::RUNNING, 'updatedAt' => time() - 4000] + $dead));
        $this->assertSame('interrupted', $this->store()->find($dead['token'])['error']);
        Events::onCronDailyRun(new Event(['sender' => new CronController('cron', Yii::$app)]));
        $this->assertCount(2, $this->store()->findAll(1));

        file_put_contents($path, json_encode(['status' => BulkStore::DONE, 'updatedAt' => time() - 8 * 86400] + $dead));
        Events::onCronDailyRun(new Event());
        $this->assertSame([$new['token']], array_column($this->store()->findAll(1), 'token'));
        $this->assertSame([], $this->store()->findAll(2));
    }

    public function testChoice()
    {
        foreach ([[], 'x', ['x'], [['1']], ['0'], ['999999'], ["1' OR 1"]] as $spaces) {
            $form = new BulkForm($this->module());
            $form->setAttributes(['spaces' => $spaces]);
            $this->assertFalse($form->validate(), json_encode($spaces));
        }
        $form = new BulkForm($this->module());
        $form->setAttributes(['spaces' => ['3', '1', '3', '999999'], 'layout' => 'x']);
        $this->assertFalse($form->validate());
        $form->layout = BulkForm::LAYOUT_DOCUMENT;
        $this->assertTrue($form->validate());
        $this->assertSame([3, 1], $form->spaces);
        $this->assertNotNull(User::findOne(['id' => 1]));
    }

    public function testTheListOfSpaces()
    {
        $all = SpaceList::find('', 0, null);
        $this->assertFalse($all['more']);
        $names = Space::find()->select('name')->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->column();
        $this->assertSame($names, array_column($all['rows'], 'name'));

        $pages = [];
        for ($offset = 0; $offset < 100; $offset += 2) {
            $page = SpaceList::find('', $offset, 2);
            array_push($pages, ...$page['rows']);
            if (!$page['more']) {
                break;
            }
        }
        $this->assertSame($all['rows'], $pages);
        $this->assertSame([3], array_column(SpaceList::find(' SPACE 3 ')['rows'], 'id'));
        $this->assertSame([], SpaceList::find('%')['rows']);
        $this->assertSame([3, 1], array_column(SpaceList::ofIds([3, 99, 1]), 'id'));

        // The same answer as the export itself gives.
        $form = new BulkForm($this->module());
        foreach (['Admin', 'User1', 'User2'] as $name) {
            $this->becomeUser($name);
            foreach (SpaceList::find('', 0, null)['rows'] as $row) {
                $this->assertSame(!$form->readerFor(Space::findOne(['id' => $row['id']]))->seesEverything(), $row['publicOnly'], $name . ' ' . $row['id']);
            }
        }
    }

    /** PHP takes only the first 1000 fields of a form, without telling. */
    public function testThePageSendsOneField()
    {
        foreach (['3,1' => [3, 1], '1' => [1], '3,x,,1,3,-1' => [3, 1]] as $sent => $expected) {
            $form = new BulkForm($this->module());
            $form->setAttributes(['spaces' => (string)$sent]);
            $this->assertTrue($form->validate(), $sent);
            $this->assertSame($expected, $form->spaces);
        }
        $form->setAttributes(['spaces' => '']);
        $this->assertFalse($form->validate());
    }

    /** More spaces than the page can show: it sends what was searched. */
    public function testAllThatWereFound()
    {
        Space::updateAll(['name' => 'Else'], ['id' => 2]);
        $byName = Space::find()->select('id')->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->column();
        $byName = array_map('intval', $byName);
        $like = array_map('intval', Space::find()->select('id')->where(['like', 'name', 'space'])->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->column());
        $this->assertGreaterThan(count($like), count($byName));
        $cases = [
            [['spaces' => '', 'all' => '[""]'], $byName],
            [['spaces' => '3', 'all' => '[""]', 'except' => '1,x'], [3, ...array_values(array_diff($byName, [3, 1]))]],
            [['spaces' => '', 'all' => '["space 3"," SPACE "]'], $like],
            [['spaces' => '3,1', 'all' => '["no such name"]'], [3, 1]],
            [['spaces' => '3', 'all' => '{"x":["y"]}'], [3]],
            [['spaces' => '3', 'all' => 'no json', 'except' => ['x' => ['y']]], [3]],
        ];
        foreach ($cases as [$values, $expected]) {
            $form = new BulkForm($this->module());
            $form->setAttributes($values);
            $this->assertTrue($form->validate(), json_encode($values));
            $this->assertSame($expected, $form->spaces, json_encode($values));
            $this->assertCount(count($expected), $form->entries());
        }
        $form->setAttributes(['spaces' => '', 'all' => '["%"]']);
        $this->assertFalse($form->validate());

        $rows = array_column(SpaceList::find('', 0, null, ['space 3'])['rows'], 'all', 'id');
        $this->assertSame([3], array_keys(array_filter($rows)));
        $this->assertNotContains(false, array_column(SpaceList::find('', 0, null, ['x', ''])['rows'], 'all'));
    }

    /** Between the index and its chapter. */
    public function testASpaceDeletedWhileTheDocumentIsWritten()
    {
        foreach (Module::FORMATS as $format) {
            $state = $this->create(['spaces' => [1, 3, 2], 'format' => $format, 'layout' => BulkForm::LAYOUT_DOCUMENT]);
            $guid = Space::findOne(['id' => 3])->guid;
            $gone = static function ($event) {
                if ((int)$event->sender->id === 3) {
                    throw new MissingSpaceException('Deleted');
                }
            };
            Event::on(Space::class, Space::EVENT_AFTER_FIND, $gone);
            try {
                $state = $this->finish($state);
            } finally {
                Event::off(Space::class, Space::EVENT_AFTER_FIND, $gone);
            }
            $this->assertSame([null, 'missing', null], array_column($state['spaces'], 'problem'), $format);
            $this->assertGreaterThan(100, strlen($this->data($state)));
            $this->assertNotEmpty($guid);
        }
    }

    public function testTheAddressForTheLinks()
    {
        // The tests of HumHub fix the setting in the configuration.
        $params = Yii::$app->params;
        $host = Yii::$app->request->hostInfo;
        try {
            // Base URL, address of the page, fine?
            foreach ([['https://example.org/humhub', 'https://example.org', true], ['http://localhost', 'https://example.org', false], ['http://127.0.0.1:8080', 'https://example.org', false],
                ['http://localhost:8091', 'http://localhost:8091', true], ['', 'http://localhost', false], ['', 'https://example.org', false], ['nonsense', 'https://example.org', false]] as [$url, $page, $fine]) {
                Yii::$app->params['fixed-settings']['base']['baseUrl'] = $url;
                Yii::$app->request->hostInfo = $page;
                $this->assertSame($fine, BulkStore::knowsAddress(), $url . ' ' . $page);
            }
        } finally {
            Yii::$app->params = $params;
            Yii::$app->request->hostInfo = $host;
        }
    }

    /** At once, not after some days; those of the others stay. */
    public function testTheExportsGoWithTheirUser()
    {
        $delete = [
            // The user stays in the database without their data.
            'soft' => static fn(User $user) => $user->softDelete(),
            'hard' => static fn(User $user) => $user->delete(),
        ];
        foreach ($delete as $how => $run) {
            $user = new User(['username' => 'scribe' . $how, 'email' => $how . '@example.com', 'status' => User::STATUS_ENABLED]);
            $this->assertTrue($user->save(), json_encode($user->getErrors()));
            $kept = $this->create(['spaces' => [1], 'format' => 'md']);
            $options = $kept['options'];
            $done = $this->store()->create((int)$user->id, $options, $kept['spaces']);
            $this->store()->update($done, ['status' => BulkStore::DONE]);
            $running = $this->store()->create((int)$user->id, $options, $kept['spaces']);
            $this->store()->update($running, ['status' => BulkStore::RUNNING]);
            $this->assertCount(2, $this->store()->findAll((int)$user->id));

            $run($user);
            $this->assertSame([], $this->store()->findAll((int)$user->id), $how);
            $this->assertDirectoryDoesNotExist($this->store()->directory($done['token']));
            $this->assertNotNull($this->store()->find($kept['token']));
            // The job of the other one notices it.
            try {
                $stopped = false;
                $this->store()->update($running, []);
            } catch (ExportCancelledException) {
                $stopped = true;
            }
            $this->assertTrue($stopped);
        }
    }

    /** From the page of a space, for who may export it there. */
    public function testASingleSpaceInTheQueue()
    {
        $space = Space::findOne(['id' => 2]);
        $space->moduleManager->enable('space-scribe');
        $user = User::findOne(['id' => 2]);
        $options = ['format' => 'md', 'from' => null, 'to' => null, 'comments' => 1, 'images' => 0];
        $entries = [['id' => 2, 'name' => $space->name, 'count' => 0, 'problem' => null]];
        $create = fn() => $this->store()->create((int)$user->id, $options, $entries, 2);

        $state = $this->finish($create());
        $this->assertSame(BulkStore::DONE, $state['status'], json_encode($state));
        $this->assertStringContainsString('Text of 2', $this->data($state));
        $this->assertStringNotContainsString('Text of 1', $this->data($state));
        $this->assertMatchesRegularExpression('/^space-2-\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d\.md$/', $state['name']);

        // Deleted after a day, those of several spaces after a week.
        $path = $this->store()->directory($state['token']) . '/state.json';
        $this->assertSame($state['updatedAt'] + 2 * 86400, $this->store()->deletedAt($state));
        file_put_contents($path, json_encode(['updatedAt' => time() - 90000] + $state));
        $several = $this->create(['spaces' => [1], 'format' => 'md']);
        file_put_contents($this->store()->directory($several['token']) . '/state.json', json_encode(['updatedAt' => time() - 90000, 'status' => BulkStore::DONE] + $several));
        $this->store()->cleanUp();
        $this->assertNull($this->store()->find($state['token']));
        $this->assertNotNull($this->store()->find($several['token']));

        // The permission is asked again when the job runs.
        $state = $create();
        $space->moduleManager->disable('space-scribe');
        Yii::$app->runtimeCache->flush();
        $this->assertSame(BulkStore::FAILED, $this->finish($state)['status']);
        // Loaded again: in HumHub 1.19.0 the object still believes it is enabled.
        $this->assertTrue(Space::findOne(['id' => 2])->moduleManager->enable('space-scribe'));
        Yii::$app->runtimeCache->flush();

        // Too large, with nothing left but the state.
        $spare = Exporter::$spareMemory;
        try {
            Exporter::$spareMemory = PHP_INT_MAX;
            $state = $this->finish($create());
        } finally {
            Exporter::$spareMemory = $spare;
        }
        $this->assertSame([BulkStore::FAILED, 'large'], [$state['status'], $state['error']]);
        $this->assertCount(1, glob($this->store()->directory($state['token']) . '/*'));
    }

    /** States of version 1.0.0 do not know single spaces. */
    public function testStatesOfTheFirstVersion()
    {
        $state = $this->create(['spaces' => [1], 'format' => 'md']);
        unset($state['space']);
        file_put_contents($this->store()->directory($state['token']) . '/state.json', json_encode($state));
        $this->assertNull($this->store()->find($state['token'])['space']);
        $this->assertSame(BulkStore::DONE, $this->finish($state)['status']);
    }

    public function testOneExportAtATimeForEachUser()
    {
        $start = fn(int $user, ?int $space) => $this->store()->start($user, ['format' => 'md', 'layout' => 'zip'], [['id' => 1, 'name' => 'x', 'count' => 0, 'problem' => null]], $space);
        foreach ([null, 1] as $space) {
            // The tests can run a job at once: it is put back to the queue.
            $waiting = function () use ($start, $space): void {
                $this->assertTrue($start(1, $space));
                foreach ($this->store()->findAll(1) as $state) {
                    $this->store()->update($state, ['status' => BulkStore::WAITING]);
                }
            };
            $waiting();
            $this->assertFalse($start(1, $space));
            $this->assertTrue($start(2, $space));
        }
        $this->store()->deleteAll(1);
        $this->assertTrue($start(1, 1));
        $this->assertTrue($start(1, null));
    }
}
