<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\BulkForm;
use humhub\modules\spaceScribe\models\ExportForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\writers\Writer;
use humhub\modules\user\models\User;
use RuntimeException;
use Throwable;
use Yii;
use yii\helpers\FileHelper;
use yii\helpers\Url;
use ZipArchive;

/**
 * Writes a single space, or several in the order chosen: a ZIP with one file
 * each, or one document with a chapter each. Runs in the queue, as the user who asked
 * for it: it holds what that user can see, like every export.
 */
class BulkExporter
{
    /** Seconds between two signs of life. */
    private const BEAT = 5;

    private readonly BulkStore $store;
    private array $state;
    private BulkForm $form;
    private string $work;
    private float $end = 0;
    private int $lastBeat = 0;

    public function __construct(private readonly Module $module)
    {
        $this->store = new BulkStore($module);
    }

    public function run(string $token): void
    {
        $state = $this->store->find($token);
        if ($state === null || $state['status'] !== BulkStore::WAITING) {
            return;
        }
        $this->state = $state;
        $before = [Yii::$app->user->getIdentity(), Yii::$app->language, Yii::$app->formatter->locale, Yii::$app->formatter->timeZone, Yii::$app->formatter->defaultTimeZone];
        try {
            $this->store->update($this->state, ['status' => BulkStore::RUNNING]);
            $user = User::findOne(['id' => $state['userId']]);
            if ($user === null || (int)$user->status !== User::STATUS_ENABLED || ($state['space'] === null && !$user->isSystemAdmin())) {
                throw new RuntimeException('The user is not an administrator any more.');
            }
            Yii::$app->user->setIdentity($user);
            Yii::$app->i18n->setUserLocale($user);
            $state['space'] === null ? $this->write() : $this->writeSpace($this->space($state['space']));
        } catch (ExportCancelledException) {
            Exporter::remove($this->store->directory($token));
        } catch (Throwable $e) {
            if ($this->store->find($token) === null) {
                // Deleted while a file was being written: that is no failure.
                Exporter::remove($this->store->directory($token));

                return;
            }
            Exporter::log($e);
            $this->fail($token, Exporter::isTooLarge($e) ? 'large' : 'failed');
        } finally {
            Yii::$app->user->setIdentity($before[0]);
            Yii::$app->language = $before[1];
            Yii::$app->formatter->locale = $before[2];
            Yii::$app->formatter->timeZone = $before[3];
            Yii::$app->formatter->defaultTimeZone = $before[4];
        }
    }

    private function fail(string $token, string $error): void
    {
        foreach (glob($this->store->directory($token) . '/*') ?: [] as $path) {
            if (basename($path) !== 'state.json') {
                Exporter::remove($path);
            }
        }
        try {
            $this->store->update($this->state, ['status' => BulkStore::FAILED, 'error' => $error]);
        } catch (Throwable $e) {
            // The page finds out by itself that the job is silent.
            Yii::error($e, 'space-scribe');
        }
    }

    /** From the page of the space: the permission can be gone meanwhile. */
    private function writeSpace(Space $space): void
    {
        if (!$this->module->canExport($space)) {
            throw new RuntimeException('The user may not export the space any more.');
        }
        $form = new ExportForm($this->module, $space);
        $form->setAttributes($this->state['options'], false);
        $exporter = new Exporter($this->module, $form);
        $path = $exporter->run($this->store->directory($this->state['token']), fn() => $this->beat());
        $this->done(basename($path), $exporter->getFileName());
    }

    private function write(): void
    {
        $this->end = Exporter::end($this->module->bulkMaxSeconds);
        $this->form = new BulkForm($this->module);
        $this->form->setAttributes($this->state['options'], false);
        $directory = $this->store->directory($this->state['token']);
        $this->work = $directory . '/work';
        FileHelper::createDirectory($this->work, 0700);

        $zipped = $this->form->layout === BulkForm::LAYOUT_ZIP;
        $file = 'export.' . ($zipped ? 'zip' : $this->form->format);
        $zipped ? $this->writeZip($directory . '/' . $file) : $this->writeDocument($directory . '/' . $file);
        Exporter::remove($this->work);
        $this->done($file, Yii::t('SpaceScribeModule.base', 'spaces') . '-' . Exporter::stamp() . '.' . ($zipped ? 'zip' : $this->form->format));
    }

    private function done(string $file, string $name): void
    {
        clearstatcache();
        $size = filesize($this->store->directory($this->state['token']) . '/' . $file);
        if (!$size) {
            throw new RuntimeException('The file was not written.');
        }
        $this->store->update($this->state, [
            'status' => BulkStore::DONE,
            'file' => $file,
            'name' => $name,
            'size' => $size,
        ]);
    }

    private function writeZip(string $path): void
    {
        $total = count($this->state['spaces']);
        $files = [];
        foreach ($this->state['spaces'] as $i => $entry) {
            $images = $this->work . '/' . $i;
            FileHelper::createDirectory($images, 0700);
            $name = Exporter::numbered($i + 1, $total) . '-' . Exporter::slug($entry['name']) . '.' . $this->form->format;
            $target = $this->work . '/' . $i . '.' . $this->form->format;
            try {
                $space = $this->space($entry['id']);
                $writer = $this->writer($images);
                $writer->open($target, $this->header($space));
                $count = $this->messages($space, $writer);
                $writer->close();
                $files[$name] = $target;
                $this->finished($i, $count, null);
            } catch (ExportCancelledException $e) {
                throw $e;
            } catch (Throwable $e) {
                if (Exporter::isTooLarge($e) || $this->store->find($this->state['token']) === null) {
                    throw $e;
                }
                // The others are still worth having; the page and the index
                // tell which one is missing.
                Yii::error($e, 'space-scribe');
                $this->finished($i, 0, $e instanceof MissingSpaceException ? 'missing' : 'failed');
                Exporter::remove($target);
            }
            unset($writer);
            Exporter::remove($images);
        }
        if ($files === []) {
            throw new RuntimeException('None of the spaces could be exported.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot write ' . $path);
        }
        $zip->addFromString('index.txt', $this->index(array_keys($files)));
        foreach ($files as $name => $file) {
            $zip->addFile($file, $name);
            if (in_array($this->form->format, [Module::FORMAT_PDF, Module::FORMAT_DOCX], true)) {
                // Compressed already.
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot write ' . $path);
        }
    }

    private function writeDocument(string $path): void
    {
        // Only their names: there can be thousands.
        $names = Space::find()->select(['name', 'id'])->where(['id' => array_column($this->state['spaces'], 'id')])->indexBy('id')->column();
        $spaces = [];
        foreach ($this->state['spaces'] as $i => $entry) {
            if (isset($names[$entry['id']])) {
                $spaces[$i] = (string)$names[$entry['id']];
            } else {
                $this->finished($i, 0, 'missing', false);
            }
        }
        if ($spaces === []) {
            throw new RuntimeException('None of the spaces exists any more.');
        }
        $writer = $this->writer($this->work);
        $header = new Header(
            Yii::t('SpaceScribeModule.base', 'Conversations of {count, plural, =1{one space} other{# spaces}}', ['count' => count($spaces)]),
            Url::to(['/'], true),
            Yii::$app->language,
            Exporter::facts($this->form, null),
            '',
            ['export' => Exporter::exportData($this->form)],
        );
        $writer->open($path, $header, array_values($spaces));
        foreach ($spaces as $i => $name) {
            $id = $this->state['spaces'][$i]['id'];
            try {
                $space = $this->space($id);
            } catch (MissingSpaceException) {
                // Deleted just now: it is in the index already.
                $writer->chapter(new Header($name, '', Yii::$app->language, [Yii::t('SpaceScribeModule.base', 'Note') => self::problem('missing')], '', ['space' => ['id' => $id, 'name' => $name]]));
                $this->finished($i, 0, 'missing');
                continue;
            }
            $writer->chapter($this->header($space));
            $this->finished($i, $this->messages($space, $writer), null);
        }
        $writer->close();
    }

    private function messages(Space $space, Writer $writer): int
    {
        $count = 0;
        $check = function (): void {
            Exporter::checkResources($this->end, $this->work);
            $this->beat();
        };
        foreach ($this->form->readerFor($space)->messages($check) as $message) {
            $check();
            Exporter::writeMessage($writer, $message);
            $count++;
        }

        return $count;
    }

    private function header(Space $space): Header
    {
        $more = [];
        if (!$this->form->readerFor($space)->seesEverything()) {
            $more[Yii::t('SpaceScribeModule.base', 'Note')] = Yii::t('SpaceScribeModule.base', 'only the public content, because {name} is not a member of this space', ['name' => Yii::$app->user->getIdentity()->getDisplayName()]);
        }

        return Exporter::spaceHeader($this->module, $this->form, $space, $more);
    }

    private function writer(string $directory): Writer
    {
        return Exporter::writer($this->module, $this->form, $directory);
    }

    private function space(int $id): Space
    {
        return Space::findOne(['id' => $id]) ?? throw new MissingSpaceException('Space ' . $id . ' does not exist any more.');
    }

    private function finished(int $i, int $count, ?string $problem, bool $step = true): void
    {
        $this->state['spaces'][$i]['count'] = $count;
        $this->state['spaces'][$i]['problem'] = $problem;
        $this->state['current'] += $step ? 1 : 0;
        if (time() !== $this->lastBeat) {
            $this->store->update($this->state, []);
            $this->lastBeat = time();
        } else {
            // Not written for each of thousands of small spaces.
            $this->store->check($this->state['token']);
        }
    }

    private function beat(): void
    {
        if (time() - $this->lastBeat >= self::BEAT) {
            $this->store->update($this->state, []);
            $this->lastBeat = time();
        }
    }

    /** What the ZIP holds, and what is missing. */
    private function index(array $files): string
    {
        $lines = [];
        foreach ($this->state['spaces'] as $entry) {
            $lines[] = $entry['problem'] === null
                ? array_shift($files) . '  ' . $entry['name'] . ' (' . $entry['count'] . ')'
                : '-  ' . $entry['name'] . ': ' . self::problem($entry['problem']);
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    public static function problem(string $problem): string
    {
        return match ($problem) {
            'missing' => Yii::t('SpaceScribeModule.base', 'the space does not exist any more'),
            'large' => Yii::t('SpaceScribeModule.base', 'This export is too large for the server. Choose a shorter period, or leave out the images.'),
            'interrupted' => Yii::t('SpaceScribeModule.base', 'The export was interrupted. Check that the background jobs of HumHub are working, and start it again.'),
            default => Yii::t('SpaceScribeModule.base', 'The export failed. The administrators of the platform find the reason in the log.'),
        };
    }
}
