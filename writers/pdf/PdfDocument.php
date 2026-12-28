<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers\pdf;

use Closure;
use RuntimeException;

/**
 * Writes the objects of a PDF file: pages, text, lines, images and links.
 *
 * The libraries for PDF keep the whole document in memory (about 300 KB for
 * each content with its comments, measured with dompdf 3.1), which is more
 * than PHP may use for the conversation of an active space. Here a page goes
 * to the file as soon as it is full.
 *
 * Positions are in points from the top left corner of the page.
 */
class PdfDocument
{
    /** @var resource */
    private $file;
    private int $position = 0;
    /** @var array<int, int> object => position in the file */
    private array $objects = [];
    /** @var int[] */
    private array $pages = [];
    private string $content = '';
    /** @var string[] links of the page */
    private array $links = [];
    private bool $pageOpen = false;
    /** Position of the open page, when it takes one kept free. */
    private ?int $place = null;
    /** @var array<int, array{title: string, page: int}> */
    private array $bookmarks = [];
    /** @var array<string, array{font: TrueTypeFont, used: array<int, int>}> */
    private array $fonts = [];
    /** @var array<string, int> path => object */
    private array $images = [];

    private const CATALOG = 1;
    private const PAGES = 2;
    private const RESOURCES = 3;
    private const INFO = 4;
    private int $lastObject = 4;

    /** @var array<int, int> page object => object of its late content */
    private array $lateContents = [];
    private bool $hasLate = true;

    /**
     * @param Closure|null $late draws what needs the number of all pages: it is
     *   called for each page at the end, with its number and the total
     */
    public function __construct(string $path, public readonly float $width, public readonly float $height, private readonly ?Closure $late = null)
    {
        $this->file = fopen($path, 'wb') ?: throw new RuntimeException('Cannot write ' . $path);
        $this->put("%PDF-1.7\n%\xE2\xE3\xCF\xD3\n");
    }

    public function addFont(string $name, string $path): TrueTypeFont
    {
        $this->fonts[$name] = ['font' => new TrueTypeFont($path), 'used' => []];

        return $this->fonts[$name]['font'];
    }

    /**
     * @param int|null $place one of those of keepPages(), from 0; null for after the others
     * @param bool $late whether the late content is drawn on it
     */
    public function newPage(?int $place = null, bool $late = true): void
    {
        $this->endPage();
        $this->hasLate = $late;
        $this->pageOpen = true;
        $this->place = $place;
    }

    /** Leaves places for pages written later. Each of them must be. */
    public function keepPages(int $count): void
    {
        $this->endPage();
        for (; $count > 0; $count--) {
            $this->pages[] = 0;
        }
    }

    public function isPageOpen(): bool
    {
        return $this->pageOpen;
    }

    public function pageNumber(): int
    {
        return $this->pageOpen && $this->place !== null ? $this->place + 1 : count($this->pages) + ($this->pageOpen ? 1 : 0);
    }

    /** The open page, in the outline of the document. */
    public function bookmark(string $title): void
    {
        $this->bookmarks[] = ['title' => $title, 'page' => $this->pageNumber()];
    }

    /**
     * @param int[] $characters drawn from left to right
     * @param string $color three numbers from 0 to 1
     */
    public function text(float $x, float $baseline, string $font, float $size, array $characters, string $color): void
    {
        $code = '';
        foreach ($characters as $character) {
            $glyph = $this->fonts[$font]['font']->glyph($character);
            $this->fonts[$font]['used'][$glyph] ??= $character;
            $code .= sprintf('%04X', $glyph);
        }
        $look = $color . ' rg /' . $font . ' ' . self::number($size) . ' Tf';
        $this->content .= 'BT ' . $look . ' ' . self::number($x) . ' ' . self::number($this->height - $baseline) . ' Td <' . $code . "> Tj ET\n";
    }

    public function rectangle(float $x, float $y, float $width, float $height, string $color): void
    {
        $this->content .= sprintf("%s rg %s %s %s %s re f\n", $color, self::number($x), self::number($this->height - $y - $height), self::number($width), self::number($height));
    }

    public function link(float $x, float $y, float $width, float $height, string $url): void
    {
        // An address is ASCII in a PDF.
        $url = preg_replace_callback('/[^\x21-\x7E]/', static fn($match) => rawurlencode($match[0]), $url);
        $this->links[] = sprintf(
            '<</Type/Annot/Subtype/Link/F 4/Border[0 0 0]/Rect[%s %s %s %s]/A<</S/URI/URI %s>>>>',
            self::number($x),
            self::number($this->height - $y - $height),
            self::number($x + $width),
            self::number($this->height - $y),
            self::string($url),
        );
    }

    /** @param int $number of a page that is finished */
    public function linkToPage(float $x, float $y, float $width, float $height, int $number): void
    {
        if (!empty($this->pages[$number - 1])) {
            $this->links[] = sprintf(
                '<</Type/Annot/Subtype/Link/F 4/Border[0 0 0]/Rect[%s %s %s %s]/Dest[%d 0 R/XYZ null null null]>>',
                self::number($x),
                self::number($this->height - $y - $height),
                self::number($x + $width),
                self::number($this->height - $y),
                $this->pages[$number - 1],
            );
        }
    }

    /** Draws a JPEG file. */
    public function image(string $path, float $x, float $y, float $width, float $height): void
    {
        if (!isset($this->images[$path])) {
            $info = getimagesize($path) ?: throw new RuntimeException('Not an image: ' . $path);
            $this->images[$path] = $this->stream(sprintf(
                '/Type/XObject/Subtype/Image/Width %d/Height %d/ColorSpace/%s/BitsPerComponent 8/Filter/DCTDecode',
                $info[0],
                $info[1],
                match ($info['channels'] ?? 3) {
                    1 => 'DeviceGray',
                    4 => 'DeviceCMYK',
                    default => 'DeviceRGB',
                },
            ), file_get_contents($path));
        }
        $this->content .= sprintf(
            "q %s 0 0 %s %s %s cm /I%d Do Q\n",
            self::number($width),
            self::number($height),
            self::number($x),
            self::number($this->height - $y - $height),
            $this->images[$path],
        );
    }

    public function finish(string $title, string $language): void
    {
        $this->endPage();
        foreach ($this->pages as $i => $page) {
            if (isset($this->lateContents[$page])) {
                ($this->late)($i + 1, count($this->pages));
                $this->object('<</Length ' . strlen($this->content) . ">>\nstream\n" . $this->content . "\nendstream", $this->lateContents[$page]);
                $this->content = '';
            }
        }
        $fonts = '';
        foreach ($this->fonts as $name => ['font' => $font, 'used' => $used]) {
            if ($used !== []) {
                $fonts .= '/' . $name . ' ' . $this->writeFont($name, $font, $used) . ' 0 R';
            }
        }
        $images = '';
        foreach ($this->images as $object) {
            $images .= '/I' . $object . ' ' . $object . ' 0 R';
        }
        $this->object('<</Font<<' . $fonts . '>>/XObject<<' . $images . '>>>>', self::RESOURCES);
        $this->object('<</Type/Pages/Count ' . count($this->pages) . '/Kids[' . implode(' ', array_map(static fn($page) => $page . ' 0 R', $this->pages)) . ']>>', self::PAGES);
        $this->object('<</Title ' . self::unicode($title) . '/Producer(Space Scribe for HumHub)/CreationDate(D:' . gmdate('YmdHis') . 'Z)>>', self::INFO);
        $this->object('<</Type/Catalog/Pages ' . self::PAGES . ' 0 R' . $this->outline() . '/Lang' . self::string($language) . '/ViewerPreferences<</DisplayDocTitle true>>>>', self::CATALOG);

        $start = $this->position;
        ksort($this->objects);
        $this->put('xref' . "\n0 " . ($this->lastObject + 1) . "\n0000000000 65535 f \n");
        foreach ($this->objects as $position) {
            $this->put(sprintf("%010d 00000 n \n", $position));
        }
        $this->put('trailer<</Size ' . ($this->lastObject + 1) . '/Root ' . self::CATALOG . ' 0 R/Info ' . self::INFO . " 0 R>>\nstartxref\n" . $start . "\n%%EOF\n");
        fclose($this->file);
    }

    private function outline(): string
    {
        if ($this->bookmarks === []) {
            return '';
        }
        $root = ++$this->lastObject;
        $first = $this->lastObject + 1;
        $last = $this->lastObject + count($this->bookmarks);
        $this->object('<</Type/Outlines/First ' . $first . ' 0 R/Last ' . $last . ' 0 R/Count ' . count($this->bookmarks) . '>>', $root);
        foreach ($this->bookmarks as $i => $bookmark) {
            $this->object('<</Title ' . self::unicode($bookmark['title']) . '/Parent ' . $root . ' 0 R'
                . ($i > 0 ? '/Prev ' . ($first + $i - 1) . ' 0 R' : '') . ($first + $i < $last ? '/Next ' . ($first + $i + 1) . ' 0 R' : '')
                . '/Dest[' . $this->pages[$bookmark['page'] - 1] . ' 0 R/XYZ null null null]>>');
        }

        return '/Outlines ' . $root . ' 0 R/PageMode/UseOutlines';
    }

    private function endPage(): void
    {
        if (!$this->pageOpen) {
            return;
        }
        $content = $this->stream('/Filter/FlateDecode', gzcompress($this->content));
        $late = $this->late !== null && $this->hasLate ? ++$this->lastObject : null;
        $page = $this->object(sprintf(
            '<</Type/Page/Parent %d 0 R/MediaBox[0 0 %s %s]/Resources %d 0 R/Contents[%d 0 R%s]%s>>',
            self::PAGES,
            self::number($this->width),
            self::number($this->height),
            self::RESOURCES,
            $content,
            $late === null ? '' : ' ' . $late . ' 0 R',
            $this->links === [] ? '' : '/Annots[' . implode('', $this->links) . ']',
        ));
        if ($this->place === null) {
            $this->pages[] = $page;
        } else {
            $this->pages[$this->place] = $page;
        }
        if ($late !== null) {
            $this->lateContents[$page] = $late;
        }
        $this->content = '';
        $this->links = [];
        $this->pageOpen = false;
        $this->place = null;
    }

    /**
     * @param array<int, int> $used glyph => a character it stands for
     */
    private function writeFont(string $name, TrueTypeFont $font, array $used): int
    {
        ksort($used);
        $subset = $font->subset(array_keys($used));
        $file = $this->stream('/Filter/FlateDecode/Length1 ' . strlen($subset), gzcompress($subset));
        $postScriptName = '/' . substr(strtoupper(strtr(md5($name), '0123456789', 'GHIJKLMNOP')), 0, 6) . '+' . $name;
        $descriptor = $this->object(sprintf(
            '<</Type/FontDescriptor/FontName%s/Flags 4/FontBBox[%s]/ItalicAngle %d/Ascent %d/Descent %d/CapHeight %d/StemV 80/FontFile2 %d 0 R>>',
            $postScriptName,
            implode(' ', $font->box),
            str_contains($name, 'Italic') ? -11 : 0,
            $font->ascent,
            $font->descent,
            $font->ascent,
            $file,
        ));
        $widths = '';
        foreach (array_keys($used) as $glyph) {
            $widths .= $glyph . '[' . $font->width($glyph) . ']';
        }
        $descendant = $this->object(sprintf(
            '<</Type/Font/Subtype/CIDFontType2/BaseFont%s/CIDSystemInfo<</Registry(Adobe)/Ordering(Identity)/Supplement 0>>/FontDescriptor %d 0 R/DW 0/W[%s]/CIDToGIDMap/Identity>>',
            $postScriptName,
            $descriptor,
            $widths,
        ));

        // The characters of the glyphs, for searching and copying the text.
        $map = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo<</Registry(Adobe)/Ordering(UCS)/Supplement 0>>def\n"
            . "/CMapName/Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000><FFFF>\nendcodespacerange\n";
        foreach (array_chunk($used, 100, true) as $part) {
            $map .= count($part) . " beginbfchar\n";
            foreach ($part as $glyph => $character) {
                $map .= sprintf("<%04X><%s>\n", $glyph, strtoupper(bin2hex(mb_convert_encoding(mb_chr($character), 'UTF-16BE', 'UTF-8'))));
            }
            $map .= "endbfchar\n";
        }
        $map .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $unicode = $this->stream('/Filter/FlateDecode', gzcompress($map));

        return $this->object(sprintf(
            '<</Type/Font/Subtype/Type0/BaseFont%s/Encoding/Identity-H/DescendantFonts[%d 0 R]/ToUnicode %d 0 R>>',
            $postScriptName,
            $descendant,
            $unicode,
        ));
    }

    private function stream(string $dictionary, string $data): int
    {
        return $this->object('<<' . $dictionary . '/Length ' . strlen($data) . ">>\nstream\n" . $data . "\nendstream");
    }

    private function object(string $body, ?int $number = null): int
    {
        $number ??= ++$this->lastObject;
        $this->objects[$number] = $this->position;
        $this->put($number . " 0 obj\n" . $body . "\nendobj\n");

        return $number;
    }

    private function put(string $data): void
    {
        if (fwrite($this->file, $data) !== strlen($data)) {
            throw new RuntimeException('The disk is full.');
        }
        $this->position += strlen($data);
    }

    private static function string(string $text): string
    {
        return '(' . strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
    }

    private static function unicode(string $text): string
    {
        return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))) . '>';
    }

    /** Never with the decimal comma of a locale, nor as 1.0E-5. */
    private static function number(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }
}
