<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers\pdf;

use RuntimeException;

/**
 * Reads what a PDF needs from a TrueType font: the glyph of a character,
 * its width, and a copy of the font with only the glyphs that were used.
 */
class TrueTypeFont
{
    public readonly int $ascent;
    public readonly int $descent;
    public readonly array $box;

    private readonly string $data;
    /** @var array<string, array{0: int, 1: int}> tag => offset, length */
    private array $tables = [];
    private readonly int $unitsPerEm;
    private readonly int $glyphCount;
    private readonly int $metricsCount;
    private readonly bool $longOffsets;
    /** @var array<int, array{0: int, 1: int, 2: int, 3: int}> first, last, glyph or delta, position in the glyph array */
    private array $segments = [];
    /** @var array<int, int> */
    private array $glyphs = [];
    /** @var array<int, int> */
    private array $widths = [];

    public function __construct(string $path)
    {
        $data = file_get_contents($path);
        if ($data === false || substr($data, 0, 4) !== "\0\1\0\0") {
            throw new RuntimeException('Not a TrueType font: ' . $path);
        }
        $this->data = $data;
        for ($i = 0, $n = $this->short(4); $i < $n; $i++) {
            $entry = unpack('a4tag/Nsum/Noffset/Nlength', $data, 12 + 16 * $i);
            $this->tables[$entry['tag']] = [$entry['offset'], $entry['length']];
        }
        $head = $this->tables['head'][0];
        $this->unitsPerEm = $this->short($head + 18);
        $this->longOffsets = $this->short($head + 50) === 1;
        $this->glyphCount = $this->short($this->tables['maxp'][0] + 4);
        $hhea = $this->tables['hhea'][0];
        $this->metricsCount = $this->short($hhea + 34);
        $this->ascent = $this->scale($this->signed($hhea + 4));
        $this->descent = $this->scale($this->signed($hhea + 6));
        $this->box = array_map(fn($at) => $this->scale($this->signed($head + $at)), [36, 38, 40, 42]);
        $this->readCharacterMap();
    }

    /** The glyph of a character, 0 when the font does not have it. */
    public function glyph(int $character): int
    {
        return $this->glyphs[$character] ??= $this->findGlyph($character);
    }

    /** The width of a glyph, in thousandths of the font size. */
    public function width(int $glyph): int
    {
        return $this->widths[$glyph] ??= $this->scale($this->short($this->tables['hmtx'][0] + 4 * min($glyph, $this->metricsCount - 1)));
    }

    /**
     * The font with the outlines of these glyphs only. The glyphs keep their
     * numbers, the others are empty.
     *
     * @param int[] $glyphs
     */
    public function subset(array $glyphs): string
    {
        $keep = [0 => true];
        $queue = $glyphs;
        while (($glyph = array_pop($queue)) !== null) {
            if (!isset($keep[$glyph]) && $glyph < $this->glyphCount) {
                $keep[$glyph] = true;
                array_push($queue, ...$this->components($this->outline($glyph)));
            }
        }
        ksort($keep);
        $outlines = '';
        $offsets = '';
        for ($glyph = 0; $glyph < $this->glyphCount; $glyph++) {
            $offsets .= pack('N', strlen($outlines));
            if (isset($keep[$glyph])) {
                $outline = $this->outline($glyph);
                $outlines .= $outline . str_repeat("\0", (4 - strlen($outline) % 4) % 4);
            }
        }
        $offsets .= pack('N', strlen($outlines));

        $head = $this->table('head');
        $tables = ['glyf' => $outlines, 'head' => substr($head, 0, 8) . "\0\0\0\0" . substr($head, 12, 38) . "\0\1" . substr($head, 52), 'loca' => $offsets];
        foreach (['cvt ', 'fpgm', 'hhea', 'hmtx', 'maxp', 'prep'] as $tag) {
            if (isset($this->tables[$tag])) {
                $tables[$tag] = $this->table($tag);
            }
        }
        ksort($tables);

        $count = count($tables);
        $power = (int)floor(log($count, 2));
        $font = "\0\1\0\0" . pack('n4', $count, 16 * 2 ** $power, $power, 16 * ($count - 2 ** $power));
        $offset = 12 + 16 * $count;
        $body = '';
        foreach ($tables as $tag => $table) {
            $padded = $table . str_repeat("\0", (4 - strlen($table) % 4) % 4);
            $font .= $tag . pack('N3', self::checksum($padded), $offset + strlen($body), strlen($table));
            $body .= $padded;
        }

        return $font . $body;
    }

    private function readCharacterMap(): void
    {
        $cmap = $this->tables['cmap'][0];
        $best = null;
        for ($i = 0, $n = $this->short($cmap + 2); $i < $n; $i++) {
            $entry = unpack('nplatform/nencoding/Noffset', $this->data, $cmap + 4 + 8 * $i);
            $at = $cmap + $entry['offset'];
            $format = $this->short($at);
            // Format 12 has the characters beyond the first 65536 too.
            if (in_array($entry['platform'], [0, 3], true) && ($format === 12 || ($format === 4 && $best === null))) {
                $best = [$format, $at];
            }
        }
        if ($best === null) {
            throw new RuntimeException('The font has no Unicode character map.');
        }
        [$format, $at] = $best;
        if ($format === 12) {
            foreach (range(0, $this->long($at + 12) - 1) as $i) {
                $group = unpack('Nfirst/Nlast/Nglyph', $this->data, $at + 16 + 12 * $i);
                $this->segments[] = [$group['first'], $group['last'], $group['glyph'], -1];
            }

            return;
        }
        $size = $this->short($at + 6);
        for ($i = 0; $i < $size; $i += 2) {
            $range = $at + 16 + 3 * $size + $i;
            $offset = $this->short($range);
            $this->segments[] = [
                $this->short($at + 16 + $size + $i),
                $this->short($at + 14 + $i),
                $this->short($at + 16 + 2 * $size + $i),
                $offset === 0 ? 0 : $range + $offset,
            ];
        }
    }

    private function findGlyph(int $character): int
    {
        $low = 0;
        $high = count($this->segments) - 1;
        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            [$first, $last, $value, $position] = $this->segments[$middle];
            if ($character < $first) {
                $high = $middle - 1;
            } elseif ($character > $last) {
                $low = $middle + 1;
            } elseif ($position === -1) {
                return $value + $character - $first;
            } elseif ($position === 0) {
                return ($character + $value) & 0xFFFF;
            } else {
                $glyph = $this->short($position + 2 * ($character - $first));

                return $glyph === 0 ? 0 : ($glyph + $value) & 0xFFFF;
            }
        }

        return 0;
    }

    private function outline(int $glyph): string
    {
        $loca = $this->tables['loca'][0];
        [$from, $to] = $this->longOffsets
            ? [$this->long($loca + 4 * $glyph), $this->long($loca + 4 * $glyph + 4)]
            : [2 * $this->short($loca + 2 * $glyph), 2 * $this->short($loca + 2 * $glyph + 2)];

        return substr($this->data, $this->tables['glyf'][0] + $from, $to - $from);
    }

    /** @return int[] the glyphs a composed glyph is made of */
    private function components(string $outline): array
    {
        if (strlen($outline) < 10 || unpack('n', $outline)[1] < 0x8000) {
            return [];
        }
        $glyphs = [];
        $at = 10;
        do {
            [, $flags, $glyphs[]] = unpack('n2', $outline, $at);
            // Two arguments, as bytes or words, then the scale, if any.
            $at += 4 + ($flags & 0x1 ? 4 : 2) + ($flags & 0x8 ? 2 : ($flags & 0x40 ? 4 : ($flags & 0x80 ? 8 : 0)));
        } while ($flags & 0x20);

        return $glyphs;
    }

    private static function checksum(string $padded): int
    {
        $sum = 0;
        // In parts: every number of the array takes 16 bytes.
        foreach (str_split($padded, 65536) as $part) {
            $sum = ($sum + array_sum(unpack('N*', $part))) & 0xFFFFFFFF;
        }

        return $sum;
    }

    private function table(string $tag): string
    {
        return substr($this->data, ...$this->tables[$tag]);
    }

    private function scale(int $value): int
    {
        return (int)round($value * 1000 / $this->unitsPerEm);
    }

    private function short(int $at): int
    {
        return ord($this->data[$at]) << 8 | ord($this->data[$at + 1]);
    }

    private function signed(int $at): int
    {
        $value = $this->short($at);

        return $value < 0x8000 ? $value : $value - 0x10000;
    }

    private function long(int $at): int
    {
        return unpack('N', $this->data, $at)[1];
    }
}
