<?php

namespace App\Modules\Catalogue\Images;

/** What a photo's bytes say it is, with ImageMagick's name for the format. */
enum PhotoType: string
{
    case Jpeg = 'JPEG';
    case Png = 'PNG';
    case Webp = 'WEBP';
    case Heic = 'HEIC';

    /** The type by the file's first bytes, whatever its name says; null when it is none of the four. */
    public static function of(string $bytes): ?self
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::Jpeg,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::Png,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::Webp,
            substr($bytes, 4, 4) === 'ftyp' && self::isHeicBrand($bytes) => self::Heic,
            default => null,
        };
    }

    /** Still HEVC images only: not AVIF, not a video or an image sequence. */
    private static function isHeicBrand(string $bytes): bool
    {
        $length = min(256, self::uint32($bytes, 0));
        $major = substr($bytes, 8, 4);
        $brands = str_split(substr($bytes, 16, max(0, $length - 16)), 4);

        return in_array($major, ['heic', 'heix'], true)
            || ($major === 'mif1' && array_intersect(['heic', 'heix'], $brands) !== []);
    }

    private static function uint32(string $bytes, int $offset): int
    {
        $read = strlen($bytes) >= $offset + 4 ? unpack('N', $bytes, $offset) : false;

        return $read === false ? 0 : (int) $read[1];
    }
}
