<?php

namespace App\Modules\Catalogue\Images;

/**
 * A photo's width and height, and whether the whole of it is there, read
 * from its structure without decoding a pixel. Decoders draw a truncated
 * photo with a grey half rather than fail, so the end is looked for here. An
 * animated photo is not a photo.
 */
final class PhotoHeader
{
    private function __construct(public readonly int $width, public readonly int $height, public readonly bool $whole) {}

    /**
     * @throws PhotoRefused when its size cannot be read, or it is animated
     */
    public static function read(PhotoType $type, string $bytes): self
    {
        $header = match ($type) {
            PhotoType::Jpeg => self::jpeg($bytes),
            PhotoType::Png => self::png($bytes),
            PhotoType::Webp => self::webp($bytes),
            PhotoType::Heic => self::heic($bytes),
        };

        if ($header === null || $header->width < 1 || $header->height < 1) {
            throw new PhotoRefused(PhotoRefused::DAMAGED);
        }

        return $header;
    }

    private static function jpeg(string $bytes): ?self
    {
        $width = $height = 0;
        $at = 2;
        $end = strlen($bytes);

        while ($at + 4 <= $end) {
            if ($bytes[$at] !== "\xFF") {
                return null;
            }

            $marker = ord($bytes[$at + 1]);

            if ($marker === 0xFF) {
                $at++; // a fill byte

                continue;
            }

            $length = self::uint($bytes, $at + 2, 2);

            // A start of frame: any of them but the tables (DHT, JPG, DAC) numbered among them.
            if ($marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                $height = self::uint($bytes, $at + 5, 2);
                $width = self::uint($bytes, $at + 7, 2);
            }

            if ($marker === 0xDA) {
                // In the scans an FF of data is always followed by 00, so FFD9 is the end of the image.
                return new self($width, $height, strpos($bytes, "\xFF\xD9", $at) !== false);
            }

            if ($length < 2) {
                return null;
            }

            $at += 2 + $length;
        }

        return $width > 0 ? new self($width, $height, false) : null;
    }

    /**
     * @throws PhotoRefused
     */
    private static function png(string $bytes): ?self
    {
        if (substr($bytes, 12, 4) !== 'IHDR') {
            return null;
        }

        $header = [self::uint($bytes, 16, 4), self::uint($bytes, 20, 4)];
        $at = 8;
        $end = strlen($bytes);

        while ($at + 12 <= $end) {
            $length = self::uint($bytes, $at, 4);
            $name = substr($bytes, $at + 4, 4);

            if ($name === 'acTL') {
                throw new PhotoRefused(PhotoRefused::NOT_A_PHOTO);
            }

            if ($at + 12 + $length > $end || crc32(substr($bytes, $at + 4, 4 + $length)) !== self::uint($bytes, $at + 8 + $length, 4)) {
                break;
            }

            if ($name === 'IEND') {
                return new self($header[0], $header[1], true);
            }

            $at += 12 + $length;
        }

        return new self($header[0], $header[1], false);
    }

    /**
     * @throws PhotoRefused
     */
    private static function webp(string $bytes): ?self
    {
        $chunk = substr($bytes, 12, 4);

        // VP8X, the extended header: its second flag is the animation's.
        if ($chunk === 'VP8X' && strlen($bytes) > 20 && (ord($bytes[20]) & 0x02) !== 0) {
            throw new PhotoRefused(PhotoRefused::NOT_A_PHOTO);
        }

        if (strlen($bytes) < 30) {
            return null;
        }

        [$width, $height] = match ($chunk) {
            'VP8X' => [self::uint24le($bytes, 24) + 1, self::uint24le($bytes, 27) + 1],
            'VP8 ' => [self::uint16le($bytes, 26) & 0x3FFF, self::uint16le($bytes, 28) & 0x3FFF],
            'VP8L' => [
                (self::uint16le($bytes, 21) & 0x3FFF) + 1,
                (((ord($bytes[24]) & 0x0F) << 10) | (ord($bytes[23]) << 2) | (ord($bytes[22]) >> 6)) + 1,
            ],
            default => [0, 0],
        };

        $riff = self::uint16le($bytes, 4) | (self::uint16le($bytes, 6) << 16);

        return new self($width, $height, 8 + $riff <= strlen($bytes));
    }

    /** The largest image the file says it holds (a phone's photo is a grid of tiles), and every box whole. */
    private static function heic(string $bytes): self
    {
        $width = $height = 0;
        $whole = true;

        foreach (self::boxes($bytes, 0, strlen($bytes), $whole) as [$name, $start, $end]) {
            if ($name !== 'meta') {
                continue;
            }

            $path = [[$start + 4, $end]];

            foreach (['iprp', 'ipco'] as $inside) {
                $next = [];

                foreach ($path as [$from, $to]) {
                    foreach (self::boxes($bytes, $from, $to, $whole) as [$child, $childStart, $childEnd]) {
                        if ($child === $inside) {
                            $next[] = [$childStart, $childEnd];
                        }
                    }
                }

                $path = $next;
            }

            foreach ($path as [$from, $to]) {
                foreach (self::boxes($bytes, $from, $to, $whole) as [$child, $childStart, $childEnd]) {
                    if ($child === 'ispe' && $childEnd - $childStart >= 12) {
                        $size = [self::uint($bytes, $childStart + 4, 4), self::uint($bytes, $childStart + 8, 4)];
                        $width = max($width, $size[0]);
                        $height = max($height, $size[1]);
                    }
                }
            }
        }

        return new self($width, $height, $whole);
    }

    /**
     * @return list<array{0: string, 1: int, 2: int}> each box's name, and where its content starts and ends
     */
    private static function boxes(string $bytes, int $at, int $end, bool &$whole): array
    {
        $boxes = [];

        while ($at + 8 <= $end) {
            $size = self::uint($bytes, $at, 4);
            $head = 8;

            if ($size === 1) {
                // A 64-bit size: no photo under the limit needs its high half.
                $size = self::uint($bytes, $at + 8, 4) === 0 ? self::uint($bytes, $at + 12, 4) : 0;
                $head = 16;
            } elseif ($size === 0) {
                $size = $end - $at;
            }

            if ($size < $head || $at + $size > $end) {
                $whole = false;

                break;
            }

            $boxes[] = [substr($bytes, $at + 4, 4), $at + $head, $at + $size];
            $at += $size;
        }

        return $boxes;
    }

    private static function uint(string $bytes, int $offset, int $length): int
    {
        $read = substr($bytes, $offset, $length);

        return strlen($read) === $length ? (int) hexdec(bin2hex($read)) : 0;
    }

    private static function uint16le(string $bytes, int $offset): int
    {
        return ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8);
    }

    private static function uint24le(string $bytes, int $offset): int
    {
        return self::uint16le($bytes, $offset) | (ord($bytes[$offset + 2]) << 16);
    }
}
