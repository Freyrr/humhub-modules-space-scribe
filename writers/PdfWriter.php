<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use Generator;
use humhub\libs\EmojiMap;
use humhub\modules\spaceScribe\services\DocumentStyle;
use humhub\modules\spaceScribe\services\Header;
use humhub\modules\spaceScribe\services\ImageStore;
use humhub\modules\spaceScribe\services\Message;
use humhub\modules\spaceScribe\writers\pdf\PdfDocument;
use humhub\modules\spaceScribe\writers\pdf\TrueTypeFont;
use Yii;

/**
 * Lays out the conversation on the pages of a PDF.
 *
 * Text is drawn with the DejaVu fonts, and with Droid Sans Fallback for
 * Chinese, Japanese and Korean, all in resources/fonts. An emoji neither has
 * is written with its name. Text written from right to left is not supported:
 * its letters come out in the wrong order (see docs/MANUAL.md).
 */
class PdfWriter extends Writer
{
    private const FOOTER = 34.0;
    private const HEADER = 26.0;
    /** Height of a line, as a multiple of the size of its text. */
    private const LINE = 1.4;
    private const INDENT = 14.0;
    /** Bytes of a text looked at together. */
    private const PART = 8192;
    /** Points in a pixel: images are drawn as a screen shows them. */
    private const PIXEL = 0.75;

    private const BLACK = '0.13 0.13 0.13';
    private const GRAY = '0.45 0.45 0.45';
    private const LIGHT = '0.82 0.82 0.82';
    private const PALE = '0.95 0.95 0.95';
    private const BLUE = '0.1 0.35 0.65';

    private const FONTS = [
        'Sans' => 'DejaVuSans.ttf',
        'SansBold' => 'DejaVuSans-Bold.ttf',
        'SansItalic' => 'DejaVuSans-Oblique.ttf',
        'SansBoldItalic' => 'DejaVuSans-BoldOblique.ttf',
        'Mono' => 'DejaVuSansMono.ttf',
        'Fallback' => 'DroidSansFallback.ttf',
    ];

    private PdfDocument $pdf;
    /** @var array<string, TrueTypeFont> */
    private array $fonts = [];
    private Header $header;
    private float $y = 0;
    private float $left;
    private readonly float $margin;
    /** Top and bottom: the header and the footer need their place. */
    private readonly float $edge;
    private readonly float $size;
    private readonly float $small;
    /** Against a text of 10 points. */
    private readonly float $scale;
    /** @var float[] lines on the left of comments and quotes, now open */
    private array $bars = [];
    /** @var array<string, string>|null emoji => name */
    private ?array $emoji = null;

    /** @var string[] titles of the index, when the document holds several spaces */
    private array $index = [];
    /** @var int[] number of the page of each chapter */
    private array $chapters = [];
    /** Lines of the index on a page. */
    private int $indexLines = 1;
    /** At the bottom of the pages. */
    private string $footer = '';
    private const INDEX_LINE = 18.0;

    /** The cover has no header and footer. */
    private bool $onCover = false;

    public function __construct(ImageStore $images, DocumentStyle $style)
    {
        parent::__construct($images, $style);
        $this->margin = $this->left = $style->margin;
        $this->edge = max(56.0, $style->margin);
        $this->size = $style->textSize;
        $this->scale = $style->textSize / 10;
        $this->small = 8.5 * $this->scale;
    }

    public function open(string $path, Header $header, array $chapters = []): void
    {
        $this->header = $header;
        $this->pdf = new PdfDocument($path, $this->style->width, $this->style->height, $this->style->pageNumbers === DocumentStyle::PAGES_NONE ? null : $this->number(...));
        if ($this->style->cover) {
            $this->onCover = true;
            $this->pdf->newPage(null, false);
            $this->y = $this->pdf->height * 0.22;
            if (!$this->image($this->images->logo(), 72)) {
                $this->flow([self::run((string)Yii::$app->name, '', true)], 14 * $this->scale, self::GRAY);
            }
            $this->space(24);
        } else {
            $this->newPage();
        }
        $this->title($header);
        if ($this->style->cover && ($chapters === [] || !$this->style->index)) {
            $this->need($this->pdf->height);
        }
        if ($chapters !== [] && $this->style->index) {
            // The numbers of the pages are known at the end: the index is
            // written then, on pages kept free for it here.
            $this->index = array_values($chapters);
            $this->indexLines = max(1, (int)(($this->bottom() - $this->edge - 40) / (self::INDEX_LINE * $this->scale)));
            $this->footer();
            $this->pdf->keepPages((int)ceil(count($chapters) / $this->indexLines));
        }
    }

    public function chapter(Header $header): void
    {
        // An empty page is used: after a cover, for example.
        if (!$this->pdf->isPageOpen()) {
            $this->newPage();
        } elseif ($this->y > $this->edge && ($this->style->chapterBreak || $this->y + 160 > $this->bottom())) {
            $this->footer();
            $this->newPage();
        } elseif ($this->y > $this->edge) {
            $this->space(36);
        }
        $this->chapters[] = $this->pdf->pageNumber();
        $this->pdf->bookmark($header->title);
        $this->title($header);
    }

    private function title(Header $header): void
    {
        $this->footer = $header->title;
        $this->flow([self::run($header->title, $header->url, true)], 18 * $this->scale);
        $this->space(6);
        if ($header->description !== '') {
            $this->flow([self::run(str_replace("\r", '', $header->description))], $this->size);
            $this->space(6);
        }
        foreach ($header->facts as $label => $value) {
            $this->flow([self::run($label . ': ', '', true), self::run($value)], $this->small, self::GRAY);
        }
    }

    private function index(): void
    {
        $this->footer = $this->header->title;
        $wide = $this->right() - $this->margin;
        foreach (array_chunk($this->index, $this->indexLines, true) as $page => $titles) {
            // After the first page.
            $this->pdf->newPage($page + 1);
            $this->y = $this->edge;
            $this->flow([self::run(self::indexLabel(), '', true)], 15);
            $this->space(8);
            foreach ($titles as $i => $title) {
                $number = $this->chapters[$i] ?? 0;
                $right = $this->line([self::run((string)$number)], 100, $this->size);
                $lines = iterator_to_array($this->lines([self::run(($i + 1) . '. ' . $title)], $wide - 60, $this->size), false);
                if (count($lines) > 1) {
                    // One line each: the pages were counted that way.
                    $lines[0]['pieces'][] = [0x2026, 'Sans', 0.0, '', false];
                }
                $this->draw($lines[0], $this->margin, $this->size, self::BLUE);
                $this->draw($right, $this->right() - $right['width'], $this->size, self::BLACK);
                $this->pdf->linkToPage($this->margin, $this->y, $wide, (self::INDEX_LINE * $this->scale), $number);
                $this->y += (self::INDEX_LINE * $this->scale);
            }
            $this->footer();
        }
    }

    public function write(Message $message): void
    {
        $this->space(12);
        // The author is never alone at the bottom of a page.
        $this->need(70);
        $this->pdf->rectangle($this->left, $this->y, $this->right() - $this->left, 0.7, self::LIGHT);
        $this->space(10);
        $this->flow([self::run($message->author, '', true)], 11.5 * $this->scale);
        $this->flow([self::run(self::details($message) . '  '), self::run(self::openLabel(), $message->url)], $this->small, self::GRAY);
        $this->space(5);
        if ($message->title !== '') {
            $this->flow([self::run($message->title, '', true)], 11 * $this->scale);
            $this->space(4);
        }
        $this->body($message);
        if ($message->comments !== []) {
            $this->need(50);
            $this->flow([self::run(self::commentsLabel(), '', true)], $this->small, self::GRAY);
            $this->space(3);
            foreach ($message->comments as $comment) {
                $this->comment($comment);
            }
        }
    }

    public function close(): void
    {
        $this->footer();
        if ($this->index !== []) {
            $this->index();
        }
        $this->pdf->finish($this->header->title, $this->header->language);
    }

    private function comment(Message $comment): void
    {
        $this->need(40);
        $this->indented(function () use ($comment): void {
            $this->flow([self::run($comment->author, '', true), self::run('  ' . self::details($comment))], $this->small, self::GRAY);
            $this->space(2);
            $this->body($comment);
            foreach ($comment->comments as $answer) {
                $this->comment($answer);
            }
        });
        $this->space(5);
    }

    private function body(Message $message): void
    {
        $this->blocks($message->blocks);
        foreach ($message->attachments as $attachment) {
            if (!$this->image($this->images->get($attachment->image))) {
                $this->flow([
                    self::run(self::attachmentLabel() . ' '),
                    self::run($attachment->name, $attachment->url),
                    self::run(' (' . self::size($attachment->size) . ')'),
                ], $this->small, self::GRAY);
                $this->space(4);
            }
        }
    }

    private function blocks(array $blocks): void
    {
        foreach ($blocks as $block) {
            switch ($block['type']) {
                case 'p':
                    $this->flow($block['runs']);
                    break;
                case 'h':
                    $this->need(40);
                    $this->flow(array_map(static fn($run) => ['b' => true] + $run, $block['runs']), max($this->size, (15.0 - $block['level']) * $this->scale));
                    break;
                case 'code':
                    $this->code($block['text']);
                    break;
                case 'hr':
                    $this->space(3);
                    $this->pdf->rectangle($this->left, $this->y, ($this->right() - $this->left) / 3, 0.7, self::LIGHT);
                    break;
                case 'quote':
                    $this->indented(fn() => $this->blocks($block['blocks']));
                    break;
                case 'list':
                    $this->list($block);
                    break;
                case 'table':
                    $this->table($block['rows']);
                    break;
                case 'image':
                    if (!$this->image($this->images->get($block['file']))) {
                        $this->flow([self::run(self::imageLabel() . ' '), self::run($block['alt'] !== '' ? $block['alt'] : $block['url'], $block['url'])], $this->small, self::GRAY);
                    }
                    break;
            }
            $this->space(5);
        }
    }

    /** What $draw writes, moved to the right, with a line on its left. */
    private function indented(callable $draw): void
    {
        $left = $this->left;
        $this->bars[] = $left + 3;
        // Many answers to answers: the text needs a width to stand in.
        $this->left = min($left + self::INDENT, $this->margin + 12 * self::INDENT);
        $draw();
        $this->left = $left;
        array_pop($this->bars);
    }

    private function list(array $block): void
    {
        $left = $this->left;
        $marks = array_map(static fn($i) => $block['ordered'] ? ($block['start'] + $i) . '.' : '•', array_keys($block['items']));
        $wide = max(array_map(fn($mark) => $this->line([self::run($mark)], 1000, $this->size)['width'], $marks)) + 6;
        foreach ($block['items'] as $i => $item) {
            $this->need($this->size * self::LINE);
            $this->draw($this->line([self::run($marks[$i])], 1000, $this->size), $left, $this->size, self::BLACK);
            $this->left = min($left + $wide, $this->right() - 120);
            if ($item === []) {
                $this->space($this->size * self::LINE);
            } else {
                $this->blocks($item);
                // Items stand closer than paragraphs.
                $this->y -= 3;
            }
            $this->left = $left;
        }
        $this->space(3);
    }

    private function code(string $text): void
    {
        $size = $this->small;
        $height = $size * self::LINE;
        foreach (explode("\n", str_replace(["\r", "\t"], ['', '    '], $text)) as $row) {
            $run = ['c' => true] + self::run($row);
            foreach ($this->lines([$run], $this->right() - $this->left - 12, $size, true) as $line) {
                $this->need($height);
                $this->pdf->rectangle($this->left, $this->y, $this->right() - $this->left, $height + 0.2, self::PALE);
                $this->draw($line, $this->left + 6, $size, self::BLACK);
                $this->space($height);
            }
        }
    }

    private function table(array $rows): void
    {
        $columns = count($rows[0]);
        $width = ($this->right() - $this->left) / $columns;
        $size = $this->small;
        $height = $size * self::LINE;
        foreach ($rows as $cells) {
            $lines = [];
            foreach ($cells as $cell) {
                $runs = $cell['header'] ? array_map(static fn($run) => ['b' => true] + $run, $cell['runs']) : $cell['runs'];
                $lines[] = iterator_to_array($this->lines($runs, max(10, $width - 8), $size), false);
            }
            $count = max(1, ...array_map('count', $lines));
            // A row goes to the next page whole, unless it fills a page.
            $this->need(min($count * $height + 6, $this->bottom() - $this->edge));
            for ($done = 0; $done < $count; $done += $part) {
                $this->need($height + 6);
                // Never 0, whatever the rounding: the loop would not end.
                $part = max(1, min($count - $done, (int)(($this->bottom() - $this->y - 6) / $height)));
                $tall = $part * $height + 6;
                foreach ($lines as $column => $cell) {
                    $x = $this->left + $column * $width;
                    if ($cells[$column]['header']) {
                        $this->pdf->rectangle($x, $this->y, $width, $tall, self::PALE);
                    }
                    foreach (array_slice($cell, $done, $part) as $i => $line) {
                        $this->draw($line, $x + 4, $size, self::BLACK, $this->y + 3 + $i * $height);
                    }
                }
                for ($column = 0; $column <= $columns; $column++) {
                    $this->pdf->rectangle($this->left + $column * $width, $this->y, 0.5, $tall, self::LIGHT);
                }
                $this->pdf->rectangle($this->left, $this->y, $width * $columns, 0.5, self::LIGHT);
                $this->pdf->rectangle($this->left, $this->y + $tall, $width * $columns + 0.5, 0.5, self::LIGHT);
                $this->space($tall);
            }
        }
    }

    /** @param array{path: string, width: int, height: int}|null $image */
    private function image(?array $image, float $tallest = 320): bool
    {
        if ($image === null) {
            return false;
        }
        $width = $image['width'] * self::PIXEL;
        $height = $image['height'] * self::PIXEL;
        $scale = min(1, ($this->right() - $this->left) / $width, $tallest / $height);
        $this->need($height * $scale);
        $this->pdf->image($image['path'], $this->left, $this->y, $width * $scale, $height * $scale);
        $this->space($height * $scale + 6);

        return true;
    }

    /** Writes runs between the margins, on as many lines as they need. */
    private function flow(array $runs, ?float $size = null, string $color = self::BLACK): void
    {
        $size ??= $this->size;
        foreach ($this->lines($runs, $this->right() - $this->left, $size) as $line) {
            $this->need($size * self::LINE);
            $this->draw($line, $this->left, $size, $color);
            $this->space($size * self::LINE);
        }
    }

    /** The first of lines(). */
    private function line(array $runs, float $width, float $size): array
    {
        return $this->lines($runs, $width, $size)->current();
    }

    /**
     * Breaks runs into lines, at least one. They are made while they are
     * drawn: every character takes some hundred bytes until then.
     *
     * @return Generator<int, array{width: float, pieces: array}>
     */
    private function lines(array $runs, float $width, float $size, bool $keepSpaces = false): Generator
    {
        $none = true;
        $line = [];
        $x = 0.0;
        $word = [];
        $wordWidth = 0.0;
        $endWord = static function () use (&$line, &$x, &$word, &$wordWidth): void {
            array_push($line, ...$word);
            $x += $wordWidth;
            $word = [];
            $wordWidth = 0.0;
        };
        $endLine = static function () use (&$none, &$line, &$x): array {
            $done = ['width' => $x, 'pieces' => $line];
            $none = false;
            $line = [];
            $x = 0.0;

            return $done;
        };
        foreach ($runs as $run) {
            $style = $run['c'] ? 'Mono' : 'Sans' . ($run['b'] ? 'Bold' : '') . ($run['i'] ? 'Italic' : '');
            foreach ($this->characters($run['t']) as $character) {
                if ($character === 10) {
                    $endWord();
                    yield $endLine();
                    continue;
                }
                $font = $this->fontFor($character, $style);
                $wide = $this->fonts[$font]->width($this->fonts[$font]->glyph($character)) * $size / 1000;
                $piece = [$character, $font, $wide, $run['u'], $run['s']];
                if ($character === 32) {
                    $endWord();
                    // The space where a line ends is not drawn on the next.
                    if ($line !== [] || $keepSpaces) {
                        $line[] = $piece;
                        $x += $wide;
                    }
                    continue;
                }
                // Chinese and Japanese can break after any character.
                if ($character >= 0x2E80 && $character <= 0xFFEF) {
                    $endWord();
                }
                if ($x + $wordWidth + $wide > $width) {
                    if ($line !== []) {
                        yield $endLine();
                    }
                    if ($wordWidth + $wide > $width) {
                        // A word longer than a line, such as an address.
                        $endWord();
                        yield $endLine();
                    }
                }
                $word[] = $piece;
                $wordWidth += $wide;
            }
        }
        $endWord();
        if ($line !== [] || $none) {
            yield $endLine();
        }
    }

    private function draw(array $line, float $x, float $size, string $color, ?float $y = null): void
    {
        $y ??= $this->y;
        $baseline = $y + $size * 1.05;
        $pieces = $line['pieces'];
        for ($i = 0, $n = count($pieces); $i < $n; $i = $next) {
            [, $font, , $url, $struck] = $pieces[$i];
            $characters = [];
            $width = 0.0;
            for ($next = $i; $next < $n && [$pieces[$next][1], $pieces[$next][3], $pieces[$next][4]] === [$font, $url, $struck]; $next++) {
                $characters[] = $pieces[$next][0];
                $width += $pieces[$next][2];
            }
            $this->pdf->text($x, $baseline, $font, $size, $characters, $url !== '' ? self::BLUE : $color);
            if ($url !== '') {
                $this->pdf->link($x, $y, $width, $size * self::LINE, $url);
            }
            if ($struck) {
                $this->pdf->rectangle($x, $baseline - $size * 0.3, $width, 0.6, $color);
            }
            $x += $width;
        }
    }

    /**
     * The characters of a text that can be drawn.
     *
     * @return Generator<int>
     */
    private function characters(string $text): Generator
    {
        // Some at a time, cut where nothing belongs together.
        while (strlen($text) > self::PART) {
            $end = strrpos(substr($text, 0, self::PART), ' ');
            $part = !$end ? mb_strcut($text, 0, self::PART) : substr($text, 0, $end);
            yield from $this->drawable($part);
            $text = substr($text, strlen($part));
        }
        yield from $this->drawable($text);
    }

    /** @return int[] */
    private function drawable(string $text): array
    {
        $result = [];
        foreach (preg_split('/\X\K/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $cluster) {
            $codes = array_map('mb_ord', mb_str_split($cluster));
            if ($codes[0] === 9 || $codes[0] === 0xA0) {
                $codes[0] = 32;
            }
            // Joiners, emoji variants and skin tones have no look of their own.
            $shown = array_values(array_filter($codes, static fn($code) => ($code >= 32 || $code === 10)
                && !($code >= 0x7F && $code <= 0x9F) && !($code >= 0x200B && $code <= 0x200F) && !($code >= 0x202A && $code <= 0x202E)
                && $code !== 0xFEFF && !($code >= 0xFE00 && $code <= 0xFE0F) && !($code >= 0x1F3FB && $code <= 0x1F3FF)));
            $missing = array_filter($shown, fn($code) => $code !== 10 && $this->glyphFont($code, 'Sans') === null);
            if ($missing === []) {
                array_push($result, ...$shown);
            } else {
                $name = $this->emojiName($cluster);
                array_push($result, ...array_map('mb_ord', mb_str_split($name !== null ? '[' . $name . ']' : '□')));
            }
        }

        return $result;
    }

    private function emojiName(string $emoji): ?string
    {
        if ($this->emoji === null) {
            $this->emoji = [];
            foreach (EmojiMap::getData() as $name => $character) {
                $this->emoji[self::bare((string)$character)] ??= (string)$name;
            }
        }

        return $this->emoji[self::bare($emoji)] ?? null;
    }

    private static function bare(string $emoji): string
    {
        return preg_replace('/[\x{FE0F}\x{1F3FB}-\x{1F3FF}]/u', '', $emoji) ?? $emoji;
    }

    private function fontFor(int $character, string $style): string
    {
        return $this->glyphFont($character, $style) ?? $style;
    }

    /** The font that has a character, the one of its style if possible. */
    private function glyphFont(int $character, string $style): ?string
    {
        foreach ([$style, 'Sans', 'Fallback'] as $name) {
            $this->fonts[$name] ??= $this->pdf->addFont($name, dirname(__DIR__) . '/resources/fonts/' . self::FONTS[$name]);
            if ($this->fonts[$name]->glyph($character) !== 0) {
                return $name;
            }
        }

        return null;
    }

    private function right(): float
    {
        return $this->pdf->width - $this->margin;
    }

    private function bottom(): float
    {
        return $this->pdf->height - $this->edge;
    }

    /** Moves down, drawing the lines on the left of what was written. */
    private function space(float $height): void
    {
        $height = min($height, max(0, $this->bottom() - $this->y));
        foreach ($this->bars as $x) {
            $this->pdf->rectangle($x, $this->y, 1.2, $height + 0.2, self::LIGHT);
        }
        $this->y += $height;
    }

    /** Starts a page when less than this height is left. */
    private function need(float $height): void
    {
        if ($this->y + $height > $this->bottom() + 0.01 && $this->y > $this->edge) {
            $this->footer();
            $this->newPage();
        }
    }

    private function newPage(): void
    {
        $this->pdf->newPage();
        $this->y = $this->edge;
    }

    /** The header and the footer of the open page, without its number. */
    private function footer(): void
    {
        if ($this->onCover) {
            $this->onCover = false;

            return;
        }
        foreach ([[$this->style->headerText, self::HEADER], [$this->style->footerText, $this->pdf->height - self::FOOTER]] as [$text, $y]) {
            $text = DocumentStyle::fill($text, $this->footer);
            if ($text !== '') {
                $this->draw($this->line([self::run($text)], $this->right() - $this->margin - 90, 8), $this->margin, 8, self::GRAY, $y);
            }
        }
    }

    /** Called for every page at the end, when their total is known. */
    private function number(int $page, int $total): void
    {
        $text = $this->style->pageNumbers === DocumentStyle::PAGES_TOTAL ? $page . ' / ' . $total : (string)$page;
        $line = $this->line([self::run($text)], 200, 8);
        $this->draw($line, $this->right() - $line['width'], 8, self::GRAY, $this->pdf->height - self::FOOTER);
    }
}
