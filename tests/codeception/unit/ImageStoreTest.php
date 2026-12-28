<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe;

use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\Frames;
use humhub\modules\spaceScribe\services\ImageStore;
use Imagick;
use Yii;
use yii\helpers\FileHelper;
use yii\imagine\Image;

/**
 * Images are uploaded by anybody: a small file must not take the memory of
 * the server, also not outside what PHP counts.
 */
class ImageStoreTest extends ScribeTestCase
{
    private string $directory = '';

    protected function _before()
    {
        parent::_before();
        FileHelper::createDirectory($this->directory = sys_get_temp_dir() . '/scribe-images-' . uniqid());
    }

    protected function _after()
    {
        FileHelper::removeDirectory($this->directory);
        Image::$driver = [Image::DRIVER_GMAGICK, Image::DRIVER_IMAGICK, Image::DRIVER_GD2];
        Image::setImagine(null);
        parent::_after();
    }

    /** With each library of the server. */
    private function drivers(): array
    {
        return array_filter([Image::DRIVER_GD2, class_exists(Imagick::class) ? Image::DRIVER_IMAGICK : null]);
    }

    /** @param int[] $colours 0xRRGGBB of each picture */
    private function gif(array $colours, int $width, int $height): string
    {
        $parts = [];
        foreach ($colours as $colour) {
            $image = imagecreate($width, $height);
            // The same table of colours in all of them.
            $index = [];
            foreach (array_unique($colours) as $other) {
                $index[$other] = imagecolorallocate($image, $other >> 16, $other >> 8 & 255, $other & 255);
            }
            imagefilledrectangle($image, 0, 0, $width, $height, $index[$colour]);
            ob_start();
            imagegif($image);
            $data = ob_get_clean();
            $table = 13 + 3 * 2 ** ((ord($data[10]) & 7) + 1);
            $parts[] = substr($data, $table, -1);
        }

        return substr($data, 0, $table) . implode('', $parts) . ';';
    }

    private function webp(array $colours, int $width, int $height): string
    {
        $int24 = static fn(int $value) => substr(pack('V', $value), 0, 3);
        $size = $int24($width - 1) . $int24($height - 1);
        $chunk = static fn(string $name, string $data) => $name . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');
        $body = 'WEBP' . $chunk('VP8X', "\x02\0\0\0" . $size) . $chunk('ANIM', "\0\0\0\0\0\0");
        foreach ($colours as $colour) {
            $image = imagecreatetruecolor($width, $height);
            imagefill($image, 0, 0, $colour);
            ob_start();
            imagewebp($image, null, 80);
            $body .= $chunk('ANMF', "\0\0\0\0\0\0" . $size . $int24(50) . "\0" . substr(ob_get_clean(), 12));
        }

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** @return array{0: ?array, 1: int} the image, and the colour in its middle */
    private function draw(string $data, string $type): array
    {
        $post = $this->post('Picture');
        $file = $this->attach($post, 'x.' . basename($type), $type, $data);
        $image = (new ImageStore($this->module(), $this->directory, true))->get($file);
        if ($image === null) {
            return [null, -1];
        }
        $drawn = imagecreatefromjpeg($image['path']);
        $this->assertSame([$image['width'], $image['height']], [imagesx($drawn), imagesy($drawn)]);

        return [$image, imagecolorat($drawn, intdiv($image['width'], 2), intdiv($image['height'], 2))];
    }

    private function assertColour(int $expected, int $colour, string $message): void
    {
        foreach ([16, 8, 0] as $shift) {
            $this->assertEqualsWithDelta($expected >> $shift & 255, $colour >> $shift & 255, 12, $message);
        }
    }

    public function testAnAnimationShowsItsFirstPictureThatIsNotBlack()
    {
        $cases = [[[0xC03020, 0x2030C0], 0xC03020], [[0, 0x050505, 0, 0x2030C0, 0xC03020], 0x2030C0], [[0, 0, 0], 0], [[0], 0]];
        foreach ($this->drivers() as $driver) {
            Image::$driver = [$driver];
            Image::setImagine(null);
            foreach ($cases as [$colours, $expected]) {
                foreach (['image/gif' => $this->gif($colours, 200, 100), 'image/webp' => $this->webp($colours, 200, 100)] as $type => $data) {
                    $message = $driver . ' ' . $type . ' ' . json_encode($colours);
                    [$image, $colour] = $this->draw($data, $type);
                    $this->assertNotNull($image, $message);
                    $this->assertSame([200, 100], [$image['width'], $image['height']], $message);
                    $this->assertColour($expected, $colour, $message);
                }
            }
        }
    }

    /** The memory of the whole process, as the system sees it. */
    public function testAnAnimationTakesTheMemoryOfOnePicture()
    {
        if (!is_readable('/proc/self/status') || @file_put_contents('/proc/self/clear_refs', '5') === false) {
            $this->markTestSkipped('The system does not tell the memory of a process.');
        }
        $memory = static function (string $name): int {
            preg_match('/' . $name . ':\s+(\d+)/', file_get_contents('/proc/self/status'), $match);

            return intdiv((int)$match[1], 1024);
        };
        $colours = array_map(static fn($i) => $i % 2 ? 0x2030C0 : 0xC03020, range(1, 80));
        $files = ['image/gif' => $this->gif($colours, 1000, 1000), 'image/webp' => $this->webp($colours, 1000, 1000)];
        foreach ($this->drivers() as $driver) {
            Image::$driver = [$driver];
            Image::setImagine(null);
            foreach ($files as $type => $data) {
                $this->assertLessThan(1048576, strlen($data));
                file_put_contents('/proc/self/clear_refs', '5');
                $before = $memory('VmRSS');
                $this->assertNotNull($this->draw($data, $type)[0]);
                // All the pictures together take more than 800 MB.
                $this->assertLessThan(100, $memory('VmHWM') - $before, $driver . ' ' . $type);
            }
        }
    }

    public function testImagesThatTakeTooMuchAreNotDecoded()
    {
        $module = $this->module();
        $before = $module->maxImageMemory;
        $small = $this->gif([0xC03020], 100, 100);
        // The picture is larger than the file says at its beginning.
        $descriptor = strpos($small, "\x2C\0\0\0\0" . pack('v2', 100, 100));
        $liar = substr_replace($small, pack('v2', 60000, 60000), $descriptor + 5, 4);
        $this->assertSame([100, 100], array_slice(getimagesizefromstring($liar), 0, 2));
        try {
            foreach ($this->drivers() as $driver) {
                Image::$driver = [$driver];
                Image::setImagine(null);
                $this->assertNull($this->draw($liar, 'image/gif')[0], $driver);
                $module->maxImageMemory = 100000;
                $this->assertNull($this->draw($this->png(300, 300), 'image/png')[0], $driver);
                $module->maxImageMemory = $before;
                $this->assertNotNull($this->draw($this->png(300, 300), 'image/png')[0], $driver);
            }
        } finally {
            $module->maxImageMemory = $before;
        }
        // Not what its type says.
        $this->assertNull($this->draw('GIF89a', 'image/gif')[0]);
        $this->assertNull($this->draw("BM" . str_repeat("\0", 60), 'image/png')[0]);
    }

    public function testDamagedAnimationsNeverStopAnExport()
    {
        mt_srand(7);
        foreach ([IMAGETYPE_GIF => $this->gif([0, 0xC03020, 0], 40, 30), IMAGETYPE_WEBP => $this->webp([0, 0xC03020, 0], 40, 30)] as $type => $data) {
            $this->assertCount(3, iterator_to_array(Frames::of($data, $type), false));
            for ($i = 0; $i < 400; $i++) {
                $broken = $data;
                for ($n = 0; $n < 3; $n++) {
                    $broken[mt_rand(0, strlen($broken) - 1)] = chr(mt_rand(0, 255));
                }
                $broken = $i % 3 ? $broken : substr($broken, 0, mt_rand(0, strlen($broken)));
                Frames::size($broken, $type);
                foreach (Frames::of($broken, $type) as $frame) {
                    $this->assertGreaterThan(0, $frame['width'] * $frame['height']);
                }
                if ($i % 20 === 0) {
                    $this->draw($broken, image_type_to_mime_type($type));
                }
            }
        }
    }

    public function testAPhotoIsReducedAndTurned()
    {
        $image = imagecreatetruecolor(3000, 2000);
        imagefill($image, 0, 0, 0xC03020);
        ob_start();
        imagejpeg($image, null, 80);
        $data = ob_get_clean();
        // Orientation 6: turned by a quarter.
        $exif = "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 0x0112, 3, 1, 6) . pack('V', 0);
        $turned = substr($data, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($data, 2);
        foreach ($this->drivers() as $driver) {
            Image::$driver = [$driver];
            Image::setImagine(null);
            [$photo, $colour] = $this->draw($data, 'image/jpeg');
            $this->assertSame([1200, 800], [$photo['width'], $photo['height']], $driver);
            $this->assertColour(0xC03020, $colour, $driver);
            if (function_exists('exif_read_data')) {
                $photo = $this->draw($turned, 'image/jpeg')[0];
                $this->assertSame([800, 1200], [$photo['width'], $photo['height']], $driver);
            }
        }
        $this->assertStringContainsString('/Subtype/Image', $this->export(['format' => Module::FORMAT_PDF]));
    }
}
