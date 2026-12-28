<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use Generator;

/**
 * The pictures of a GIF or WebP file, each as a file of its own.
 *
 * The libraries decode all the pictures of an animation before one can be
 * chosen: a file of 100 KB can take a gigabyte. Here they are cut out one
 * after the other, without decoding anything.
 */
final class Frames
{
    /**
     * @param int $type IMAGETYPE_*
     * @return array{int, int}|null width and height of the whole image; null when it is damaged
     */
    public static function size(string $data, int $type): ?array
    {
        if ($type === IMAGETYPE_GIF && strlen($data) > 13) {
            [, $width, $height] = unpack('v2', $data, 6);
        } elseif (self::isAnimatedWebp($data, $type) && strlen($data) > 30) {
            [$width, $height] = [self::int24($data, 24) + 1, self::int24($data, 27) + 1];
        } else {
            [$width, $height] = @getimagesizefromstring($data) ?: [0, 0];
        }

        return $width < 1 || $height < 1 ? null : [$width, $height];
    }

    /**
     * @return Generator<array{data: string, x: int, y: int, width: int, height: int}>
     *   where each picture belongs, and its size, which is the one decoding it takes
     */
    public static function of(string $data, int $type): Generator
    {
        if ($type === IMAGETYPE_GIF) {
            yield from self::gif($data);
        } elseif (self::isAnimatedWebp($data, $type)) {
            yield from self::webp($data);
        } elseif ($size = self::size($data, $type)) {
            yield ['data' => $data, 'x' => 0, 'y' => 0, 'width' => $size[0], 'height' => $size[1]];
        }
    }

    private static function gif(string $data): Generator
    {
        $length = strlen($data);
        if ($length < 13) {
            return;
        }
        $at = 13 + self::colors(ord($data[10]));
        $start = substr($data, 0, $at);
        // Belongs to the next picture: which colour is transparent.
        $control = '';
        while ($at + 11 < $length) {
            if ($data[$at] === "\x21") {
                $end = self::skip($data, $at + 2, $length);
                if ($data[$at + 1] === "\xF9") {
                    $control = substr($data, $at, $end - $at);
                }
                $at = $end;
                continue;
            }
            if ($data[$at] !== "\x2C") {
                return;
            }
            $own = unpack('vx/vy/vwidth/vheight/Cflags', $data, $at + 1);
            $end = self::skip($data, $at + 11 + self::colors($own['flags']), $length);
            if ($own['width'] > 0 && $own['height'] > 0) {
                // Alone it begins in the corner, in a file of its size.
                $size = substr($data, $at + 5, 4);
                yield [
                    'data' => substr($start, 0, 6) . $size . substr($start, 10) . $control . "\x2C\0\0\0\0" . $size . substr($data, $at + 9, min($end, $length) - $at - 9) . ';',
                    'x' => $own['x'], 'y' => $own['y'], 'width' => $own['width'], 'height' => $own['height'],
                ];
            }
            $control = '';
            $at = $end;
        }
    }

    /** Bytes of a table of colours. */
    private static function colors(int $flags): int
    {
        return $flags & 0x80 ? 3 * 2 ** (($flags & 7) + 1) : 0;
    }

    /** Behind a chain of blocks, which each begin with their length. */
    private static function skip(string $data, int $at, int $length): int
    {
        while ($at < $length && ($size = ord($data[$at])) > 0) {
            $at += $size + 1;
        }

        return $at + 1;
    }

    private static function isAnimatedWebp(string $data, int $type): bool
    {
        return $type === IMAGETYPE_WEBP && substr($data, 12, 4) === 'VP8X' && (ord($data[20] ?? "\0") & 2) !== 0;
    }

    private static function webp(string $data): Generator
    {
        foreach (self::chunks($data, 12, strlen($data)) as [$name, $at, $size]) {
            if ($name !== 'ANMF' || $size < 16) {
                continue;
            }
            $alpha = $picture = '';
            foreach (self::chunks($data, $at + 16, $at + $size) as [$part, $start, $bytes]) {
                $chunk = $part . pack('V', $bytes) . substr($data, $start, $bytes) . ($bytes % 2 ? "\0" : '');
                if ($part === 'ALPH') {
                    $alpha = $chunk;
                } elseif ($part === 'VP8 ' || $part === 'VP8L') {
                    $picture = $chunk;
                    break;
                }
            }
            // Alone, the picture itself says how large it is.
            $real = $picture === '' ? null : self::size(self::riff($picture), IMAGETYPE_WEBP);
            if ($real === null || $real[0] !== self::int24($data, $at + 6) + 1 || $real[1] !== self::int24($data, $at + 9) + 1) {
                continue;
            }
            yield [
                'data' => self::riff(($alpha === '' ? '' : 'VP8X' . pack('V', 10) . "\x10\0\0\0" . substr($data, $at + 6, 6)) . $alpha . $picture),
                'x' => 2 * self::int24($data, $at), 'y' => 2 * self::int24($data, $at + 3), 'width' => $real[0], 'height' => $real[1],
            ];
        }
    }

    private static function riff(string $chunks): string
    {
        return 'RIFF' . pack('V', strlen($chunks) + 4) . 'WEBP' . $chunks;
    }

    private static function int24(string $data, int $at): int
    {
        return unpack('V', substr($data, $at, 3) . "\0")[1];
    }

    /** @return Generator<array{string, int, int}> name, position and length */
    private static function chunks(string $data, int $at, int $end): Generator
    {
        $end = min($end, strlen($data));
        while ($at + 8 <= $end) {
            $size = unpack('V', $data, $at + 4)[1];
            if ($at + 8 + $size > $end) {
                return;
            }
            yield [substr($data, $at, 4), $at + 8, $size];
            $at += 8 + $size + $size % 2;
        }
    }
}
