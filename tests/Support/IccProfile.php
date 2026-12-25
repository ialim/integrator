<?php

namespace Tests\Support;

/**
 * A matrix-and-curve RGB display profile (ICC v2), built from its D50
 * primaries with the sRGB tone curve. It made the repository's sRGB profile
 * (app/Modules/Catalogue/Images/Profiles/sRGB.icc), which a test checks
 * against it, and it makes a Display P3 profile for the photo fixtures.
 */
final class IccProfile
{
    /** sRGB's primaries, adapted to D50 (Bradford), as the ICC's own sRGB profile gives them. */
    public const SRGB = [[0.4360747, 0.2225045, 0.0139322], [0.3850649, 0.7168786, 0.0971045], [0.1430804, 0.0606169, 0.7141733]];

    /** Display P3's primaries, adapted to D50 (Bradford). */
    public const DISPLAY_P3 = [[0.515102, 0.241182, -0.001049], [0.291965, 0.692236, 0.041882], [0.157153, 0.066582, 0.784378]];

    private const D50 = [0.9642, 1.0, 0.8249];

    /**
     * @param  array{0: array{float, float, float}, 1: array{float, float, float}, 2: array{float, float, float}}  $primaries  red, green and blue, each as XYZ
     */
    public static function build(string $name, array $primaries): string
    {
        $curve = '';

        for ($i = 0; $i < 1024; $i++) {
            $v = $i / 1023;
            $linear = $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            $curve .= pack('n', (int) round($linear * 65535));
        }

        $trc = 'curv'.pack('NN', 0, 1024).$curve;
        $tags = [
            'desc' => 'desc'.pack('NN', 0, strlen($name) + 1).$name."\0".pack('NNnC', 0, 0, 0, 0).str_repeat("\0", 67),
            'cprt' => 'text'.pack('N', 0)."No copyright, use freely\0",
            'wtpt' => self::xyz(self::D50),
            'rXYZ' => self::xyz($primaries[0]),
            'gXYZ' => self::xyz($primaries[1]),
            'bXYZ' => self::xyz($primaries[2]),
            'rTRC' => $trc,
        ];
        $shared = ['gTRC' => 'rTRC', 'bTRC' => 'rTRC'];

        $count = count($tags) + count($shared);
        $offset = 128 + 4 + 12 * $count;
        $table = '';
        $data = '';
        $at = [];

        foreach ($tags as $signature => $bytes) {
            $at[$signature] = [$offset + strlen($data), strlen($bytes)];
            $data .= $bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
        }

        foreach ([...array_keys($tags), ...array_keys($shared)] as $signature) {
            [$start, $length] = $at[$shared[$signature] ?? $signature];
            $table .= $signature.pack('NN', $start, $length);
        }

        $size = $offset + strlen($data);
        $header = pack('N', $size).str_repeat("\0", 4).pack('N', 0x02100000).'mntrRGB XYZ '
            .pack('nnnnnn', 2026, 1, 1, 0, 0, 0).'acsp'.str_repeat("\0", 24).pack('N', 0)
            .substr(self::xyz(self::D50), 8).str_repeat("\0", 48);

        return $header.pack('N', $count).$table.$data;
    }

    /** @param  array{float, float, float}  $xyz */
    private static function xyz(array $xyz): string
    {
        return 'XYZ '.pack('N', 0).implode('', array_map(fn (float $v): string => pack('N', (int) round($v * 65536) & 0xFFFFFFFF), $xyz));
    }
}
