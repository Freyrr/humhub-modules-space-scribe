<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use humhub\modules\spaceScribe\services\DocumentStyle;
use humhub\modules\spaceScribe\services\Header;
use humhub\modules\spaceScribe\services\ImageStore;
use humhub\modules\spaceScribe\services\Message;
use Yii;

/**
 * Writes a conversation in one format, message by message: an export never
 * holds the whole conversation in memory.
 */
abstract class Writer
{
    public function __construct(protected readonly ImageStore $images, protected readonly DocumentStyle $style)
    {
    }

    /**
     * @param string[] $chapters the titles of the spaces, when the document
     *   holds several: it gets an index, and chapter() starts each one
     */
    abstract public function open(string $path, Header $header, array $chapters = []): void;

    /** Starts the next space of a document that holds several. */
    abstract public function chapter(Header $header): void;

    abstract public function write(Message $message): void;

    abstract public function close(): void;

    /** The small text next to the author: date, type, state. */
    protected static function details(Message $message): string
    {
        return implode(' · ', array_filter([$message->date, ...$message->labels], static fn($text) => $text !== ''));
    }

    protected static function indexLabel(): string
    {
        return Yii::t('SpaceScribeModule.base', 'Index');
    }

    protected static function commentsLabel(): string
    {
        return Yii::t('SpaceScribeModule.base', 'Comments');
    }

    protected static function attachmentLabel(): string
    {
        return Yii::t('SpaceScribeModule.base', 'Attachment:');
    }

    protected static function imageLabel(): string
    {
        return Yii::t('SpaceScribeModule.base', 'Image:');
    }

    protected static function openLabel(): string
    {
        return Yii::t('SpaceScribeModule.base', 'Open in HumHub');
    }

    protected static function size(int $bytes): string
    {
        return Yii::$app->formatter->asShortSize($bytes, 1);
    }

    /**
     * A run of plain text, see RichTextParser.
     */
    protected static function run(string $text, string $url = '', bool $bold = false): array
    {
        return ['t' => $text, 'b' => $bold, 'i' => false, 's' => false, 'c' => false, 'u' => $url];
    }

    /** Without the control characters XML does not allow, not even escaped. */
    protected static function xml(string $text): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($text)) ?? '';

        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
