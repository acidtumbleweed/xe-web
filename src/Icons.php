<?php

namespace App;

/**
 * A site's icon as a PNG for the window and the menu: decoding what sites serve (PNG, JPEG, GIF, WebP, BMP and
 * .ico files, which PHP's GD doesn't read: the biggest picture inside is taken apart here), fitting it into a square
 * of a standard icon size, and drawing a letter on the site's colour when a site has no icon worth using.
 */
final class Icons
{
    /** The sizes the hicolor icon theme looks in (a folder named for any other size is never found). */
    public const SIZES = [16, 22, 24, 32, 36, 48, 64, 72, 96, 128, 192, 256];
    /** Pixels GD is asked to decode at most (4000 × 4000: far bigger than any icon, and uncompressed in memory). */
    public const MAX_PIXELS = 16_000_000;

    public const FONTS = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
        '/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf',
        '/usr/share/fonts/noto/NotoSans-Bold.ttf',
    ];

    /** The bytes of an image file as a true-colour GD image with alpha, or null when they aren't one GD or the ICO reader understands. */
    public static function Decode(string $bytes): ?\GdImage
    {
        if (strlen($bytes) < 16)
            return null;
        if (str_starts_with($bytes, "\x00\x00\x01\x00") || str_starts_with($bytes, "\x00\x00\x02\x00"))
            return self::Ico($bytes);
        $size = @getimagesizefromstring($bytes);
        if (is_array($size) && (int)$size[0] * (int)$size[1] > self::MAX_PIXELS)
            return null;
        $im = @imagecreatefromstring($bytes);
        if ($im === false)
            return null;
        if (!imageistruecolor($im))
            imagepalettetotruecolor($im);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        return $im;
    }

    /** The image fitted into a transparent square: $size, or the biggest standard size not above its longer side (at most 256). */
    public static function Square(\GdImage $im, ?int $size = null): \GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        if ($size === null)
        {
            $size = 16;
            foreach (self::SIZES as $s)
                if ($s <= max($w, $h))
                    $size = $s;
        }
        $out = imagecreatetruecolor($size, $size);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, 0x7f000000);
        $scale = min($size / $w, $size / $h);
        $dw = max(1, (int)round($w * $scale));
        $dh = max(1, (int)round($h * $scale));
        imagecopyresampled($out, $im, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);
        return $out;
    }

    /** A 256 px icon: $letter on a rounded square of $color (#rrggbb), in white or near-black, whichever reads. */
    public static function Letter(string $letter, string $color): \GdImage
    {
        $size = 256;
        $im = imagecreatetruecolor($size, $size);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, 0x7f000000);
        [$r, $g, $b] = self::Rgb(self::Hex($color) ?? '#3b6fd6');
        $bg = imagecolorallocatealpha($im, $r, $g, $b, 0);
        $radius = 56;
        imagefilledrectangle($im, $radius, 0, $size - 1 - $radius, $size - 1, $bg);
        imagefilledrectangle($im, 0, $radius, $size - 1, $size - 1 - $radius, $bg);
        foreach ([[$radius, $radius], [$size - 1 - $radius, $radius], [$radius, $size - 1 - $radius], [$size - 1 - $radius, $size - 1 - $radius]] as [$cx, $cy])
            imagefilledellipse($im, $cx, $cy, $radius * 2, $radius * 2, $bg);
        $dark = self::Luminance($r, $g, $b) < 0.5;
        $fg = imagecolorallocatealpha($im, $dark ? 255 : 29, $dark ? 255 : 27, $dark ? 255 : 24, 0);
        $letter = mb_strtoupper(mb_substr(trim($letter), 0, 1)) ?: '?';
        imagealphablending($im, true);
        $font = self::Font();
        if ($font !== null && function_exists('imagettfbbox'))
        {
            $pt = 150;
            $box = imagettfbbox($pt, 0, $font, $letter);
            $tw = $box[2] - $box[0];
            $th = $box[1] - $box[7];
            if ($tw > 0 && $th > 0)
            {
                $x = (int)round(($size - $tw) / 2 - $box[0]);
                $y = (int)round(($size - $th) / 2 - $box[7]);
                imagettftext($im, $pt, 0, $x, $y, $fg, $font, $letter);
            }
        }
        else
        {
            // No TrueType font: GD's own biggest font, scaled up.
            $small = imagecreatetruecolor(9, 15);
            imagealphablending($small, false);
            imagesavealpha($small, true);
            imagefill($small, 0, 0, 0x7f000000);
            imagestring($small, 5, 0, 0, $letter, $fg);
            imagecopyresized($im, $small, 65, 48, 0, 0, 126, 160, 9, 15);
        }
        imagealphablending($im, false);
        return $im;
    }

    public static function Png(\GdImage $im): string
    {
        ob_start();
        imagepng($im, null, 6);
        return (string)ob_get_clean();
    }

    /** A colour for a site that names none: a hue from its host, deep enough for white text. */
    public static function Color(string $host): string
    {
        $hue = crc32(strtolower($host)) % 360;
        return self::Hsl($hue, 0.55, 0.42);
    }

    /** "#rgb" or "#rrggbb" (any case, spaces around) as "#rrggbb", else null. */
    public static function Hex(string $s): ?string
    {
        $s = strtolower(trim($s));
        if (preg_match('/^#([0-9a-f]{6})$/', $s))
            return $s;
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $s, $m))
            return "#$m[1]$m[1]$m[2]$m[2]$m[3]$m[3]";
        return null;
    }

    /** @return array{int, int, int} */
    public static function Rgb(string $hex): array
    {
        $hex = self::Hex($hex) ?? '#3b6fd6';
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    /** Relative luminance 0..1 (sRGB). */
    public static function Luminance(int $r, int $g, int $b): float
    {
        $lin = fn(int $c) => ($c / 255 <= 0.03928) ? $c / 255 / 12.92 : (($c / 255 + 0.055) / 1.055) ** 2.4;
        return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    }

    private static function Hsl(int $h, float $s, float $l): string
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (intdiv($h, 60))
        {
            0 => [$c, $x, 0],
            1 => [$x, $c, 0],
            2 => [0, $c, $x],
            3 => [0, $x, $c],
            4 => [$x, 0, $c],
            default => [$c, 0, $x],
        };
        return sprintf('#%02x%02x%02x', (int)round(($r + $m) * 255), (int)round(($g + $m) * 255), (int)round(($b + $m) * 255));
    }

    private static function Font(): ?string
    {
        foreach (self::FONTS as $f)
            if (is_file($f))
                return $f;
        return null;
    }

    /** An .ico file: its pictures from the biggest down, the first one that decodes (PNG inside, or a DIB). */
    private static function Ico(string $b): ?\GdImage
    {
        $count = self::U16($b, 4);
        if ($count < 1 || $count > 64)
            return null;
        $entries = [];
        for ($i = 0; $i < $count; $i++)
        {
            $o = 6 + $i * 16;
            if ($o + 16 > strlen($b))
                break;
            $w = ord($b[$o]) ?: 256;
            $h = ord($b[$o + 1]) ?: 256;
            $bpp = self::U16($b, $o + 6);
            $len = self::U32($b, $o + 8);
            $off = self::U32($b, $o + 12);
            if ($len < 16 || $off + $len > strlen($b))
                continue;
            $entries[] = [$w * $h, $bpp, $off, $len];
        }
        usort($entries, fn($x, $y) => [$y[0], $y[1]] <=> [$x[0], $x[1]]);
        foreach ($entries as [, , $off, $len])
        {
            $data = substr($b, $off, $len);
            $im = str_starts_with($data, "\x89PNG") ? self::Decode($data) : self::Dib($data);
            if ($im !== null)
                return $im;
        }
        return null;
    }

    /** A Windows bitmap as stored in an .ico (BITMAPINFOHEADER, palette, bottom-up XOR rows, then the 1-bit AND mask). */
    private static function Dib(string $d): ?\GdImage
    {
        if (strlen($d) < 40 || self::U32($d, 0) !== 40)
            return null;
        $w = self::I32($d, 4);
        $stored = abs(self::I32($d, 8));
        $bpp = self::U16($d, 14);
        if ($w < 1 || $w > 1024 || $stored < 1 || $stored > 2048 || self::U32($d, 16) !== 0 || !in_array($bpp, [1, 4, 8, 24, 32], true))
            return null;
        $used = self::U32($d, 32);
        $palette = [];
        $pos = 40;
        if ($bpp <= 8)
        {
            $n = $used > 0 ? min($used, 1 << $bpp) : (1 << $bpp);
            if ($pos + $n * 4 > strlen($d))
                return null;
            for ($i = 0; $i < $n; $i++)
            {
                $palette[] = [ord($d[$pos + 2]), ord($d[$pos + 1]), ord($d[$pos])];
                $pos += 4;
            }
        }
        $rowBytes = ((($w * $bpp) + 31) >> 5) << 2;
        $maskRow = (($w + 31) >> 5) << 2;
        // The height is stored doubled (picture + mask); a file that stores it once has no mask.
        $h = $stored >> 1;
        if ($h < 1 || $pos + $rowBytes * $h > strlen($d))
            $h = $stored;
        if ($pos + $rowBytes * $h > strlen($d))
            return null;
        $and = $pos + $rowBytes * $h;
        $hasMask = $and + $maskRow * $h <= strlen($d) && $h === $stored >> 1;
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $pixels = [];
        $anyAlpha = false;
        for ($y = 0; $y < $h; $y++)
        {
            $row = $pos + ($h - 1 - $y) * $rowBytes;
            for ($x = 0; $x < $w; $x++)
            {
                $a = 255;
                switch ($bpp)
                {
                    case 32:
                        $p = $row + $x * 4;
                        [$bl, $g, $r, $a] = [ord($d[$p]), ord($d[$p + 1]), ord($d[$p + 2]), ord($d[$p + 3])];
                        if ($a !== 0)
                            $anyAlpha = true;
                        break;
                    case 24:
                        $p = $row + $x * 3;
                        [$bl, $g, $r] = [ord($d[$p]), ord($d[$p + 1]), ord($d[$p + 2])];
                        break;
                    case 8:
                        [$r, $g, $bl] = $palette[ord($d[$row + $x])] ?? [0, 0, 0];
                        break;
                    case 4:
                        $byte = ord($d[$row + ($x >> 1)]);
                        [$r, $g, $bl] = $palette[($x & 1) ? $byte & 0xf : $byte >> 4] ?? [0, 0, 0];
                        break;
                    default:
                        $byte = ord($d[$row + ($x >> 3)]);
                        [$r, $g, $bl] = $palette[($byte >> (7 - ($x & 7))) & 1] ?? [0, 0, 0];
                }
                $pixels[$y][$x] = [$r, $g, $bl, $a];
            }
        }
        $useMask = $hasMask && ($bpp !== 32 || !$anyAlpha);
        for ($y = 0; $y < $h; $y++)
        {
            $maskPos = $and + ($h - 1 - $y) * $maskRow;
            foreach ($pixels[$y] as $x => [$r, $g, $bl, $a])
            {
                if ($bpp !== 32 || !$anyAlpha)
                    $a = 255;
                if ($useMask && (ord($d[$maskPos + ($x >> 3)]) >> (7 - ($x & 7))) & 1)
                    $a = 0;
                imagesetpixel($im, $x, $y, ((127 - ($a >> 1)) << 24) | ($r << 16) | ($g << 8) | $bl);
            }
        }
        return $im;
    }

    private static function U16(string $s, int $o): int
    {
        return strlen($s) >= $o + 2 ? (int)unpack('v', $s, $o)[1] : 0;
    }

    private static function U32(string $s, int $o): int
    {
        return strlen($s) >= $o + 4 ? (int)unpack('V', $s, $o)[1] : 0;
    }

    private static function I32(string $s, int $o): int
    {
        $v = self::U32($s, $o);
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }
}
