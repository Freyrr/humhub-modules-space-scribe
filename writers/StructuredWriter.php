<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use Generator;
use humhub\modules\file\models\File;
use humhub\modules\spaceScribe\services\Header;
use humhub\modules\spaceScribe\services\Message;
use RuntimeException;

/**
 * Formats for programs: JSON and XML hold the same data, documented in
 * docs/MANUAL.md. "formatVersion" grows when a change would break a program
 * that reads them.
 *
 * A File among the data stands for its bytes: they are written as Base64 one
 * image at a time, because those of one post can be more than the memory.
 */
abstract class StructuredWriter extends Writer
{
    /** Bytes encoded together: a multiple of 3, or there would be padding inside. */
    private const PART = 196608;

    /** @var resource */
    private $file;
    private bool $inSpace = false;

    public function open(string $path, Header $header, array $chapters = []): void
    {
        $this->file = fopen($path, 'wb') ?: throw new RuntimeException('Cannot write ' . $path);
        $this->begin($header->data['export'] + ['language' => $header->language]);
        if ($chapters === []) {
            $this->chapter($header);
        }
    }

    public function chapter(Header $header): void
    {
        if ($this->inSpace) {
            $this->endSpace();
        }
        $this->inSpace = true;
        $this->beginSpace($header->data['space']);
    }

    public function write(Message $message): void
    {
        $this->content($this->tree($message));
    }

    public function close(): void
    {
        if ($this->inSpace) {
            $this->endSpace();
        }
        $this->end();
        fclose($this->file);
    }

    abstract protected function begin(array $export): void;

    abstract protected function beginSpace(array $space): void;

    abstract protected function content(array $tree): void;

    abstract protected function endSpace(): void;

    abstract protected function end(): void;

    private function tree(Message $message): array
    {
        $data = $message->data;
        $files = [];
        foreach ($message->attachments as $attachment) {
            $files[] = array_filter([
                'id' => $attachment->guid,
                'name' => $attachment->name,
                'mimeType' => $attachment->mimeType,
                'size' => $attachment->size,
                'url' => $attachment->url,
                'inText' => false,
                'data' => $attachment->image,
            ], static fn($value) => $value !== null);
        }
        foreach (self::images($message->blocks) as $file) {
            $files[] = [
                'id' => $file->guid,
                'name' => (string)$file->file_name,
                'mimeType' => (string)$file->mime_type,
                'size' => (int)$file->size,
                'url' => $file->getUrl(),
                'inText' => true,
                'data' => $file,
            ];
        }
        $tree = array_diff_key($data, ['authorId' => 1, 'text' => 1]);
        $tree['author'] = ['id' => $data['authorId'] ?? null, 'name' => $message->author];
        $tree['url'] = $message->url;
        if ($message->title !== '') {
            $tree['title'] = $message->title;
        }
        // As HumHub stores it (Markdown), and for reading.
        $tree['text'] = $data['text'] ?? null;
        $tree['plainText'] = self::plain($message->blocks);
        $tree['files'] = $files;
        $tree['comments'] = $message->comments === [] ? [] : $this->trees($message->comments);

        return $tree;
    }

    /** Made while they are written: there can be very many. */
    private function trees(iterable $comments): Generator
    {
        foreach ($comments as $comment) {
            yield $this->tree($comment);
        }
    }

    /** @return File[] the stored images inside a text, each once */
    private static function images(array $blocks): array
    {
        $files = [];
        array_walk_recursive($blocks, static function ($value) use (&$files): void {
            if ($value instanceof File) {
                $files[$value->guid] = $value;
            }
        });

        return array_values($files);
    }

    private static function plain(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            $parts[] = match ($block['type']) {
                'p', 'h' => implode('', array_column($block['runs'], 't')),
                'code' => $block['text'],
                'quote' => self::plain($block['blocks']),
                'list' => implode("\n", array_map(self::plain(...), $block['items'])),
                'table' => implode("\n", array_map(static fn($cells) => implode("\t", array_map(static fn($cell) => implode('', array_column($cell['runs'], 't')), $cells)), $block['rows'])),
                'image' => $block['alt'],
                default => '',
            };
        }

        return implode("\n", array_filter($parts, static fn($part) => $part !== ''));
    }

    protected function put(string $data): void
    {
        if (fwrite($this->file, $data) !== strlen($data)) {
            throw new RuntimeException('The disk is full.');
        }
    }

    protected function base64(string $bytes): void
    {
        for ($i = 0, $length = strlen($bytes); $i < $length; $i += self::PART) {
            $this->put(base64_encode(substr($bytes, $i, self::PART)));
        }
    }
}
