<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use humhub\modules\spaceScribe\services\Header;
use humhub\modules\spaceScribe\services\Message;
use RuntimeException;

/**
 * GitHub flavoured Markdown. The headings of the messages are written in
 * bold, so that the outline of the file is the one of the conversation, and
 * comments are quotes, one level deeper for each answer.
 */
class MarkdownWriter extends Writer
{
    /** @var resource */
    private $file;
    private int $chapter = 0;

    public function open(string $path, Header $header, array $chapters = []): void
    {
        $this->file = fopen($path, 'wb') ?: throw new RuntimeException('Cannot write ' . $path);
        $lines = $this->title($header);
        if ($chapters !== [] && $this->style->index) {
            array_push($lines, '', '**' . self::escape(self::indexLabel()) . '**', '');
            foreach ($chapters as $i => $title) {
                $lines[] = ($i + 1) . '. [' . self::escape($title) . '](#space-' . ($i + 1) . ')';
            }
        }
        $this->put($lines);
    }

    public function chapter(Header $header): void
    {
        $this->put(['', '---', '', '<a id="space-' . ++$this->chapter . '"></a>', '', ...$this->title($header)]);
    }

    private function title(Header $header): array
    {
        $lines = ['# ' . self::link($header->title, $header->url), ''];
        if ($header->description !== '') {
            array_push($lines, ...array_map(self::escape(...), preg_split('/\R/u', $header->description) ?: []));
            $lines[] = '';
        }
        foreach ($header->facts as $label => $value) {
            $lines[] = '- **' . self::escape($label) . ':** ' . self::escape($value);
        }

        return $lines;
    }

    public function write(Message $message): void
    {
        $lines = ['', ...($this->style->separators ? ['---', ''] : []), '## ' . self::escape($message->author), '', self::link(self::details($message), $message->url), ''];
        if ($message->title !== '') {
            array_push($lines, '**' . self::escape($message->title) . '**', '');
        }
        array_push($lines, ...$this->body($message));
        if ($message->comments !== []) {
            $lines[] = '### ' . self::escape(self::commentsLabel());
        }
        $this->put($lines);
        $this->comments($message->comments, 1);
    }

    public function close(): void
    {
        fclose($this->file);
    }

    private function put(array $lines): void
    {
        // One empty line is enough between two blocks.
        $text = preg_replace("/^\n+/", "\n", implode("\n", $lines) . "\n");
        if (fwrite($this->file, $text) !== strlen($text)) {
            throw new RuntimeException('The disk is full.');
        }
    }

    /** One after the other to the disk: there can be very many. */
    private function comments(iterable $comments, int $depth): void
    {
        foreach ($comments as $comment) {
            $own = ['**' . self::escape($comment->author) . '** · ' . self::link(self::details($comment), $comment->url), '', ...$this->body($comment)];
            $this->put([rtrim(str_repeat('> ', $depth - 1)), ...self::indent(self::rtrim($own), str_repeat('> ', $depth))]);
            $this->comments($comment->comments, $depth + 1);
        }
    }

    private function body(Message $message): array
    {
        $lines = $this->blocks($message->blocks);
        foreach ($message->attachments as $attachment) {
            $lines[] = $attachment->image !== null
                ? '!' . self::link($attachment->name, $attachment->url)
                : self::escape(self::attachmentLabel()) . ' ' . self::link($attachment->name, $attachment->url) . ' (' . self::escape(self::size($attachment->size)) . ')';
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
                    array_push($lines, ...explode("\n", self::runs($block['runs'])));
                    break;
                case 'h':
                    $runs = array_map(static fn($run) => ['b' => true, 't' => str_replace("\n", ' ', $run['t'])] + $run, $block['runs']);
                    $lines[] = self::runs($runs);
                    break;
                case 'code':
                    // A fence longer than any in the text.
                    preg_match_all('/`+/', $block['text'], $ticks);
                    $fence = str_repeat('`', max(3, 1 + max([0, ...array_map('strlen', $ticks[0])])));
                    array_push($lines, $fence, ...explode("\n", $block['text']), ...[$fence]);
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
                    foreach ($block['rows'] as $i => $cells) {
                        $lines[] = '| ' . implode(' | ', array_map(static fn($cell) => str_replace(["\\\n", "\n", '|'], ['<br>', ' ', '\\|'], self::runs($cell['runs'])), $cells)) . ' |';
                        if ($i === 0) {
                            $lines[] = '|' . str_repeat(' --- |', count($cells));
                        }
                    }
                    break;
                case 'image':
                    $lines[] = $block['url'] === '' ? self::escape($block['alt']) : '!' . self::link($block['alt'], $block['url']);
                    break;
            }
            $lines[] = '';
        }

        return $lines;
    }

    private static function runs(array $runs): string
    {
        $result = '';
        foreach ($runs as $run) {
            // The marks must touch the text: spaces go outside of them.
            preg_match('/^(\s*)(.*?)(\s*)$/su', $run['t'], $parts);
            [, $before, $text, $after] = $parts + ['', '', $run['t'], ''];
            if ($text !== '') {
                if ($run['c']) {
                    preg_match_all('/`+/', $text, $ticks);
                    $fence = str_repeat('`', 1 + max([0, ...array_map('strlen', $ticks[0])]));
                    $pad = str_starts_with($text, '`') || str_ends_with($text, '`') ? ' ' : '';
                    $text = $fence . $pad . $text . $pad . $fence;
                } else {
                    $text = $run['u'] === $text ? $text : self::escape($text);
                }
                $text = $run['u'] === $run['t'] ? '<' . $text . '>' : ($run['u'] !== '' ? '[' . $text . '](' . self::address($run['u']) . ')' : $text);
                $mark = ($run['b'] ? '**' : '') . ($run['i'] ? '*' : '') . ($run['s'] ? '~~' : '');
                $text = $mark . $text . strrev($mark);
            }
            $result .= $before . $text . $after;
        }
        $lines = explode("\n", $result);
        foreach ($lines as &$line) {
            // Characters that would start a list, a heading or a quote.
            $line = preg_replace(['/^(\s*)(>|[#+-](?=[\s#+-]|$))/', '/^(\s*\d+)([.)])(?=\s|$)/'], '$1\\\\$2', $line);
        }

        return implode("\\\n", $lines);
    }

    /** Escapes the marks of Markdown, but not inside the addresses in the text. */
    private static function escape(string $text): string
    {
        $parts = preg_split('#(https?://[^\s<>]+)#', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = preg_replace('/([\\\\`*_\[\]<~])/', '\\\\$1', $part);
            }
        }

        return implode('', $parts);
    }

    private static function link(string $text, string $url): string
    {
        $text = str_replace("\n", ' ', self::escape($text));

        return $url === '' ? $text : '[' . $text . '](' . self::address($url) . ')';
    }

    private static function address(string $url): string
    {
        return strtr($url, [' ' => '%20', '(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E', "\n" => '']);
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
