<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\file\libs\ImageHelper;
use humhub\modules\file\models\File;
use humhub\modules\spaceScribe\Module;
use Imagick;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\Metadata\MetadataBag;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use Imagine\Imagick\Imagine;
use Throwable;
use Yii;
use yii\imagine\Image;

/**
 * Prepares the images of an export: reduced, on white, as JPEG, the one
 * format that both PDF and DOCX take as it is. Drawing them again also
 * leaves behind their metadata, such as the place where a photo was taken.
 */
class ImageStore
{
    /** Seconds one export may look for pictures that are not black. */
    private const SEARCH = 15.0;
    /** Of 255: black, with the noise of a video. */
    private const BLACK = 16;

    private float $searched = 0.0;

    /** @var array<string, array{path: string, width: int, height: int}|null> by file guid */
    private array $images = [];

    public function __construct(
        private readonly Module $module,
        private readonly string $directory,
        private readonly bool $enabled,
    ) {
    }

    /**
     * @return array{path: string, width: int, height: int}|null null when the
     *   image is not shown: it is listed as a link instead
     */
    public function get(?File $file): ?array
    {
        if (!$this->enabled || $file === null) {
            return null;
        }
        if (!array_key_exists($file->guid, $this->images)) {
            try {
                $this->images[$file->guid] = $this->prepare($file);
            } catch (Throwable $e) {
                Yii::warning('Image ' . $file->guid . ' left out of an export: ' . $e->getMessage(), 'space-scribe');
                $this->images[$file->guid] = null;
            }
        }

        return $this->images[$file->guid];
    }

    /**
     * The logo of the platform, also where images are not allowed.
     *
     * @return array{path: string, width: int, height: int}|null
     */
    public function logo(): ?array
    {
        try {
            $logo = Yii::$app->img->logo;

            return $logo->exists() ? $this->draw((string)$logo->fs->read($logo->file), null) : null;
        } catch (Throwable $e) {
            Yii::warning('Logo left out of an export: ' . $e->getMessage(), 'space-scribe');

            return null;
        }
    }

    /**
     * An image as it was uploaded, for the formats that keep data.
     *
     * @return string|null null when it is not put in the file
     */
    public function original(?File $file): ?string
    {
        try {
            if (!$this->enabled || $file === null || !str_starts_with((string)$file->mime_type, 'image/') || !$file->store->has()) {
                return null;
            }
            $size = $file->store->fileSize();
            if ($size > $this->module->getEmbedLimit() || !Exporter::hasMemory($size * 2 + 16 * 1048576)) {
                return null;
            }

            return $file->store->getContent();
        } catch (Throwable $e) {
            Yii::warning('Image ' . $file?->guid . ' left out of an export: ' . $e->getMessage(), 'space-scribe');

            return null;
        }
    }

    private function prepare(File $file): ?array
    {
        if (!in_array($file->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
            || !$file->store->has()) {
            return null;
        }
        // The size of the file itself: the one in the database can be wrong.
        $size = $file->store->fileSize();
        if ($size > $this->module->maxImageBytes || !Exporter::hasMemory($size + 16 * 1048576)) {
            return null;
        }

        return $this->draw($file->store->getContent(), $file);
    }

    private function draw(string $data, ?File $file): ?array
    {
        $type = @getimagesizefromstring($data)[2] ?? null;
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return null;
        }
        $size = Frames::size($data, $type);
        if ($size === null) {
            return null;
        }
        $most = $this->module->maxImagePixels;
        $scale = min(1, $most / max($size));
        $page = null;
        $frames = Frames::of($data, $type);
        unset($data);
        $begun = microtime(true);
        while ($frames->valid()) {
            $frame = $frames->current();
            if (!$this->fitsInMemory($type, $frame['width'], $frame['height'])) {
                break;
            }
            $image = $this->load($frame['data'], $type);
            $box = new Box(...array_map(static fn($side) => max(1, min($most, (int)round($side * $scale))), [$frame['width'], $frame['height']]));
            if ($image->getSize()->getWidth() !== $box->getWidth() || $image->getSize()->getHeight() !== $box->getHeight()) {
                $image->resize($box);
            }
            if ($file !== null) {
                ImageHelper::fixJpegOrientation($image, $file);
            }
            if ($page === null) {
                // Only a photo is turned, and it is the whole page.
                $page = Image::getImagine()->create($type === IMAGETYPE_JPEG ? $image->getSize()
                    : new Box(...array_map(static fn($side) => max(1, (int)round($side * $scale)), $size)), (new RGB())->color('fff'));
            }
            $this->paste($page, $image, (int)round($frame['x'] * $scale), (int)round($frame['y'] * $scale));
            unset($image, $frame);
            $frames->next();
            // Many videos turned into an animation begin with black.
            if (!$frames->valid() || $this->searched + microtime(true) - $begun > self::SEARCH || !self::isBlack($page)) {
                break;
            }
        }
        $this->searched += microtime(true) - $begun;
        if ($page === null) {
            return null;
        }
        $path = $this->directory . '/' . ($file === null ? 'logo' : count($this->images)) . '.jpg';
        $box = $page->getSize();
        $page->strip()->save($path, ['format' => 'jpeg', 'jpeg_quality' => 82]);

        return ['path' => $path, 'width' => $box->getWidth(), 'height' => $box->getHeight()];
    }

    /** What stands out of the page is cut off: the libraries refuse it. */
    private function paste(ImageInterface $page, ImageInterface $image, int $x, int $y): void
    {
        $width = min($image->getSize()->getWidth(), $page->getSize()->getWidth() - $x);
        $height = min($image->getSize()->getHeight(), $page->getSize()->getHeight() - $y);
        if ($width < 1 || $height < 1) {
            return;
        }
        if ($width < $image->getSize()->getWidth() || $height < $image->getSize()->getHeight()) {
            $image->crop(new Point(0, 0), new Box($width, $height));
        }
        $page->paste($image, new Point($x, $y));
    }

    private static function isBlack(ImageInterface $page): bool
    {
        if ($page instanceof \Imagine\Imagick\Image) {
            $most = 0;
            foreach ([Imagick::CHANNEL_RED, Imagick::CHANNEL_GREEN, Imagick::CHANNEL_BLUE] as $channel) {
                $most = max($most, $page->getImagick()->getImageChannelRange($channel)['maxima']);
            }

            return $most <= self::BLACK / 255 * Imagick::getQuantumRange()['quantumRangeLong'];
        }
        if (!$page instanceof \Imagine\Gd\Image) {
            return false;
        }
        $image = $page->getGdResource();
        for ($y = imagesy($image) - 1; $y >= 0; $y--) {
            for ($x = imagesx($image) - 1; $x >= 0; $x--) {
                $color = imagecolorat($image, $x, $y);
                if (($color >> 16 & 255) > self::BLACK || ($color >> 8 & 255) > self::BLACK || ($color & 255) > self::BLACK) {
                    return false;
                }
            }
        }

        return true;
    }

    private function load(string $data, int $type): ImageInterface
    {
        if ($type !== IMAGETYPE_JPEG || !Image::getImagine() instanceof Imagine) {
            return Image::getImagine()->load($data);
        }
        // Photos are reduced while they are read, to not less than this.
        $imagick = new Imagick();
        $imagick->setOption('jpeg:size', $this->module->maxImagePixels . 'x' . $this->module->maxImagePixels);
        $imagick->readImageBlob($data);
        $imagick->transformImageColorspace(Imagick::COLORSPACE_SRGB);

        return new \Imagine\Imagick\Image($imagick, new RGB(), new MetadataBag());
    }

    /**
     * Whether an image can be decoded. PHP does not count, and does not
     * limit, what ImageMagick takes; and the queue often runs without any
     * limit. So there is a limit of the module too.
     */
    private function fitsInMemory(int $type, int $width, int $height): bool
    {
        if (!Image::getImagine() instanceof Imagine) {
            // GD: about 5 bytes per pixel, twice while it is turned.
            $bytes = $width * $height * 10;

            return $bytes <= $this->module->maxImageMemory && Exporter::hasMemory($bytes + 16 * 1048576);
        }
        // Measured: up to 14 bytes per pixel. Of a photo that is reduced while
        // it is read, libjpeg keeps up to 6.
        $photo = $type === IMAGETYPE_JPEG && max($width, $height) > 2 * $this->module->maxImagePixels;

        return $width * $height * ($photo ? 6 : 16) <= $this->module->maxImageMemory;
    }
}
