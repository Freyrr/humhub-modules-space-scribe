<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe;

use humhub\components\ActiveRecord;
use humhub\modules\comment\models\Comment;
use humhub\modules\content\models\Content;
use humhub\modules\file\models\File;
use humhub\modules\file\models\FileContent;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\ExportForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\DocumentStyle;
use humhub\modules\spaceScribe\services\Exporter;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;
use yii\helpers\FileHelper;

/**
 * Base of the unit tests: the module enabled in space 2, whose only content
 * is the one each test writes.
 */
abstract class ScribeTestCase extends HumHubDbTestCase
{
    protected function _before()
    {
        parent::_before();
        $this->space()->moduleManager->enable('space-scribe');
        Content::updateAll(['state' => Content::STATE_DELETED], ['contentcontainer_id' => $this->space()->contentcontainer_id]);
        // The administrator of space 2 in the fixtures.
        $this->becomeUser('User1');
    }

    protected function _after()
    {
        foreach (['formats', 'maxEntries', 'includeImages', ...array_keys(DocumentStyle::DEFAULTS)] as $name) {
            $this->module()->settings->delete($name);
        }
        Yii::$app->db->createCommand()->delete('contentcontainer_module', ['module_id' => 'space-scribe'])->execute();
        Yii::$app->runtimeCache->flush();
        parent::_after();
    }

    protected function module(): Module
    {
        return Yii::$app->getModule('space-scribe');
    }

    protected function space(int $id = 2): Space
    {
        return Space::findOne(['id' => $id]);
    }

    protected function post(string $message, string $date = '2026-03-01 10:00:00', array $content = []): Post
    {
        $post = new Post($this->space(), ['message' => $message]);
        $this->assertTrue($post->save());
        Content::updateAll(['created_at' => $date, 'updated_at' => $date] + $content, ['id' => $post->content->id]);

        return $post;
    }

    protected function comment(Post $post, string $message, ?Comment $parent = null): Comment
    {
        $comment = new Comment(['message' => $message, 'content_id' => $post->content->id, 'parent_comment_id' => $parent?->id]);
        $this->assertTrue($comment->save());

        return $comment;
    }

    protected function attach(ActiveRecord $record, string $name, string $type, string $data, bool $inStream = true): File
    {
        $file = new FileContent(['file_name' => $name, 'mime_type' => $type, 'newFileContent' => $data, 'show_in_stream' => $inStream ? 1 : 0]);
        $this->assertTrue($file->save());
        $record->fileManager->attach($file);

        return File::findOne(['id' => $file->id]);
    }

    protected function png(int $width = 60, int $height = 40): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 40, 40));
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    protected function form(array $values = []): ExportForm
    {
        $form = new ExportForm($this->module(), $this->space());
        $form->setAttributes($values);

        return $form;
    }

    /** @return string the path of the file, alone in a directory of its own */
    protected function write(ExportForm $form): string
    {
        $directory = sys_get_temp_dir() . '/scribe-' . uniqid('', true);
        FileHelper::createDirectory($directory, 0700);

        return (new Exporter($this->module(), $form))->run($directory, static fn() => null);
    }

    /** @return string the bytes of the exported file */
    protected function export(array $values): string
    {
        $form = $this->form($values);
        $this->assertTrue($form->validate(), json_encode($form->getErrors()));
        $path = $this->write($form);
        $data = file_get_contents($path);
        // Nothing is left of what it took to write it.
        $this->assertSame([$path], glob(dirname($path) . '/*'));
        Exporter::remove(dirname($path));

        return $data;
    }

    /**
     * Where a file to look at is left. In the container, not in the module:
     * several runs can share the folder of the module.
     */
    protected static function sample(string $name): string
    {
        $directory = sys_get_temp_dir() . '/space-scribe-samples';
        @mkdir($directory);

        return $directory . '/' . $name;
    }
}
