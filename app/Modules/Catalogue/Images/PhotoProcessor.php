<?php

namespace App\Modules\Catalogue\Images;

use Imagick;
use ImagickException;
use RuntimeException;

/**
 * Decodes a photo whole and makes what is served of it: upright, with no
 * metadata, as WebP 320, 640 and 1280 pixels wide, never enlarged. What a
 * camera wrote (EXIF, GPS, comments, colour profiles) is never in the result:
 * the pixels are first converted to sRGB, through the photo's own colour
 * profile when it has one (Display P3 on iPhones, Adobe RGB, CMYK), so the
 * colours stay as they were once the profile is gone.
 */
final class PhotoProcessor
{
    /** The widths served, widest last. */
    public const WIDTHS = [320, 640, 1280];

    public const MAX_PIXELS = 50_000_000;

    public const MAX_SIDE = 16_000;

    /** A JPEG above this many pixels is drawn at half size. */
    private const DRAW_SMALLER_ABOVE = 20_000_000;

    private const QUALITY = 82;

    /** Of a paper kept as a JPEG: its small print stays readable. */
    private const FULL_SIZE_QUALITY = 92;

    /** A flat colour is never quite flat once a camera or a JPEG has had it: levels out of 255. */
    private const FLAT_WITHIN = 2;

    /** ImageMagick's own failures, which say nothing about the photo: resources, a missing delegate, files, cache, policy. */
    private const NOT_THE_PHOTO = [400, 420, 430, 445, 499];

    /** The standard sRGB profile, made by tests/Support/IccProfile.php: ImageMagick ships none. */
    private const SRGB_PROFILE = __DIR__.'/Profiles/sRGB.icc';

    /** ImageMagick's resources for one decode, and the second limit for a photo whose header lied about its size. */
    private const LIMITS = [
        Imagick::RESOURCETYPE_WIDTH => self::MAX_SIDE,
        Imagick::RESOURCETYPE_HEIGHT => self::MAX_SIDE,
        Imagick::RESOURCETYPE_MEMORY => 256 * 1024 * 1024,
        Imagick::RESOURCETYPE_MAP => 512 * 1024 * 1024,
        Imagick::RESOURCETYPE_DISK => 1024 * 1024 * 1024,
        Imagick::RESOURCETYPE_THREAD => 1,
    ];

    /**
     * @param  array<int, int>  $limits  resource type => limit, over {@see self::LIMITS}
     */
    public function __construct(private readonly array $limits = []) {}

    /**
     * Decodes the whole photo at $path; with $fullSize, never at half size.
     *
     * @throws PhotoRefused when it is damaged
     */
    public function decode(PhotoType $type, PhotoHeader $header, string $path, bool $fullSize = false): Imagick
    {
        foreach (array_replace(self::LIMITS, $this->limits) as $resource => $limit) {
            Imagick::setResourceLimit($resource, $limit);
        }

        if (Imagick::queryFormats($type->value) === []) {
            throw new RuntimeException("ImageMagick here cannot read {$type->value}.");
        }

        $photo = new Imagick;

        if (! $fullSize && $type === PhotoType::Jpeg && $header->width * $header->height > self::DRAW_SMALLER_ABOVE) {
            // Every byte is still read; the decoder only draws it at half size, so a big photo needs less
            // memory. Never given for a smaller photo: the decoder would draw that one larger.
            $photo->setOption('jpeg:size', intdiv($header->width, 2).'x'.intdiv($header->height, 2));
        }

        try {
            // The format is named, so ImageMagick never guesses another from the bytes; the first image only.
            $photo->readImage($type->value.':'.$path.'[0]');
            $photo->setIteratorIndex(0);
        } catch (ImagickException $e) {
            if (in_array($e->getCode(), self::NOT_THE_PHOTO, true) || $e->getCode() >= 700) {
                throw $e;
            }

            throw new PhotoRefused(PhotoRefused::DAMAGED);
        }

        self::toSrgb($photo);

        return $photo;
    }

    /**
     * Converts the pixels to sRGB: through the embedded profile when there is one, and by
     * ImageMagick's own formulas when there is none, or it is broken or does not fit the pixels.
     */
    private static function toSrgb(Imagick $photo): void
    {
        if (in_array('icc', $photo->getImageProfiles('icc', false), true)) {
            try {
                $photo->profileImage('icc', (string) file_get_contents(self::SRGB_PROFILE));

                return;
            } catch (ImagickException) {
                // A broken profile does not fail the photo.
                $photo->removeImageProfile('icc');
            }
        }

        if (! in_array($photo->getImageColorspace(), [Imagick::COLORSPACE_SRGB, Imagick::COLORSPACE_GRAY], true)) {
            $photo->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        }
    }

    /**
     * Whether it shows one flat colour, or nothing at all (transparent throughout).
     */
    public function isBlank(Imagick $photo): bool
    {
        $range = Imagick::getQuantumRange()['quantumRangeLong'];
        $flat = $range / 255 * self::FLAT_WITHIN;

        if ($photo->getImageAlphaChannel()) {
            $opacity = clone $photo;
            $opacity->separateImageChannel(Imagick::CHANNEL_ALPHA);
            $seen = $opacity->getImageChannelRange(Imagick::CHANNEL_RED);
            $opacity->clear();
            // A shape in one colour on a clear background is a photo of that shape.
            $varies = $flat < $seen['maxima'] - $seen['minima'];

            if ($varies) {
                return false;
            }

            if (self::isClear($photo)) {
                return true;
            }
        }

        foreach ([Imagick::CHANNEL_RED, Imagick::CHANNEL_GREEN, Imagick::CHANNEL_BLUE] as $channel) {
            $seen = $photo->getImageChannelRange($channel);

            if ($flat < $seen['maxima'] - $seen['minima']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, string> width => the WebP's bytes
     */
    public function derivatives(PhotoType $type, Imagick $photo): array
    {
        $upright = self::upright($type, $photo);
        $width = $upright->getImageWidth();
        $height = $upright->getImageHeight();
        $made = [];

        foreach (self::WIDTHS as $target) {
            $narrow = min($target, $width);
            $copy = clone $upright;

            if ($narrow !== $width) {
                $copy->resizeImage($narrow, max(1, (int) round($height * $narrow / $width)), Imagick::FILTER_LANCZOS, 1);
            }

            $copy->setImageFormat('webp');
            $copy->setImageCompressionQuality(self::QUALITY);
            $copy->stripImage();
            $made[$target] = $copy->getImageBlob();
            $copy->clear();
        }

        $upright->clear();

        return $made;
    }

    /**
     * The whole picture at full size, upright and with no metadata: a PNG
     * stays a PNG, and anything else is a JPEG.
     */
    public function fullSize(PhotoType $type, Imagick $photo): string
    {
        $upright = self::upright($type, $photo);

        if ($type === PhotoType::Png) {
            $upright->setImageFormat('png');
            $upright->setOption('png:exclude-chunks', 'date,time');
        } else {
            if ($upright->getImageAlphaChannel()) {
                // A JPEG has no transparency: what shows through is the page.
                $upright->setImageBackgroundColor('white');
                $upright->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
            }

            $upright->setImageFormat('jpeg');
            $upright->setImageCompression(Imagick::COMPRESSION_JPEG);
            $upright->setImageCompressionQuality(self::FULL_SIZE_QUALITY);
        }

        $bytes = $upright->getImageBlob();
        $upright->clear();

        return $bytes;
    }

    /** A copy turned the right way up, without its metadata. */
    private static function upright(PhotoType $type, Imagick $photo): Imagick
    {
        $upright = clone $photo;

        // A HEIC is turned by its own transform, as it is decoded; its EXIF orientation says the same again.
        if ($type !== PhotoType::Heic) {
            $upright->autoOrient();
        }

        $upright->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
        $upright->setImagePage(0, 0, 0, 0);
        $upright->stripImage();

        return $upright;
    }

    private static function isClear(Imagick $photo): bool
    {
        return $photo->getImagePixelColor(0, 0)->getColorValue(Imagick::COLOR_ALPHA) < 0.01;
    }
}
