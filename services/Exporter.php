<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\BaseExportForm;
use humhub\modules\spaceScribe\models\ExportForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\writers\DocxWriter;
use humhub\modules\spaceScribe\writers\JsonWriter;
use humhub\modules\spaceScribe\writers\MarkdownWriter;
use humhub\modules\spaceScribe\writers\PdfWriter;
use humhub\modules\spaceScribe\writers\TextWriter;
use humhub\modules\spaceScribe\writers\Writer;
use humhub\modules\spaceScribe\writers\XmlWriter;
use RuntimeException;
use Throwable;
use Yii;
use yii\helpers\FileHelper;
use yii\helpers\Inflector;

/**
 * Writes the conversation of a space to a file.
 */
class Exporter
{
    public const DIRECTORY = '@runtime/space-scribe';

    /** Memory kept free, to stop with a message and not with a fatal error. */
    public static int $spareMemory = 12582912;
    /** Disk left to HumHub. */
    private const SPARE_DISK = 104857600;

    private const MIME_TYPES = [
        Module::FORMAT_PDF => 'application/pdf',
        Module::FORMAT_DOCX => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        Module::FORMAT_MD => 'text/markdown; charset=UTF-8',
        Module::FORMAT_TXT => 'text/plain; charset=UTF-8',
        Module::FORMAT_JSON => 'application/json',
        Module::FORMAT_XML => 'application/xml',
    ];

    public function __construct(private readonly Module $module, private readonly ExportForm $form)
    {
    }

    /**
     * @return string the path of the finished file, alone in a directory that
     *   only the user of the web server can read; the caller calls discard()
     */
    public function run(): string
    {
        $end = self::end($this->module->maxSeconds);
        $root = Yii::getAlias(self::DIRECTORY);
        self::removeLeftovers();
        $directory = $root . '/' . Yii::$app->security->generateRandomString(20);
        FileHelper::createDirectory($directory, 0700);
        $path = $directory . '/export.' . $this->form->format;
        $work = $directory . '/work';
        try {
            FileHelper::createDirectory($work, 0700);
            $writer = self::writer($this->module, $this->form, $work);
            $writer->open($path, $this->header());
            $check = static fn() => self::checkResources($end, $directory);
            foreach ($this->form->reader()->messages($check) as $message) {
                $check();
                self::writeMessage($writer, $message);
            }
            $writer->close();
            if (!is_file($path)) {
                throw new RuntimeException('The file was not written.');
            }
        } catch (Throwable $e) {
            unset($writer);
            self::remove($directory);
            throw $e;
        }
        self::remove($work);

        return $path;
    }

    /** Removes what run() returned, with its directory. */
    public static function discard(string $path): void
    {
        self::remove(dirname($path));
    }

    /**
     * Gives the export its time, counted from now, and tells when it is over.
     * PHP itself would end it with a fatal error, which nobody can handle: the
     * export has to stop before that, also where the limit cannot be changed.
     */
    public static function end(int $seconds): float
    {
        $seconds = max(1, $seconds);
        if (!function_exists('set_time_limit') || !@set_time_limit($seconds + 60)) {
            $limit = (int)ini_get('max_execution_time');
            if ($limit > 0) {
                $seconds = min($seconds, max(1, (int)($limit * 0.8)));
            }
        }

        return microtime(true) + $seconds;
    }

    /**
     * Whether PHP can take so many bytes more. Its limit counts the memory it
     * has reserved, also what is free in there. When little is left it is
     * asked to give that back, as it does by itself before it fails: so only
     * what really cannot be used again counts.
     */
    public static function hasMemory(int $bytes): bool
    {
        $limit = ini_parse_quantity((string)ini_get('memory_limit'));
        if ($limit <= 0 || $limit - memory_get_usage(true) >= $bytes) {
            return true;
        }
        gc_collect_cycles();
        gc_mem_caches();

        return $limit - memory_get_usage(true) >= $bytes;
    }

    /**
     * Between two messages, and between two groups of comments.
     *
     * @throws ExportTooLargeException
     */
    public static function checkResources(?float $end = null, ?string $directory = null): void
    {
        if ($end !== null && microtime(true) > $end) {
            throw new ExportTooLargeException('The export takes longer than allowed.');
        }
        if (!self::hasMemory(self::$spareMemory)) {
            throw new ExportTooLargeException('The export needs more memory than PHP may use.');
        }
        // A full disk would stop HumHub too, not only the export.
        $free = $directory !== null && function_exists('disk_free_space') ? @disk_free_space($directory) : false;
        if ($free !== false && $free < self::SPARE_DISK) {
            throw new ExportTooLargeException('The disk is nearly full.');
        }
    }

    /** Whether the server had too little time, memory or disk. */
    public static function isTooLarge(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof ExportTooLargeException) {
                return true;
            }
        }

        return false;
    }

    /** A limit that was reached is no error of the module. */
    public static function log(Throwable $e): void
    {
        if (self::isTooLarge($e)) {
            Yii::warning('Export stopped: ' . $e->getMessage(), 'space-scribe');
        } else {
            Yii::error($e, 'space-scribe');
        }
    }

    /** Writes a message; an error tells which one it was. */
    public static function writeMessage(Writer $writer, Message $message): void
    {
        try {
            $writer->write($message);
        } catch (Throwable $e) {
            throw new RuntimeException('Cannot write ' . $message->url . ': ' . $e->getMessage(), 0, $e);
        }
    }

    public function getFileName(): string
    {
        return self::slug($this->form->space->name) . '-' . self::stamp() . '.' . $this->form->format;
    }

    /** For the names of the files: with the seconds, no download has the name of another. */
    public static function stamp(): string
    {
        return Yii::$app->formatter->asDatetime(time(), 'php:Y-m-d_H-i-s');
    }

    /** A name for a file. */
    public static function slug(string $name): string
    {
        $slug = trim(mb_substr(Inflector::slug($name), 0, 80), '-');

        return $slug === '' ? 'space' : $slug;
    }

    /** 01, 02, ... as long as the last number: files are sorted by name. */
    public static function numbered(int $number, int $total): string
    {
        return str_pad((string)$number, max(2, strlen((string)$total)), '0', STR_PAD_LEFT);
    }

    public function getMimeType(): string
    {
        return self::MIME_TYPES[$this->form->format];
    }

    public static function writer(Module $module, BaseExportForm $form, string $directory): Writer
    {
        $images = new ImageStore($module, $directory, $form->withImages());
        $style = DocumentStyle::fromModule($module);

        return match ($form->format) {
            Module::FORMAT_PDF => new PdfWriter($images, $style),
            Module::FORMAT_DOCX => new DocxWriter($images, $style, $directory),
            Module::FORMAT_MD => new MarkdownWriter($images, $style),
            Module::FORMAT_TXT => new TextWriter($images, $style),
            Module::FORMAT_JSON => new JsonWriter($images, $style),
            Module::FORMAT_XML => new XmlWriter($images, $style),
        };
    }

    private function header(): Header
    {
        return self::spaceHeader($this->module, $this->form, $this->form->space);
    }

    /** @param array<string, string> $more facts */
    public static function spaceHeader(Module $module, BaseExportForm $form, Space $space, array $more = []): Header
    {
        $reader = $form->readerFor($space);
        $url = $space->createUrl(null, [], true);
        $description = trim((string)$space->description);

        return new Header(
            (string)$space->name,
            $url,
            Yii::$app->language,
            self::facts($form, $reader) + $more,
            DocumentStyle::setting($module, 'description') ? $description : '',
            [
                'export' => self::exportData($form),
                'space' => [
                    'id' => (int)$space->id,
                    'guid' => $space->guid,
                    'name' => (string)$space->name,
                    'description' => $description,
                    'url' => $url,
                    'publicContentOnly' => !$reader->seesEverything(),
                    'contentCount' => $reader->count(),
                ],
            ],
        );
    }

    /** What a file is, for programs. */
    public static function exportData(BaseExportForm $form): array
    {
        $user = Yii::$app->user->getIdentity();

        return [
            'generator' => 'Space Scribe for HumHub',
            'formatVersion' => 1,
            'exported' => gmdate(DATE_ATOM),
            'exportedBy' => $user->getDisplayName(),
            'exportedById' => $user->guid,
            'timeZone' => Yii::$app->formatter->timeZone,
            'from' => $form->from ?: null,
            'to' => $form->to ?: null,
            'withComments' => (bool)$form->comments,
        ];
    }

    /**
     * What the first lines of an export tell.
     *
     * @return array<string, string> label => value
     */
    public static function facts(BaseExportForm $form, ?ConversationReader $reader): array
    {
        $formatter = Yii::$app->formatter;
        $period = [];
        if (!empty($form->from)) {
            $period[] = Yii::t('SpaceScribeModule.base', 'from {date}', ['date' => self::day($form->from)]);
        }
        if (!empty($form->to)) {
            $period[] = Yii::t('SpaceScribeModule.base', 'to {date}', ['date' => self::day($form->to)]);
        }
        $facts = [
            Yii::t('SpaceScribeModule.base', 'Period') => $period === [] ? Yii::t('SpaceScribeModule.base', 'the whole conversation') : implode(' ', $period),
        ];
        if ($reader !== null) {
            $facts[Yii::t('SpaceScribeModule.base', 'Content')] = (string)$reader->count();
        }

        return $facts + [
            Yii::t('SpaceScribeModule.base', 'Comments') => $form->comments
                ? Yii::t('SpaceScribeModule.base', 'included') : Yii::t('SpaceScribeModule.base', 'not included'),
            Yii::t('SpaceScribeModule.base', 'Exported') => Yii::t('SpaceScribeModule.base', '{date} by {name}', [
                'date' => $formatter->asDatetime(time(), 'medium'),
                'name' => Yii::$app->user->getIdentity()->getDisplayName(),
            ]),
            Yii::t('SpaceScribeModule.base', 'Time zone') => $formatter->timeZone,
        ];
    }

    /** A day has no time zone: it must not be moved to the one of the user. */
    private static function day(string $day): string
    {
        $formatter = clone Yii::$app->formatter;
        $formatter->timeZone = $formatter->defaultTimeZone = 'UTC';

        return $formatter->asDate($day, 'medium');
    }

    /**
     * Files of exports that PHP or the server ended half way: they hold the
     * conversation, and must not stay.
     */
    public static function removeLeftovers(): void
    {
        $root = Yii::getAlias(self::DIRECTORY);
        foreach (glob($root . '/*') ?: [] as $old) {
            if ((int)@filemtime($old) < time() - 86400) {
                self::remove($old);
            }
        }
    }

    /** A file that cannot be removed now is removed by a later export. */
    public static function remove(string $path): void
    {
        try {
            if (is_dir($path)) {
                FileHelper::removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        } catch (Throwable $e) {
            Yii::warning('Cannot remove ' . $path . ': ' . $e->getMessage(), 'space-scribe');
        }
    }
}
