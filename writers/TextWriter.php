<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use humhub\modules\spaceScribe\services\Header;
use humhub\modules\spaceScribe\services\Message;
use RuntimeException;

/**
 * Plain text, for reading everywhere: no marks, comments moved to the right.
 */
class TextWriter extends Writer
{
    private const INDENT = '    ';

    /** @var resource */
    private $file;
    private int $chapter = 0;

    public function open(string $path, Header $header, array $chapters = []): void
    {
        $this->file = fopen($path, 'wb') ?: throw new RuntimeException('Cannot write ' . $path);
        $lines = $this->title($header->title, $header);
        if ($chapters !== [] && $this->style->index) {
            array_push($lines, '', self::indexLabel(), '');
            foreach ($chapters as $i => $title) {
                $lines[] = ($i + 1) . '. ' . self::line($title);
            }
        }
        $this->put($lines);
    }

    public function chapter(Header $header): void
    {
        $this->put(['', '', ...$this->title(++$this->chapter . '. ' . $header->title, $header)]);
    }

    public function write(Message $message): void
    {
        $lines = ['', ...($this->style->separators ? [str_repeat('-', 72), ''] : []), self::line($message->author), self::details($message), $message->url, ''];
        if ($message->title !== '') {
            array_push($lines, self::line($message->title), '');
        }
        array_push($lines, ...$this->body($message));
        if ($message->comments !== []) {
            array_push($lines, self::commentsLabel() . ':', '');
        }
        $this->put($lines);
        $this->comments($message->comments, 1);
    }

    public function close(): void
    {
        fclose($this->file);
    }

    private function title(string $title, Header $header): array
    {
        $title = self::line($title);
        $lines = [$title, str_repeat('=', max(3, min(72, mb_strwidth($title)))), ''];
        if ($header->description !== '') {
            array_push($lines, ...(preg_split('/\R/u', $header->description) ?: []));
            $lines[] = '';
        }
        foreach ($header->facts as $label => $value) {
            $lines[] = $label . ': ' . $value;
        }

        return $lines;
    }

    private function put(array $lines): void
    {
        // Without control characters, which some editors take for a binary file.
        $text = preg_replace(['/[^\P{Cc}\n\t]/u', "/\n{4,}/"], ['', "\n\n\n"], mb_scrub(implode("\n", $lines)) . "\n") ?? '';
        if (fwrite($this->file, $text) !== strlen($text)) {
            throw new RuntimeException('The disk is full.');
        }
    }

    /** One after the other to the disk: there can be very many. */
    private function comments(iterable $comments, int $depth): void
    {
        foreach ($comments as $comment) {
            $own = [self::line($comment->author) . ' - ' . self::details($comment), ...$this->body($comment)];
            $this->put(self::indent($own, str_repeat(self::INDENT, min(8, $depth))));
            $this->comments($comment->comments, $depth + 1);
        }
    }

    private function body(Message $message): array
    {
        $lines = $this->blocks($message->blocks);
        foreach ($message->attachments as $attachment) {
            $lines[] = self::attachmentLabel() . ' ' . self::line($attachment->name) . ' (' . self::size($attachment->size) . ') ' . $attachment->url;
        }
        if ($message->attachments !== []) {
            $lines[] = '';
        }

        return $lines;
    }

    private function blocks(array $blocks): array
    {
        $lines = [];
        foreach ($blocks as $block) {
            switch ($block['type']) {
                case 'p':
                case 'h':
                    array_push($lines, ...explode("\n", self::runs($block['runs'])));
                    break;
                case 'code':
                    array_push($lines, ...self::indent(explode("\n", $block['text']), self::INDENT));
                    break;
                case 'hr':
                    $lines[] = '* * *';
                    break;
                case 'quote':
                    array_push($lines, ...self::indent(self::rtrim($this->blocks($block['blocks'])), '> '));
                    break;
                case 'list':
                    foreach ($block['items'] as $i => $item) {
                        $mark = $block['ordered'] ? ($block['start'] + $i) . '. ' : '- ';
                        $own = self::indent(self::rtrim($this->blocks($item)) ?: [''], str_repeat(' ', strlen($mark)));
                        $own[0] = $mark . ltrim($own[0]);
                        array_push($lines, ...$own);
                    }
                    break;
                case 'table':
                    foreach ($block['rows'] as $cells) {
                        $lines[] = implode(' | ', array_map(static fn($cell) => self::line(self::runs($cell['runs'])), $cells));
                    }
                    break;
                case 'image':
                    $lines[] = trim(self::imageLabel() . ' ' . self::line($block['alt']) . ' ' . $block['url']);
                    break;
            }
            $lines[] = '';
        }

        return $lines;
    }

    private static function runs(array $runs): string
    {
        $text = '';
        foreach ($runs as $i => $run) {
            $text .= $run['t'];
            // The address stands after the last piece of a link.
            if ($run['u'] !== '' && ($runs[$i + 1]['u'] ?? '') !== $run['u'] && $run['u'] !== $run['t']) {
                $text = rtrim($text) . ' (' . $run['u'] . ')';
            }
        }

        return $text;
    }

    private static function line(string $text): string
    {
        return trim(str_replace(["\r", "\n"], ['', ' '], $text));
    }

    private static function indent(array $lines, string $prefix): array
    {
        return array_map(static fn($line) => rtrim($prefix . $line), $lines);
    }

    private static function rtrim(array $lines): array
    {
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }
}
