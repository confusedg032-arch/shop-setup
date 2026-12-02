<?php
declare(strict_types=1);

/** Test pictures made with GD. */
final class Img
{
    public static function photo(int $w, int $h, string $format = 'jpeg'): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 60; $i++) {
            imagefilledellipse($im, random_int(0, $w), random_int(0, $h), random_int(20, 300), random_int(20, 300), (int) imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        match ($format) {
            'png' => imagepng($im),
            'webp' => imagewebp($im, null, 80),
            default => imagejpeg($im, null, 90),
        };
        return (string) ob_get_clean();
    }

    /** Put a comment segment (COM) into a JPEG right after the SOI marker. */
    public static function jpegWithComment(string $jpeg, string $comment): string
    {
        $seg = "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment;
        return substr($jpeg, 0, 2) . $seg . substr($jpeg, 2);
    }

    /** A fake EXIF-like APP1 segment carrying a marker (what GPS data would look like to a byte search). */
    public static function jpegWithApp1(string $jpeg, string $payload): string
    {
        $body = "Exif\0\0" . $payload;
        $seg = "\xFF\xE1" . pack('n', strlen($body) + 2) . $body;
        return substr($jpeg, 0, 2) . $seg . substr($jpeg, 2);
    }

    public static function tmp(string $bytes, string $name = 'upload.jpg'): string
    {
        $p = sys_get_temp_dir() . '/' . bin2hex(random_bytes(6)) . '-' . $name;
        file_put_contents($p, $bytes);
        return $p;
    }
}
