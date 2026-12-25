<?php

namespace Tests\Support;

use Imagick;

/** Photo fixtures, made in code by Imagick. */
final class Photos
{
    /** A picture with something in it, the top left corner red. */
    public static function image(int $width, int $height): Imagick
    {
        $photo = new Imagick;
        $photo->newPseudoImage($width, $height, 'gradient:white-navy');
        $corner = new Imagick;
        $corner->newImage(max(1, intdiv($width, 4)), max(1, intdiv($height, 4)), 'red');
        $photo->compositeImage($corner, Imagick::COMPOSITE_OVER, 0, 0);

        return $photo;
    }

    public static function make(string $format, int $width = 800, int $height = 600): string
    {
        $photo = self::image($width, $height);
        $photo->setImageFormat($format);
        $photo->setImageCompressionQuality(85);

        return $photo->getImageBlob();
    }

    public static function flat(int $width = 400, int $height = 300): string
    {
        $photo = new Imagick;
        $photo->newImage($width, $height, '#336699');
        $photo->setImageFormat('jpeg');

        return $photo->getImageBlob();
    }

    /** A JPEG as a phone writes one held sideways: EXIF orientation 6, a GPS tag and a comment. */
    public static function sideways(int $width = 3000, int $height = 2000): string
    {
        $jpeg = self::make('jpeg', $width, $height);
        $entry = fn (int $tag, int $type, int $count, string $value): string => pack('nnN', $tag, $type, $count).str_pad($value, 4, "\0");
        // Big-endian TIFF: orientation, and a GPS directory holding its latitude reference.
        $tiff = 'MM'.pack('nN', 42, 8)
            .pack('n', 2).$entry(0x0112, 3, 1, pack('n', 6)).$entry(0x8825, 4, 1, pack('N', 38)).pack('N', 0)
            .pack('n', 1).$entry(0x0001, 2, 2, "N\0").pack('N', 0)
            .'SECRET-PLACE 6.5244N 3.3792E';
        $exif = "Exif\0\0".$tiff;
        $comment = 'A comment by the camera';

        return substr($jpeg, 0, 2)
            ."\xFF\xE1".pack('n', strlen($exif) + 2).$exif
            ."\xFF\xFE".pack('n', strlen($comment) + 2).$comment
            .substr($jpeg, 2);
    }

    /** A JPEG whose header says it is $width by $height, whatever it holds. */
    public static function claiming(int $width, int $height): string
    {
        $jpeg = self::make('jpeg', 40, 30);

        for ($at = 2; $at < strlen($jpeg);) {
            $length = (int) hexdec(bin2hex(substr($jpeg, $at + 2, 2)));

            if ($jpeg[$at + 1] === "\xC0") {
                return substr_replace($jpeg, pack('nn', $height, $width), $at + 5, 4);
            }

            $at += 2 + $length;
        }

        throw new \LogicException('The fixture has no baseline frame.');
    }

    /** A JPEG of about $bytes, padded with comment segments, which are no picture data. */
    public static function padded(int $bytes): string
    {
        $jpeg = self::make('jpeg', 1200, 900);
        $segments = '';

        for ($seed = 0; strlen($jpeg) + strlen($segments) < $bytes; $seed++) {
            $body = substr(str_repeat(hash('sha512', (string) $seed, true), 1024), 0, 65_000);
            $segments .= "\xFF\xFE".pack('n', strlen($body) + 2).$body;
        }

        return substr($jpeg, 0, 2).$segments.substr($jpeg, 2);
    }

    /** A PNG that says it is animated (an acTL chunk after its header). */
    public static function animatedPng(): string
    {
        $png = self::make('png', 80, 60);
        $data = pack('NN', 2, 0);
        $chunk = pack('N', strlen($data)).'acTL'.$data.pack('N', crc32('acTL'.$data));

        // The signature (8) and IHDR (25).
        return substr($png, 0, 33).$chunk.substr($png, 33);
    }

    /** A WebP whose extended header (VP8X) carries the animation flag. */
    public static function animatedWebp(): string
    {
        $webp = self::make('webp', 80, 60);
        $vp8x = 'VP8X'.pack('V', 10).chr(0x02)."\0\0\0".substr(pack('V', 79), 0, 3).substr(pack('V', 59), 0, 3);
        $body = 'WEBP'.$vp8x.substr($webp, 12);

        return 'RIFF'.pack('V', strlen($body)).$body;
    }

    /** A PNG transparent throughout, whatever colours its invisible pixels hold. */
    public static function clearWithHiddenColour(): string
    {
        $photo = self::image(200, 150);
        $photo->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
        $photo->evaluateImage(Imagick::EVALUATE_MULTIPLY, 0, Imagick::CHANNEL_ALPHA);
        $photo->setImageFormat('png');

        return $photo->getImageBlob();
    }

    /** A black shape on a clear background. */
    public static function blackOnClear(): string
    {
        $photo = new Imagick;
        $photo->newImage(200, 150, 'transparent');
        $draw = new \ImagickDraw;
        $draw->setFillColor('black');
        $draw->rectangle(40, 30, 160, 120);
        $photo->drawImage($draw);
        $photo->setImageFormat('png');

        return $photo->getImageBlob();
    }

    /** A CMYK JPEG drawn in black ink only: its cyan, magenta and yellow are empty throughout. */
    public static function cmykBlackOnly(): string
    {
        $photo = new Imagick;
        $photo->newImage(200, 150, 'white');
        $draw = new \ImagickDraw;
        $draw->setFillColor('black');
        $draw->rectangle(40, 30, 160, 120);
        $photo->drawImage($draw);
        $photo->transformImageColorspace(Imagick::COLORSPACE_CMYK);
        $photo->setImageFormat('jpeg');

        return $photo->getImageBlob();
    }

    /** A JPEG of one colour with a Display P3 profile, so its numbers mean that colour in P3. */
    public static function displayP3(string $colour): string
    {
        $photo = new Imagick;
        $photo->newImage(120, 90, $colour);
        // Something in it, so it is not blank: a white corner.
        $corner = new Imagick;
        $corner->newImage(20, 20, 'white');
        $photo->compositeImage($corner, Imagick::COMPOSITE_OVER, 0, 0);
        $photo->profileImage('icc', IccProfile::build('Display P3', IccProfile::DISPLAY_P3));
        $photo->setImageFormat('jpeg');
        $photo->setImageCompressionQuality(100);

        return $photo->getImageBlob();
    }

    /** A JPEG carrying an embedded colour profile that is not one. */
    public static function brokenProfile(): string
    {
        $photo = self::image(200, 150);
        $photo->setImageProfile('icc', str_repeat('not a profile ', 20));
        $photo->setImageFormat('jpeg');

        return $photo->getImageBlob();
    }

    /** An image's size and the colour near its four corners, from its bytes. */
    public static function read(string $bytes): Imagick
    {
        $photo = new Imagick;
        $photo->readImageBlob($bytes);

        return $photo;
    }

    /** Whether the pixel at this share of the width and height is mostly red. */
    public static function isRed(Imagick $photo, float $x, float $y): bool
    {
        $colour = $photo->getImagePixelColor((int) ($x * $photo->getImageWidth()), (int) ($y * $photo->getImageHeight()))->getColor();

        return $colour['r'] > 180 && $colour['g'] < 90 && $colour['b'] < 90;
    }

    /**
     * The chunks of a WebP file, by name: nothing but picture data when it holds no metadata.
     *
     * @return list<string>
     */
    public static function webpChunks(string $bytes): array
    {
        $chunks = [];

        for ($at = 12; $at + 8 <= strlen($bytes);) {
            $length = unpack('V', $bytes, $at + 4)[1];
            $chunks[] = substr($bytes, $at, 4);
            $at += 8 + $length + ($length % 2);
        }

        return $chunks;
    }
}
