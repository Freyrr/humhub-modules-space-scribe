<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use yii\helpers\FileHelper;
use humhub\modules\spaceScribe\services\RichTextParser;
use humhub\modules\spaceScribe\services\BulkStore;
use DOMDocument;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainerPermission;
use humhub\modules\space\widgets\Menu;
use humhub\modules\spaceScribe\Events;
use humhub\modules\spaceScribe\jobs\BulkExportJob;
use humhub\modules\spaceScribe\models\BulkForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\permissions\ExportConversation;
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\spaceScribe\services\RightToLeft;
use humhub\modules\spaceScribe\services\ExportTooLargeException;
use spaceScribe\BrokenContent;
use spaceScribe\ScribeTestCase;
use Yii;
use yii\base\Event;
use yii\db\Query;
use ZipArchive;

/**
 * What must never reach HumHub as an error: content other modules cannot
 * read, strange texts, a full or read-only disk, too little time or memory.
 */
class RobustnessTest extends ScribeTestCase
{
    protected function _after()
    {
        BrokenContent::$viewFails = false;
        $root = Yii::getAlias(Exporter::DIRECTORY);
        if (is_file($root)) {
            unlink($root);
        }
        parent::_after();
    }

    public function testAContentThatFailsCostsOnlyItsText()
    {
        $this->post('First', '2026-03-01 10:00:00');
        $this->post('Lost', '2026-03-02 10:00:00', ['object_model' => BrokenContent::class]);
        $this->post('Last', '2026-03-03 10:00:00');

        $text = $this->export(['format' => Module::FORMAT_MD]);
        $this->assertStringContainsString('First', $text);
        $this->assertStringContainsString('This content cannot be read because of an error', $text);
        $this->assertStringContainsString('Last', $text);
        $this->assertStringStartsWith('%PDF', $this->export(['format' => Module::FORMAT_PDF]));
        $this->assertStringStartsWith('PK', $this->export(['format' => Module::FORMAT_DOCX]));
    }

    public function testNothingIsShownWhenTheAccessCannotBeChecked()
    {
        $this->post('First', '2026-03-01 10:00:00');
        $this->post('Secret', '2026-03-02 10:00:00', ['object_model' => BrokenContent::class]);
        BrokenContent::$viewFails = true;

        $this->assertCount(1, iterator_to_array($this->form()->reader()->messages(), false));
    }

    public function testAnAnswerWithoutItsCommentStandsAlone()
    {
        $post = $this->post('Post');
        $comment = $this->comment($post, 'Comment');
        $answer = $this->comment($post, 'Answer', $comment);
        $elsewhere = $this->comment($this->post('Other', '2026-03-02 10:00:00'), 'Elsewhere');
        $id = $answer->id;
        Yii::$app->db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        foreach ([99999999, $id, $elsewhere->id] as $parent) {
            Comment::updateAll(['parent_comment_id' => $parent], ['id' => $id]);
            $text = $this->export(['format' => Module::FORMAT_MD]);
            $this->assertStringContainsString("\n> Answer\n", $text);
        }
        Comment::updateAll(['parent_comment_id' => null], ['id' => $id]);
        Yii::$app->db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
    }

    public function testManyCommentsAreReadInParts()
    {
        $columns = null;
        for ($i = 0; $i < 3; $i++) {
            $post = $this->post('Post ' . $i, '2026-03-0' . ($i + 1) . ' 10:00:00');
            $row = (new Query())->from('comment')->where(['id' => $this->comment($post, 'x')->id])->one();
            unset($row['id']);
            $rows = [];
            for ($n = 0; $n < 700; $n++) {
                $rows[] = array_values(['message' => 'No ' . $n] + $row);
            }
            $columns = array_keys(['message' => ''] + $row);
            Yii::$app->db->createCommand()->batchInsert('comment', $columns, $rows)->execute();
        }
        $counts = array_map(static fn($message) => count(is_array($message->comments) ? $message->comments : iterator_to_array($message->comments, false)), iterator_to_array($this->form()->reader()->messages(), false));
        $this->assertSame([701, 701, 701], $counts);
    }

    public function testAnExportOutOfTimeOrMemoryIsStopped()
    {
        Exporter::checkResources(microtime(true) + 10);
        try {
            Exporter::checkResources(microtime(true) - 1);
            $this->fail('Not stopped');
        } catch (ExportTooLargeException) {
        }

        $this->post('Post');
        $this->assertNotSame('-1', ini_get('memory_limit'));
        $spare = Exporter::$spareMemory;
        // As if nearly all the memory was in use.
        Exporter::$spareMemory = PHP_INT_MAX;
        try {
            $stopped = false;
            (new Exporter($this->module(), $this->form(['format' => Module::FORMAT_MD])))->run();
        } catch (ExportTooLargeException) {
            $stopped = true;
        } finally {
            Exporter::$spareMemory = $spare;
        }
        $this->assertTrue($stopped);
        $this->assertSame([], glob(Yii::getAlias(Exporter::DIRECTORY) . '/*'));
    }

    /** With real memory: what PHP has reserved counts, what it can use again does not. */
    public function testTheMemoryPhpReallyHas()
    {
        $limit = ini_get('memory_limit');
        $spare = 12 * 1048576;
        $kept = [];
        try {
            ini_set('memory_limit', '-1');
            $this->assertTrue(Exporter::hasMemory(PHP_INT_MAX));

            // 60 MB in small pieces, all given back.
            for ($i = 0; $i < 20000; $i++) {
                $kept[] = str_repeat('x', 3000);
            }
            $reserved = memory_get_usage(true);
            $kept = [];
            ini_set('memory_limit', (string)($reserved + 1048576));
            $this->assertTrue(Exporter::hasMemory($spare));
            ini_set('memory_limit', '-1');

            // Again, but one of a hundred stays: hardly anything is in use,
            // and still nothing large fits in the gaps.
            for ($i = 0; $i < 20000; $i++) {
                $kept[] = str_repeat('x', 3000);
            }
            for ($i = 0; $i < 20000; $i++) {
                if ($i % 100 !== 0) {
                    unset($kept[$i]);
                }
            }
            gc_mem_caches();
            $max = memory_get_usage(true) + 4 * 1048576;
            ini_set('memory_limit', (string)$max);
            $this->assertGreaterThan($spare, $max - memory_get_usage());
            $this->assertFalse(Exporter::hasMemory($spare));
            $this->assertTrue(Exporter::hasMemory(2 * 1048576));
        } finally {
            $kept = [];
            ini_set('memory_limit', $limit);
        }
    }

    public function testFilesOfInterruptedExportsAreRemoved()
    {
        $this->post('Post');
        $root = Yii::getAlias(Exporter::DIRECTORY);
        @mkdir($root . '/old', 0700, true);
        touch($root . '/old/document.xml');
        touch($root . '/old', time() - 90000);
        touch($root . '/old.pdf', time() - 90000);
        touch($root . '/running.pdf');
        Events::onCronDailyRun(new Event());
        $this->assertSame([$root . '/running.pdf'], glob($root . '/*'));
        touch($root . '/running.pdf', time() - 90000);
        // export() checks that the directory is empty afterwards.
        $this->export(['format' => Module::FORMAT_MD]);
    }

    /**
     * Other users of the server must not read an export, not even while it is
     * written, also where the folders around it are open to everybody.
     */
    public function testNobodyElseOnTheServerReadsAnExport()
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows has no such permissions.');
        }
        $post = $this->post('Words', '2026-03-01 10:00:00', ['visibility' => Content::VISIBILITY_PUBLIC]);
        $this->attach($post, 'a.png', 'image/png', $this->png());
        $module = $this->module();
        $single = Yii::getAlias(Exporter::DIRECTORY);
        $bulk = Yii::getAlias($module->bulkDirectory);
        $umask = umask(0);
        $seen = 0;
        $check = function () use ($single, $bulk, &$seen): void {
            clearstatcache();
            foreach ([$single, $bulk] as $root) {
                foreach (glob($root . '/*') ?: [] as $path) {
                    $this->assertDirectoryExists($path);
                    $this->assertSame('0700', substr(sprintf('%o', fileperms($path)), -4), $path);
                    $seen += count(glob($path . '/*'));
                }
            }
        };
        try {
            foreach ([$single, $bulk] as $root) {
                FileHelper::removeDirectory($root);
                mkdir($root);
                chmod($root, 0777);
            }
            Event::on(Content::class, Content::EVENT_AFTER_FIND, $check);
            foreach (Module::FORMATS as $format) {
                $seen = 0;
                $path = (new Exporter($module, $this->form(['format' => $format])))->run();
                $this->assertGreaterThan(0, $seen, $format);
                $check();
                $this->assertFileExists($path);
                // Only the file is left of what it took to write it.
                $this->assertSame([$path], glob(dirname($path) . '/*'), $format);
                Exporter::discard($path);
                $this->assertSame([], glob($single . '/*'), $format);
            }
            // Only system administrators export several spaces.
            $this->becomeUser('Admin');
            $store = new BulkStore($module);
            foreach ([BulkForm::LAYOUT_ZIP, BulkForm::LAYOUT_DOCUMENT] as $layout) {
                $form = new BulkForm($module);
                $form->setAttributes(['format' => Module::FORMAT_DOCX, 'layout' => $layout, 'spaces' => [$this->space()->id], 'comments' => 1, 'images' => 1], false);
                $state = $store->create((int)Yii::$app->user->id, $form->options(), $form->entries());
                $seen = 0;
                (new BulkExportJob(['token' => $state['token']]))->run();
                $this->assertSame(BulkStore::DONE, $store->find($state['token'])['status'], json_encode($store->find($state['token'])));
                $this->assertGreaterThan(0, $seen);
                $check();
                $store->delete($state['token']);
            }
        } finally {
            Event::off(Content::class, Content::EVENT_AFTER_FIND, $check);
            umask($umask);
            FileHelper::removeDirectory($single);
            FileHelper::removeDirectory($bulk);
        }
    }

    public function testDatesNoDatabaseKnows()
    {
        $this->post('Post');
        foreach (['0000-00-00', '0001-01-01', '9999-12-31', '2026-02-31', 'yesterday', "' OR 1=1", str_repeat('9', 300)] as $date) {
            foreach (['from', 'to'] as $name) {
                $form = $this->form([$name => $date]);
                $this->assertFalse($form->validate(), $date);
                $this->assertSame(1, $form->reader()->count());
            }
        }
        $form = $this->form(['from' => ['x'], 'to' => ['x' => ['y']], 'format' => ['pdf'], 'comments' => ['1'], 'images' => [[]]]);
        $this->assertFalse($form->validate());
    }

    public function testTheMenuSurvivesAnyFailure()
    {
        Events::onSpaceMenuInit(new Event());
        Events::onSpaceMenuInit(new Event(['sender' => $this]));
        $menu = (new \ReflectionClass(Menu::class))->newInstanceWithoutConstructor();
        // Not initialised: reading the space of this menu can fail.
        Events::onSpaceMenuInit(new Event(['sender' => $menu]));
        $this->assertTrue(true);
    }

    /**
     * Texts put together at random, always the same ones: every format has to
     * write them, with a well formed result.
     */
    public function testStrangeTexts()
    {
        mt_srand(20261228);
        $parts = ['**', '*', '_', '~~', '`', '```', "\n", "\n\n", '# ', '> ', '- ', '1. ', '99999999999. ', '| a | b |', "\n| --- | --- |\n", '|', '[a](', '![x](', ')', 'https://example.org/?a=1&b=(2)', '<b>', '</div>', '<!--', ']]>', '<![CDATA[', '&amp;', '&#0;', '&#x1F600;', '\\', "\t", '%', "'", '"', '\u0000', 'è', '漢字', 'عربي', ':smile:', ':x:', "\u{200D}", "\u{FEFF}", "\u{FFFF}", "\u{E000}", 'word ', str_repeat('w', 200), '---', '***', '[](mention:x "/")', '[f](file-guid:00000000-0000-0000-0000-000000000000)', '![f](file-guid:x)', 'data:image/png;base64,AAAA', '{{', '$1', "\x01", "\x1F"];
        for ($i = 0; $i < 120; $i++) {
            $text = '';
            for ($n = mt_rand(1, 40); $n > 0; $n--) {
                $text .= $parts[mt_rand(0, count($parts) - 1)];
            }
            $this->post('x' . $text, date('Y-m-d H:i:s', 1772359200 + $i));
        }
        $markdown = $this->export(['format' => Module::FORMAT_MD]);
        $this->assertTrue(mb_check_encoding($markdown, 'UTF-8'));
        $this->assertSame(0, substr_count($markdown, 'because of an error'));
        $this->assertSame(120, substr_count($markdown, "\n## "));

        $pdf = $this->export(['format' => Module::FORMAT_PDF]);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        file_put_contents(self::sample('strange.pdf'), $pdf);

        $this->assertTrue(mb_check_encoding($this->export(['format' => Module::FORMAT_TXT]), 'UTF-8'));
        $json = json_decode($this->export(['format' => Module::FORMAT_JSON]), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(120, $json['spaces'][0]['content']);
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML($this->export(['format' => Module::FORMAT_XML])));
        $this->assertSame(120, $xml->getElementsByTagName('content')->length);

        $path = self::sample('strange.docx');
        file_put_contents($path, $this->export(['format' => Module::FORMAT_DOCX]));
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('/\.(xml|rels)$/', $zip->getNameIndex($i))) {
                $this->assertTrue((new DOMDocument())->loadXML($zip->getFromIndex($i), LIBXML_PARSEHUGE), $zip->getNameIndex($i));
            }
        }
        $zip->close();
    }

    public function testEveryLanguageWritesEveryMessage()
    {
        foreach (glob(dirname(__DIR__, 3) . '/messages/*/base.php') as $file) {
            $language = basename(dirname($file));
            foreach (require $file as $source => $translation) {
                if (str_starts_with($source, '{title}')) {
                    // Names the placeholders themselves.
                    $this->assertStringContainsString('{title}', $translation);
                    $this->assertStringContainsString('{site}', $translation);
                    $this->assertStringContainsString('{date}', $translation);
                    continue;
                }
                foreach ([0, 1, 5] as $count) {
                    $text = Yii::t('SpaceScribeModule.base', $source, ['count' => $count, 'max' => 9, 'date' => 'DATE', 'name' => 'NAME', 'size' => 'SIZE', 'done' => 1, 'total' => 2], $language);
                    $this->assertStringNotContainsString('{', $text, $language . ': ' . $translation);
                }
            }
        }
    }

    public function testTheSearchOfTextFromRightToLeftNeverStopsAnExport()
    {
        $this->post('שלום');
        $form = $this->form(['format' => Module::FORMAT_PDF]);
        $seconds = RightToLeft::$maxSeconds;
        try {
            RightToLeft::$maxSeconds = -1;
            $this->assertSame(['found' => false, 'spaces' => [], 'busy' => false], RightToLeft::check($form, [$this->space()]));
        } finally {
            RightToLeft::$maxSeconds = $seconds;
        }
        $this->assertTrue(RightToLeft::check($form, [$this->space()])['found']);
        $this->assertFalse(RightToLeft::in("\xD7"));
        $this->assertTrue(RightToLeft::in("\xFF שלום"));
    }

    public function testNoTablesAndNothingLeftBehind()
    {
        foreach (Yii::$app->db->schema->getTableNames('', true) as $table) {
            $this->assertStringNotContainsString('scribe', $table);
        }
        $module = $this->module();
        $module->settings->set('formats', 'md');
        $this->space()->getPermissionManager()->setGroupState('member', new ExportConversation(), 1);
        $this->assertNotNull(ContentContainerPermission::findOne(['module_id' => 'space-scribe']));
        @mkdir(Yii::getAlias(Exporter::DIRECTORY) . '/left', 0700, true);
        try {
            $module->disable();
            foreach (['setting', 'contentcontainer_setting', 'contentcontainer_module', 'contentcontainer_permission', 'module_enabled'] as $table) {
                $this->assertSame(0, (int)(new Query())->from($table)->where(['module_id' => 'space-scribe'])->count(), $table);
            }
            $this->assertDirectoryDoesNotExist(Yii::getAlias(Exporter::DIRECTORY));
        } finally {
            Yii::$app->moduleManager->flushCache();
            $module->enable();
        }
    }

    /** The writers need the memory for one part at a time, however long the texts are. */
    public function testLongCommentsAndTexts()
    {
        $post = $this->post('Post');
        $long = substr(str_repeat("Some **bold** words and a [link](https://example.org/x):\n- one *two*\n- three\n\n", 900), 0, 65000);
        $row = (new Query())->from('comment')->where(['id' => $this->comment($post, 'x')->id])->one();
        unset($row['id']);
        $row['message'] = $long;
        Yii::$app->db->createCommand()->batchInsert('comment', array_keys($row), array_fill(0, 40, array_values($row)))->execute();
        unset($row);
        foreach ([Module::FORMAT_JSON, Module::FORMAT_PDF] as $format) {
            gc_collect_cycles();
            gc_mem_caches();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $path = (new Exporter($this->module(), $this->form(['format' => $format])))->run();
            $this->assertGreaterThan(100000, filesize($path));
            Exporter::discard($path);
            // All together they take more than 300 MB.
            $this->assertLessThan(64 * 1048576, memory_get_peak_usage() - $before, $format);
        }
    }

    public function testATextLargerThanTheMemoryIsWrittenAsItIs()
    {
        $limit = ini_get('memory_limit');
        $text = "First **part**\n\n" . str_repeat('word ', 200000);
        try {
            ini_set('memory_limit', (string)(memory_get_usage(true) + 64 * 1048576));
            $blocks = (new RichTextParser())->parse($text);
        } finally {
            ini_set('memory_limit', $limit);
        }
        $this->assertSame(['First **part**', trim(str_repeat('word ', 200000))], array_map(static fn($block) => $block['runs'][0]['t'], $blocks));
    }

    /** A folder chosen by the administrators can hold other things. */
    public function testOnlyTheOwnFilesAreRemoved()
    {
        $module = $this->module();
        $before = $module->bulkDirectory;
        $module->bulkDirectory = $root = sys_get_temp_dir() . '/scribe-shared-' . uniqid();
        $hash = $root . '/' . md5('somebody else');
        $own = $root . '/' . str_repeat('a', 32);
        try {
            mkdir($hash, 0700, true);
            mkdir($own . '/work', 0700, true);
            foreach ([$root . '/notes.txt', $hash . '/photo.jpg', $own . '/export.zip'] as $file) {
                file_put_contents($file, 'x');
            }
            foreach ([$root . '/notes.txt', $hash, $own] as $path) {
                touch($path, time() - 30 * 86400);
            }
            (new BulkStore($module))->cleanUp();
            $this->assertDirectoryDoesNotExist($own);
            mkdir($own . '/work', 0700, true);
            (new BulkStore($module))->removeAll();
            $this->assertDirectoryDoesNotExist($own);
            $this->assertFileExists($root . '/notes.txt');
            $this->assertFileExists($hash . '/photo.jpg');
        } finally {
            $module->bulkDirectory = $before;
            FileHelper::removeDirectory($root);
        }
    }

    /** Not only its title: also the attribute with its text. */
    public function testAContentWhoseTextFails()
    {
        $post = $this->post('Fails');
        $this->post('Works', '2026-03-02 10:00:00');
        Content::updateAll(['object_model' => BrokenContent::class], ['id' => $post->content->id]);
        BrokenContent::$textFails = true;
        try {
            foreach ([Module::FORMAT_JSON, Module::FORMAT_MD] as $format) {
                $text = $this->export(['format' => $format]);
                $this->assertStringContainsString('This content cannot be read because of an error.', $text);
                $this->assertStringContainsString('Works', $text);
            }
        } finally {
            BrokenContent::$textFails = false;
        }
    }
}
