<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use humhub\modules\spaceScribe\services\DocumentStyle;
use humhub\modules\spaceScribe\services\Header;
use humhub\modules\spaceScribe\services\ImageStore;
use humhub\modules\spaceScribe\services\Message;
use RuntimeException;
use Yii;
use ZipArchive;

/**
 * Writes a Word document (Office Open XML): a ZIP file with the text in
 * word/document.xml, which is written to disk message by message.
 *
 * The space is a title and every content a heading, so that the navigation
 * pane of Word lists the conversation.
 */
class DocxWriter extends Writer
{
    private const NAMESPACES = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    private const RELATIONS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";

    /** Twips: twentieths of a point. */
    private const INDENT = 360;
    /** English metric units in a pixel. */
    private const PIXEL = 9525;

    private string $path;
    private Header $header;
    /** @var resource */
    private $document;
    /** @var array<string, int> target => number, of links and images */
    private array $relations = [];
    /** @var array<int, array{ordered: bool, start: int}> */
    private array $lists = [];
    private int $drawings = 0;
    private int $chapter = 0;
    private bool $hasChapters = false;
    private readonly int $pageWidth;
    private readonly int $pageHeight;

    private readonly int $margin;

    public function __construct(ImageStore $images, DocumentStyle $style, private readonly string $directory)
    {
        parent::__construct($images, $style);
        $this->pageWidth = (int)round($style->width * 20);
        $this->pageHeight = (int)round($style->height * 20);
        $this->margin = (int)round($style->margin * 20);
    }

    public function open(string $path, Header $header, array $chapters = []): void
    {
        $this->path = $path;
        $this->header = $header;
        $this->document = fopen($this->directory . '/document.xml', 'wb') ?: throw new RuntimeException('Cannot write in ' . $this->directory);
        $this->put(self::XML . '<w:document ' . self::NAMESPACES . '><w:body>');
        $this->hasChapters = $chapters !== [];
        if ($this->style->cover) {
            $this->put('<w:p><w:pPr><w:spacing w:before="1800" w:after="0"/></w:pPr></w:p>');
            if (!$this->image($this->images->logo(), 'Logo', 0, 1.0)) {
                $this->paragraph([self::run((string)Yii::$app->name)], 'Subtitle1');
            }
        }
        $this->paragraph([self::run($header->title, $header->url)], 'Title');
        $this->facts($header);
        if ($this->style->cover && !($this->hasChapters && $this->style->chapterBreak && !$this->style->index)) {
            $this->put('<w:p><w:r><w:br w:type="page"/></w:r></w:p>');
        }
        if ($this->hasChapters && $this->style->index) {
            $this->paragraph([self::run(self::indexLabel())], 'Subtitle1');
            foreach (array_values($chapters) as $i => $title) {
                $this->put('<w:p><w:r><w:t xml:space="preserve">' . ($i + 1) . '. </w:t></w:r><w:hyperlink w:anchor="space_' . ($i + 1) . '" w:history="1"><w:r><w:rPr><w:rStyle w:val="Hyperlink"/></w:rPr><w:t xml:space="preserve">' . self::xml($title) . '</w:t></w:r></w:hyperlink></w:p>');
            }
        }
    }

    public function chapter(Header $header): void
    {
        $number = ++$this->chapter;
        $this->put('<w:p><w:pPr><w:pStyle w:val="Chapter"/></w:pPr><w:bookmarkStart w:id="' . $number . '" w:name="space_' . $number . '"/>'
            . $this->runs([self::run($header->title, $header->url)]) . '<w:bookmarkEnd w:id="' . $number . '"/></w:p>');
        $this->facts($header);
    }

    private function facts(Header $header): void
    {
        if ($header->description !== '') {
            $this->paragraph([self::run($header->description)]);
        }
        foreach ($header->facts as $label => $value) {
            $this->paragraph([self::run($label . ': ', '', true), self::run($value)], 'Details');
        }
    }

    public function write(Message $message): void
    {
        $this->paragraph([self::run($message->author)], 'Heading1');
        $this->paragraph([self::run(self::details($message) . '  '), self::run(self::openLabel(), $message->url)], 'Details');
        if ($message->title !== '') {
            $this->paragraph([self::run($message->title)], 'Heading2');
        }
        $this->body($message, 0);
        if ($message->comments !== []) {
            $this->paragraph([self::run(self::commentsLabel())], 'CommentsTitle');
            foreach ($message->comments as $comment) {
                $this->comment($comment, 1);
            }
        }
    }

    public function close(): void
    {
        $this->put('<w:sectPr>' . ($this->style->headerText !== '' ? '<w:headerReference w:type="default" r:id="rHeader"/>' : '') . '<w:footerReference w:type="default" r:id="rFooter"/>'
            . '<w:pgSz w:w="' . $this->pageWidth . '" w:h="' . $this->pageHeight . '"' . ($this->style->landscape ? ' w:orient="landscape"' : '') . '/>'
            . '<w:pgMar w:top="' . max(1134, $this->margin) . '" w:right="' . $this->margin . '" w:bottom="' . max(1134, $this->margin) . '" w:left="' . $this->margin . '" w:header="567" w:footer="567" w:gutter="0"/>'
            // No header and footer on the cover.
            . ($this->style->cover ? '<w:titlePg/>' : '') . '</w:sectPr></w:body></w:document>');
        fclose($this->document);

        $zip = new ZipArchive();
        if ($zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot write ' . $this->path);
        }
        $zip->addFromString('[Content_Types].xml', self::XML . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="jpg" ContentType="image/jpeg"/>'
            . implode('', array_map(static fn($part) => '<Override PartName="/word/' . $part . '.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.' . ($part === 'document' ? 'document.main' : $part) . '+xml"/>', ['document', 'styles', 'numbering', 'header', 'footer', 'settings']))
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>');
        $zip->addFromString('_rels/.rels', self::XML . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="r1" Type="' . self::RELATIONS . 'officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="r2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $zip->addFromString('docProps/core.xml', self::XML . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::xml($this->header->title) . '</dc:title><dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created></cp:coreProperties>');
        $zip->addFromString('word/styles.xml', $this->styles());
        $zip->addFromString('word/numbering.xml', $this->numbering());
        $zip->addFromString('word/settings.xml', self::XML . '<w:settings ' . self::NAMESPACES . '><w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat></w:settings>');
        $line = static fn(string $tag, string $content) => self::XML . '<w:' . $tag . ' ' . self::NAMESPACES . '><w:p><w:pPr><w:pStyle w:val="Footer"/></w:pPr>' . $content . '</w:p></w:' . $tag . '>';
        $text = fn(string $text) => '<w:r><w:t xml:space="preserve">' . self::xml(DocumentStyle::fill($text, $this->header->title)) . '</w:t></w:r>';
        $field = static fn(string $name) => '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> ' . $name . ' </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r>';
        $zip->addFromString('word/header.xml', $line('hdr', $text($this->style->headerText)));
        $zip->addFromString('word/footer.xml', $line('ftr', $text($this->style->footerText) . match ($this->style->pageNumbers) {
            DocumentStyle::PAGES_NONE => '',
            DocumentStyle::PAGES_NUMBER => '<w:r><w:tab/></w:r>' . $field('PAGE'),
            default => '<w:r><w:tab/></w:r>' . $field('PAGE') . '<w:r><w:t xml:space="preserve"> / </w:t></w:r>' . $field('NUMPAGES'),
        }));

        $relations = '';
        foreach (['styles', 'numbering', 'settings'] as $part) {
            $relations .= '<Relationship Id="r' . ucfirst($part) . '" Type="' . self::RELATIONS . $part . '" Target="' . $part . '.xml"/>';
        }
        $relations .= '<Relationship Id="rFooter" Type="' . self::RELATIONS . 'footer" Target="footer.xml"/>'
            . '<Relationship Id="rHeader" Type="' . self::RELATIONS . 'header" Target="header.xml"/>';
        foreach ($this->relations as $target => $number) {
            if (preg_match('#^(https?://|mailto:)#i', $target)) {
                $relations .= '<Relationship Id="r' . $number . '" Type="' . self::RELATIONS . 'hyperlink" Target="' . self::xml($target) . '" TargetMode="External"/>';
            } else {
                $relations .= '<Relationship Id="r' . $number . '" Type="' . self::RELATIONS . 'image" Target="media/' . basename($target) . '"/>';
                $zip->addFile($target, 'word/media/' . basename($target));
                // Compressed already.
                $zip->setCompressionName('word/media/' . basename($target), ZipArchive::CM_STORE);
            }
        }
        $zip->addFromString('word/_rels/document.xml.rels', self::XML . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relations . '</Relationships>');
        $zip->addFile($this->directory . '/document.xml', 'word/document.xml');
        if (!$zip->close()) {
            throw new RuntimeException('Cannot write ' . $this->path);
        }
    }

    private function comment(Message $comment, int $depth): void
    {
        $this->paragraph([self::run($comment->author, '', true), self::run('  ' . self::details($comment))], 'CommentAuthor', $depth);
        $this->body($comment, $depth);
        foreach ($comment->comments as $answer) {
            $this->comment($answer, $depth + 1);
        }
    }

    private function body(Message $message, int $depth): void
    {
        $this->blocks($message->blocks, $depth);
        foreach ($message->attachments as $attachment) {
            if (!$this->image($this->images->get($attachment->image), $attachment->name, $depth)) {
                $this->paragraph([
                    self::run(self::attachmentLabel() . ' '),
                    self::run($attachment->name, $attachment->url),
                    self::run(' (' . self::size($attachment->size) . ')'),
                ], 'Details', $depth);
            }
        }
    }

    /**
     * @param int $depth how far to the right, with a line on the left
     * @param int $list number of the list these blocks are an item of
     * @param int $level depth of that list
     */
    private function blocks(array $blocks, int $depth, int $list = 0, int $level = 0): void
    {
        foreach ($blocks as $i => $block) {
            // Only the first block of an item has the mark of the list.
            $mark = $i === 0 ? $list : 0;
            if ($mark > 0 && !in_array($block['type'], ['p', 'h'], true)) {
                $this->paragraph([], 'ListParagraph', $depth, $mark, $level);
                $mark = 0;
            }
            switch ($block['type']) {
                case 'p':
                    $this->paragraph($block['runs'], $list > 0 ? 'ListParagraph' : '', $depth, $mark, $level, $list > 0);
                    break;
                case 'h':
                    // Not a heading: the outline is the one of the conversation.
                    $this->paragraph($block['runs'], 'Subtitle' . min(3, $block['level']), $depth, $mark, $level, $list > 0);
                    break;
                case 'code':
                    $this->paragraph([['c' => true] + self::run($block['text'])], 'Code', $depth);
                    break;
                case 'hr':
                    $this->put('<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="4" w:space="1" w:color="BBBBBB"/></w:pBdr></w:pPr></w:p>');
                    break;
                case 'quote':
                    $this->blocks($block['blocks'], $depth + 1);
                    break;
                case 'list':
                    $number = count($this->lists) + 1;
                    $this->lists[$number] = ['ordered' => $block['ordered'], 'start' => $block['start']];
                    foreach ($block['items'] as $item) {
                        $this->blocks($item === [] ? [['type' => 'p', 'runs' => []]] : $item, $depth, $number, $list > 0 ? min(8, $level + 1) : 0);
                    }
                    break;
                case 'table':
                    $this->table($block['rows'], $depth);
                    break;
                case 'image':
                    if (!$this->image($this->images->get($block['file']), $block['alt'], $depth)) {
                        $this->paragraph([self::run(self::imageLabel() . ' '), self::run($block['alt'] !== '' ? $block['alt'] : $block['url'], $block['url'])], 'Details', $depth);
                    }
                    break;
            }
        }
    }

    private function paragraph(array $runs, string $style = '', int $depth = 0, int $list = 0, int $level = 0, bool $inList = false): void
    {
        $text = implode('', array_column($runs, 't'));
        // The first letter tells the direction of the paragraph.
        $rightToLeft = preg_match('/^[^\p{L}]*[\p{Arabic}\p{Hebrew}]/u', $text) === 1;
        $properties = $style === '' ? '' : '<w:pStyle w:val="' . $style . '"/>';
        if ($list > 0) {
            $properties .= '<w:numPr><w:ilvl w:val="' . $level . '"/><w:numId w:val="' . $list . '"/></w:numPr>';
        }
        if ($depth > 0) {
            $properties .= '<w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="CCCCCC"/></w:pBdr>';
        }
        if ($rightToLeft) {
            $properties .= '<w:bidi/>';
        }
        $indent = min(12, $depth) * self::INDENT;
        if ($inList) {
            $properties .= '<w:ind w:left="' . ($indent + self::INDENT * ($level + 1)) . '" w:hanging="' . ($list > 0 ? self::INDENT : 0) . '"/>';
        } elseif ($indent > 0) {
            $properties .= '<w:ind w:left="' . $indent . '"/>';
        }
        $this->put('<w:p>' . ($properties === '' ? '' : '<w:pPr>' . $properties . '</w:pPr>') . $this->runs($runs, $rightToLeft) . '</w:p>');
    }

    private function runs(array $runs, bool $rightToLeft = false): string
    {
        $xml = '';
        foreach ($runs as $run) {
            $look = ($run['u'] !== '' ? '<w:rStyle w:val="Hyperlink"/>' : '')
                . ($run['c'] ? '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/>' : '')
                . ($run['b'] ? '<w:b/>' : '') . ($run['i'] ? '<w:i/>' : '') . ($run['s'] ? '<w:strike/>' : '')
                . ($rightToLeft ? '<w:rtl/>' : '');
            $piece = '<w:r>' . ($look === '' ? '' : '<w:rPr>' . $look . '</w:rPr>');
            foreach (preg_split('/([\n\t])/', $run['t'], -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
                $piece .= match ($part) {
                    "\n" => '<w:br/>',
                    "\t" => '<w:tab/>',
                    '' => '',
                    default => '<w:t xml:space="preserve">' . self::xml($part) . '</w:t>',
                };
            }
            $piece .= '</w:r>';
            $xml .= $run['u'] === '' ? $piece : '<w:hyperlink r:id="r' . $this->relation($run['u']) . '">' . $piece . '</w:hyperlink>';
        }

        return $xml;
    }

    private function table(array $rows, int $depth): void
    {
        $columns = count($rows[0]);
        $indent = min(12, $depth) * self::INDENT;
        $width = intdiv($this->pageWidth - 2 * $this->margin - $indent, $columns);
        $borders = '';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
            $borders .= '<w:' . $side . ' w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/>';
        }
        $this->put('<w:tbl><w:tblPr><w:tblW w:w="' . $width * $columns . '" w:type="dxa"/><w:tblInd w:w="' . $indent . '" w:type="dxa"/><w:tblBorders>' . $borders
            . '</w:tblBorders><w:tblCellMar><w:left w:w="80" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>' . str_repeat('<w:gridCol w:w="' . $width . '"/>', $columns) . '</w:tblGrid>');
        foreach ($rows as $cells) {
            $this->put('<w:tr>');
            foreach ($cells as $cell) {
                $runs = $cell['header'] ? array_map(static fn($run) => ['b' => true] + $run, $cell['runs']) : $cell['runs'];
                $this->put('<w:tc><w:tcPr><w:tcW w:w="' . $width . '" w:type="dxa"/>' . ($cell['header'] ? '<w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/>' : '')
                    . '</w:tcPr><w:p><w:pPr><w:spacing w:after="0"/></w:pPr>' . $this->runs($runs) . '</w:p></w:tc>');
            }
            $this->put('</w:tr>');
        }
        // Two tables without a paragraph between them become one.
        $this->put('</w:tbl><w:p><w:pPr><w:spacing w:after="60"/></w:pPr></w:p>');
    }

    /** @param array{path: string, width: int, height: int}|null $image */
    private function image(?array $image, string $name, int $depth, float $inches = 0): bool
    {
        if ($image === null) {
            return false;
        }
        $indent = min(12, $depth) * self::INDENT;
        // A twip is 635 units.
        $scale = min(1, ($this->pageWidth - 2 * $this->margin - $indent) * 635 / ($image['width'] * self::PIXEL), ($inches > 0 ? $inches * 914400 : 4200000) / ($image['height'] * self::PIXEL));
        $size = 'cx="' . (int)($image['width'] * self::PIXEL * $scale) . '" cy="' . (int)($image['height'] * self::PIXEL * $scale) . '"';
        $id = ++$this->drawings;
        $this->put('<w:p><w:pPr>' . ($indent > 0 ? '<w:ind w:left="' . $indent . '"/>' : '') . '</w:pPr><w:r><w:drawing>'
            . '<wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" distT="0" distB="0" distL="0" distR="0"><wp:extent ' . $size . '/>'
            . '<wp:docPr id="' . $id . '" name="Image ' . $id . '" descr="' . self::xml($name) . '"/>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="' . $id . '" name="Image ' . $id . '"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="r' . $this->relation($image['path']) . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext ' . $size . '/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>'
            . '</a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>');

        return true;
    }

    private function relation(string $target): int
    {
        if (preg_match('#^(https?://|mailto:)#i', $target)) {
            // Word calls a file with an address that is none damaged.
            $target = preg_replace_callback('/[^\x21-\x7E]|["<>\\\\^`{|}]/', static fn($match) => rawurlencode($match[0]), $target);
        }

        return $this->relations[$target] ??= count($this->relations) + 1;
    }

    private function styles(): string
    {
        $style = static fn(string $id, string $name, string $paragraph, string $run, string $next = 'Normal') => '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/><w:basedOn w:val="Normal"/><w:next w:val="' . $next . '"/><w:qFormat/>'
            . ($paragraph === '' ? '' : '<w:pPr>' . $paragraph . '</w:pPr>') . ($run === '' ? '' : '<w:rPr>' . $run . '</w:rPr>') . '</w:style>';
        $spacing = static fn(int $before, int $after) => '<w:spacing w:before="' . $before . '" w:after="' . $after . '"/>';
        $right = $this->pageWidth - 2 * $this->margin;

        $styles = self::XML . '<w:styles ' . self::NAMESPACES . '><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:eastAsia="Microsoft YaHei" w:cs="Arial"/><w:sz w:val="22"/><w:szCs w:val="22"/><w:lang w:val="' . self::xml($this->header->language) . '"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '<w:style w:type="character" w:styleId="Hyperlink"><w:name w:val="Hyperlink"/><w:rPr><w:color w:val="1A5AA6"/><w:u w:val="single"/></w:rPr></w:style>'
            . $style('Title', 'Title', $spacing(0, 160), '<w:b/><w:sz w:val="40"/>')
            . $style('Chapter', 'Chapter', '<w:keepNext/>' . ($this->style->chapterBreak ? '<w:pageBreakBefore/>' : '') . $spacing($this->style->chapterBreak ? 0 : 480, 160) . '<w:outlineLvl w:val="0"/>', '<w:b/><w:sz w:val="36"/>')
            . $style('Heading1', 'heading 1', '<w:keepNext/><w:pBdr><w:top w:val="single" w:sz="6" w:space="8" w:color="CCCCCC"/></w:pBdr>' . $spacing(320, 0) . '<w:outlineLvl w:val="' . ($this->hasChapters ? 1 : 0) . '"/>', '<w:b/><w:sz w:val="26"/>')
            . $style('Heading2', 'heading 2', '<w:keepNext/>' . $spacing(60, 80) . '<w:outlineLvl w:val="' . ($this->hasChapters ? 2 : 1) . '"/>', '<w:b/><w:sz w:val="24"/>')
            . $style('Subtitle1', 'Text heading 1', '<w:keepNext/>' . $spacing(120, 80), '<w:b/><w:sz w:val="28"/>')
            . $style('Subtitle2', 'Text heading 2', '<w:keepNext/>' . $spacing(120, 80), '<w:b/><w:sz w:val="25"/>')
            . $style('Subtitle3', 'Text heading 3', '<w:keepNext/>' . $spacing(120, 80), '<w:b/>')
            . $style('Details', 'Details', $spacing(0, 80), '<w:color w:val="707070"/><w:sz w:val="18"/>')
            . $style('CommentsTitle', 'Comments title', '<w:keepNext/>' . $spacing(120, 60), '<w:b/><w:color w:val="707070"/><w:sz w:val="18"/>')
            . $style('CommentAuthor', 'Comment author', '<w:keepNext/>' . $spacing(80, 0), '<w:color w:val="707070"/><w:sz w:val="18"/>')
            . $style('ListParagraph', 'List Paragraph', $spacing(0, 60), '')
            . $style('Code', 'Code', '<w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/>', '<w:sz w:val="18"/>')
            . $style('Footer', 'footer', '<w:tabs><w:tab w:val="right" w:pos="' . $right . '"/></w:tabs>' . $spacing(0, 0), '<w:color w:val="707070"/><w:sz w:val="16"/>', 'Footer')
            . '</w:styles>';

        // Written for a text of 11 points, which looks like 10 in a PDF.
        return preg_replace_callback('/<w:(sz|szCs) w:val="(\d+)"\/>/', fn($match) => '<w:' . $match[1] . ' w:val="' . (int)round($match[2] * $this->style->textSize / 10) . '"/>', $styles);
    }

    private function numbering(): string
    {
        $definitions = '';
        foreach (['bullet', 'decimal'] as $id => $format) {
            $definitions .= '<w:abstractNum w:abstractNumId="' . $id . '"><w:multiLevelType w:val="hybridMultilevel"/>';
            for ($level = 0; $level < 9; $level++) {
                $definitions .= '<w:lvl w:ilvl="' . $level . '"><w:start w:val="1"/><w:numFmt w:val="' . $format . '"/><w:lvlText w:val="' . ($format === 'bullet' ? '•' : '%' . ($level + 1) . '.') . '"/><w:lvlJc w:val="left"/>'
                    . '<w:pPr><w:ind w:left="' . self::INDENT * ($level + 1) . '" w:hanging="' . self::INDENT . '"/></w:pPr></w:lvl>';
            }
            $definitions .= '</w:abstractNum>';
        }
        foreach ($this->lists as $number => $list) {
            $definitions .= '<w:num w:numId="' . $number . '"><w:abstractNumId w:val="' . ($list['ordered'] ? 1 : 0) . '"/>';
            // Every ordered list counts from its own first number.
            for ($level = 0; $list['ordered'] && $level < 9; $level++) {
                $definitions .= '<w:lvlOverride w:ilvl="' . $level . '"><w:startOverride w:val="' . $list['start'] . '"/></w:lvlOverride>';
            }
            $definitions .= '</w:num>';
        }

        return self::XML . '<w:numbering ' . self::NAMESPACES . '>' . $definitions . '</w:numbering>';
    }

    private function put(string $xml): void
    {
        if (fwrite($this->document, $xml) !== strlen($xml)) {
            throw new RuntimeException('The disk is full.');
        }
    }
}
