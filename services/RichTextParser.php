<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use humhub\modules\content\widgets\richtext\converter\RichTextToHtmlConverter;
use humhub\modules\file\models\File;

/**
 * Turns a rich text of HumHub into blocks every format can be written from.
 *
 * The rich text goes through the HTML converter of the core, which knows its
 * extensions (mentions, emoji, files, embedded links, also those added by
 * modules), and the HTML is read here. The HTML is never written anywhere:
 * only the elements and attributes named below are looked at.
 *
 * Blocks, by type:
 * - p: runs; h: level, runs; code: text; hr
 * - quote: blocks; list: ordered, start, items (each a list of blocks)
 * - table: rows, each with cells, each with runs and header
 * - image: file (File|null), url, alt
 *
 * A run is a piece of text with one look: t (text, "\n" is a line break), b,
 * i, s, c (code) and u (the address of a link, or '').
 */
class RichTextParser
{
    private const PLAIN = ['b' => false, 'i' => false, 's' => false, 'c' => false, 'u' => ''];
    private const BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'blockquote', 'ul', 'ol', 'table', 'hr', 'div'];

    /** Deeper lists and quotes are read as if they were at this depth. */
    private const MAX_DEPTH = 8;

    /**
     * Bytes that a byte of text takes while it is read, when it is full of
     * formatting (measured: 120).
     */
    private const MEMORY = 160;

    public static function paragraph(string $text): array
    {
        return ['type' => 'p', 'runs' => [['t' => $text] + self::PLAIN]];
    }

    /**
     * @return array<int, array> blocks
     */
    public function parse(string $richText): array
    {
        if (trim($richText) === '') {
            return [];
        }
        if (!Exporter::hasMemory(strlen($richText) * self::MEMORY + 4 * 1048576)) {
            // Complete, but as it is stored.
            return array_map(self::paragraph(...), preg_split('/\R{2,}/', trim($richText)));
        }
        $converter = new RichTextToHtmlConverter();
        // Nothing of this HTML is shown, and purifying takes most of the time.
        $converter->purify = false;

        return $this->parseHtml($converter->parse($richText));
    }

    /**
     * @return array<int, array> blocks
     */
    public function parseHtml(string $html): array
    {
        $dom = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $body = $dom->getElementsByTagName('body')->item(0);

        return $body === null ? [] : $this->blocks($body, 0);
    }

    /**
     * The blocks in an element. Text and inline elements next to each other
     * make a paragraph; an image ends it, because it is a block here.
     */
    private function blocks(DOMNode $parent, int $depth): array
    {
        $blocks = [];
        $runs = [];
        $flush = static function (string $type = 'p', array $more = []) use (&$blocks, &$runs): void {
            $runs = self::trim($runs);
            if ($runs !== []) {
                $blocks[] = ['type' => $type, 'runs' => $runs] + $more;
            }
            $runs = [];
        };
        // Reads inline content into $runs; images are put between the blocks.
        $inline = function (DOMNode $node, string $type = 'p', array $more = []) use (&$blocks, &$runs, $flush): void {
            foreach ($this->inline($node, self::PLAIN) as $piece) {
                if (isset($piece['type'])) {
                    $flush($type, $more);
                    $blocks[] = $piece;
                } else {
                    $runs[] = $piece;
                }
            }
        };

        foreach ($parent->childNodes as $node) {
            $tag = $node instanceof DOMElement ? $node->tagName : '';
            if (!in_array($tag, self::BLOCK_TAGS, true)) {
                $inline($node);
                continue;
            }
            $flush();
            switch ($tag) {
                case 'p':
                    foreach ($node->childNodes as $child) {
                        $inline($child);
                    }
                    $flush();
                    break;
                case 'pre':
                    $blocks[] = ['type' => 'code', 'text' => rtrim($node->textContent)];
                    break;
                case 'hr':
                    $blocks[] = ['type' => 'hr'];
                    break;
                case 'blockquote':
                    $inner = $this->blocks($node, $depth + 1);
                    if ($depth >= self::MAX_DEPTH) {
                        array_push($blocks, ...$inner);
                    } elseif ($inner !== []) {
                        $blocks[] = ['type' => 'quote', 'blocks' => $inner];
                    }
                    break;
                case 'ul':
                case 'ol':
                    $items = [];
                    foreach ($node->childNodes as $item) {
                        if ($item instanceof DOMElement) {
                            $items[] = $this->blocks($item, $depth + 1);
                        }
                    }
                    if ($depth >= self::MAX_DEPTH) {
                        array_push($blocks, ...array_merge(...$items));
                    } elseif ($items !== []) {
                        $blocks[] = [
                            'type' => 'list',
                            'ordered' => $tag === 'ol',
                            'start' => max(0, min(999999, (int)($node->getAttribute('start') ?: 1))),
                            'items' => $items,
                        ];
                    }
                    break;
                case 'table':
                    $rows = $this->rows($node);
                    if ($rows !== []) {
                        $blocks[] = ['type' => 'table', 'rows' => $rows];
                    }
                    break;
                case 'div':
                    array_push($blocks, ...$this->blocks($node, $depth));
                    break;
                default:
                    $level = (int)$tag[1];
                    foreach ($node->childNodes as $child) {
                        $inline($child, 'h', ['level' => $level]);
                    }
                    $flush('h', ['level' => $level]);
            }
        }
        $flush();

        return $blocks;
    }

    private function rows(DOMElement $table): array
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $td) {
                if (!$td instanceof DOMElement) {
                    continue;
                }
                $runs = [];
                foreach ($this->inline($td, self::PLAIN) as $piece) {
                    // No picture in a cell: its link.
                    $runs[] = isset($piece['type'])
                        ? ['t' => $piece['alt'] !== '' ? $piece['alt'] : $piece['url'], 'u' => $piece['url']] + self::PLAIN
                        : $piece;
                }
                $cells[] = ['runs' => self::trim($runs), 'header' => $td->tagName === 'th'];
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        // Every row as long as the longest one.
        $columns = $rows === [] ? 0 : max(array_map('count', $rows));
        foreach ($rows as &$cells) {
            $cells = array_pad($cells, $columns, ['runs' => [], 'header' => false]);
        }

        return $rows;
    }

    /**
     * @return array<int, array> runs and image blocks, in their order
     */
    private function inline(DOMNode $node, array $look): array
    {
        if ($node instanceof DOMText) {
            // A line end in the source of a paragraph is a space.
            $text = preg_replace('/[ \t\r\n]+/', ' ', $node->data) ?? '';

            return $text === '' ? [] : [['t' => $text] + $look];
        }
        if (!$node instanceof DOMElement) {
            return [];
        }
        switch ($node->tagName) {
            case 'br':
                return [['t' => "\n"] + $look];
            case 'img':
            case 'video':
            case 'audio':
                $url = self::webAddress($node->getAttribute('src'));
                $name = trim($node->getAttribute('alt') ?: $node->getAttribute('title'));
                if ($node->tagName === 'img') {
                    return [['type' => 'image', 'file' => $this->file($url), 'url' => $url, 'alt' => $name]];
                }

                return [['t' => $name !== '' ? $name : $url, 'u' => $url] + $look];
            case 'strong':
            case 'b':
                $look['b'] = true;
                break;
            case 'em':
            case 'i':
                $look['i'] = true;
                break;
            case 'del':
            case 's':
            case 'strike':
                $look['s'] = true;
                break;
            case 'code':
                $look['c'] = true;
                break;
            case 'a':
                $look['u'] = self::webAddress($node->getAttribute('href'));
                break;
        }
        $result = [];
        foreach ($node->childNodes as $child) {
            array_push($result, ...$this->inline($child, $look));
        }

        return $result;
    }

    /**
     * The stored file of an image, if the user may see it. Images of other
     * sites are never downloaded: the server would open any address somebody
     * writes in a post.
     */
    private function file(string $url): ?File
    {
        if (!preg_match('/[?&]guid=([0-9a-f-]{36})(&|$)/i', $url, $match)) {
            return null;
        }
        $file = File::findOne(['guid' => $match[1]]);

        return $file !== null && $file->canView() ? $file : null;
    }

    private static function webAddress(string $url): string
    {
        return preg_match('#^(https?://|mailto:)#i', $url) ? $url : '';
    }

    /** Without the spaces and line breaks at both ends. */
    private static function trim(array $runs): array
    {
        while ($runs !== [] && ($runs[0]['t'] = ltrim($runs[0]['t'])) === '') {
            array_shift($runs);
        }
        while ($runs !== [] && ($runs[count($runs) - 1]['t'] = rtrim($runs[count($runs) - 1]['t'])) === '') {
            array_pop($runs);
        }

        return $runs;
    }
}
