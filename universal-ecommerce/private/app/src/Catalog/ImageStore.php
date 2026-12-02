<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Http\ApiException;

/**
 * Turns an uploaded file into three safe web images on disk. No database here.
 *
 *  - The file type comes from the bytes (getimagesize + finfo), never from the name or the browser's type.
 *  - Allowed: JPEG, PNG, WebP. At most 5 MB and 6000 px on the longest side.
 *  - Every image is decoded and re-encoded, which drops EXIF, GPS, comments and anything hidden after the image data.
 *  - Three sizes: 1600, 800 and 400 px wide (never enlarged), WebP quality 82. JPEG when this PHP has no WebP.
 *  - Random file names; the original name is never used. Stored in uploads/products/<year>/<month>/ (task 14: store($tmp, 'content') uses uploads/content/).
 */
final class ImageStore
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_SIDE = 6000;
    public const SIZES = ['large' => 1600, 'medium' => 800, 'thumb' => 400];
    public const WEBP_QUALITY = 82;
    public const JPEG_QUALITY = 85;
    public const SITE_MAX_WIDTH = 600;
    private const SITE_PATH_RE = '~^site/[a-f0-9]{32}-600\.(webp|jpg)$~D';
    private const PATH_RE = '~^(?:products/\d{4}/\d{2}|content)/[a-f0-9]{32}-(1600|800|400)\.(webp|jpg)$~D';

    public function __construct(private string $root)
    {
    }

    /** uploads/ folder: public_html/uploads next to private/ (or inside public_html when private/ was put there). */
    public static function make(): self
    {
        $base = dirname(PRIVATE_PATH);
        $root = basename($base) === 'public_html' ? $base . '/uploads' : $base . '/public_html/uploads';
        return new self($root);
    }

    public function root(): string
    {
        return $this->root;
    }

    public static function webpAvailable(): bool
    {
        if (!function_exists('imagewebp')) {
            return false;
        }
        $i = function_exists('gd_info') ? gd_info() : [];
        return !empty($i['WebP Support']);
    }

    public static function isStoredPath(string $path): bool
    {
        return preg_match(self::PATH_RE, $path) === 1;
    }

    /**
     * @param string $tmpPath uploaded file on disk
     * @return array{path_large:string,path_medium:string,path_thumb:string,width:int,height:int}
     * @throws ApiException 422 for a bad file, 507 disk full, 500 folder problems
     */
    public function store(string $tmpPath, string $folder = 'products'): array
    {
        $info = $this->inspect($tmpPath);
        [$w, $h, $type] = $info;

        $this->ensureMemory($w, $h);
        $data = @file_get_contents($tmpPath);
        $src = $data === false ? false : @imagecreatefromstring($data);
        unset($data);
        if ($src === false) {
            throw self::bad('This file is damaged or is not a real image. Try saving it again as JPEG, PNG or WebP.');
        }
        try {
            if ($type === IMAGETYPE_JPEG) {
                $src = $this->orient($src, $tmpPath);
            }
            $sw = imagesx($src);
            $sh = imagesy($src);
            $webp = self::webpAvailable();
            $ext = $webp ? 'webp' : 'jpg';

            $dir = $this->targetDir($folder);
            $this->checkDisk($dir, (int) filesize($tmpPath));
            $name = $this->randomName($dir, $ext);

            $written = [];
            $out = [];
            try {
                foreach (self::SIZES as $label => $target) {
                    $tw = min($target, $sw);
                    $th = max(1, (int) round($sh * ($tw / $sw)));
                    $img = $this->resize($src, $sw, $sh, $tw, $th, !$webp);
                    $file = "$dir/$name-$target.$ext";
                    $ok = $webp ? @imagewebp($img, $file, self::WEBP_QUALITY) : @imagejpeg($img, $file, self::JPEG_QUALITY);
                    unset($img);
                    if ($ok) {
                        $written[] = $file;
                    }
                    if (!$ok || !is_file($file) || (int) filesize($file) < 1) {
                        if (is_file($file)) {
                            $written[] = $file;
                        }
                        $this->failWrite($dir);
                    }
                    @chmod($file, 0644);
                    $out['path_' . $label] = $this->relative($file);
                    if ($label === 'large') {
                        $out['width'] = $tw;
                        $out['height'] = $th;
                    }
                }
            } catch (\Throwable $e) {
                $this->unlinkAll($written);
                throw $e;
            }
            return $out;
        } finally {
            unset($src);
        }
    }

    /** Remove stored files. Returns the paths that could not be removed. Unsafe paths are ignored. */
    public function delete(array $relativePaths): array
    {
        $failed = [];
        foreach ($relativePaths as $rel) {
            if (!is_string($rel) || !self::isStoredPath($rel)) {
                continue;
            }
            $file = $this->root . '/' . $rel;
            if (is_file($file) && !@unlink($file)) {
                $failed[] = $rel;
            }
        }
        return $failed;
    }

    /**
     * Shop logo (task 07): same checks as store() (type from the bytes, decode and re-encode, random name), one size, at most
     * SITE_MAX_WIDTH px wide, never enlarged. Saved in uploads/site/. WebP, or JPEG when this PHP has no WebP.
     * @return array{path:string,width:int,height:int} path is relative to uploads/
     */
    public function storeSite(string $tmpPath): array
    {
        [$w, $h, $type] = $this->inspect($tmpPath);
        $this->ensureMemory($w, $h);
        $data = @file_get_contents($tmpPath);
        $src = $data === false ? false : @imagecreatefromstring($data);
        unset($data);
        if ($src === false) {
            throw self::bad('This file is damaged or is not a real image. Try saving it again as JPEG, PNG or WebP.');
        }
        try {
            if ($type === IMAGETYPE_JPEG) {
                $src = $this->orient($src, $tmpPath);
            }
            $sw = imagesx($src);
            $sh = imagesy($src);
            $webp = self::webpAvailable();
            $ext = $webp ? 'webp' : 'jpg';
            $dir = $this->root . '/site';
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new ApiException(500, 'storage_unavailable', 'The picture folder could not be created. Ask your host to make public_html/uploads writable.');
            }
            if (!is_writable($dir)) {
                throw new ApiException(500, 'storage_unavailable', 'The picture folder is not writable. Ask your host to make public_html/uploads writable.');
            }
            $this->checkDisk($dir, (int) filesize($tmpPath));
            $name = $this->randomName($dir, $ext, '600');
            $tw = min(self::SITE_MAX_WIDTH, $sw);
            $th = max(1, (int) round($sh * ($tw / $sw)));
            $img = $this->resize($src, $sw, $sh, $tw, $th, !$webp);
            $file = "$dir/$name-600.$ext";
            $ok = $webp ? @imagewebp($img, $file, self::WEBP_QUALITY) : @imagejpeg($img, $file, self::JPEG_QUALITY);
            unset($img);
            if (!$ok || !is_file($file) || (int) filesize($file) < 1) {
                if (is_file($file)) {
                    @unlink($file);
                }
                $this->failWrite($dir);
            }
            @chmod($file, 0644);
            return ['path' => $this->relative($file), 'width' => $tw, 'height' => $th];
        } finally {
            unset($src);
        }
    }

    public static function isSitePath(string $path): bool
    {
        return preg_match(self::SITE_PATH_RE, $path) === 1;
    }

    /** Remove one logo file. Paths that do not look like ones we made are ignored. Returns false when a real file could not be removed. */
    public function deleteSite(string $relativePath): bool
    {
        if (!self::isSitePath($relativePath)) {
            return true;
        }
        $file = $this->root . '/' . $relativePath;
        return !is_file($file) || @unlink($file);
    }

    // ---- internals ----------------------------------------------------------------------------------------

    /** @return array{0:int,1:int,2:int} width, height, IMAGETYPE_* */
    private function inspect(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw self::bad('The file could not be read. Please try again.');
        }
        $size = (int) filesize($path);
        if ($size < 1) {
            throw self::bad('The file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            throw self::bad('This photo is larger than 5 MB. Make it smaller and try again.');
        }
        $info = @getimagesize($path);
        $allowed = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
        if ($info === false || !isset($allowed[$info[2]])) {
            throw self::bad('Only JPEG, PNG or WebP photos are allowed.');
        }
        if (function_exists('finfo_open')) {
            $f = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $f ? (string) finfo_file($f, $path) : '';
            if ($f) {
                finfo_close($f);
            }
            if ($mime !== $allowed[$info[2]]) {
                throw self::bad('Only JPEG, PNG or WebP photos are allowed.');
            }
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 1 || $h < 1) {
            throw self::bad('This image has no size. Try another file.');
        }
        if (max($w, $h) > self::MAX_SIDE) {
            throw self::bad('This photo is too big (over ' . self::MAX_SIDE . ' px on the longest side). Make it smaller and try again.');
        }
        return [$w, $h, (int) $info[2]];
    }

    /** Decoding needs about 4 bytes per pixel plus copies. Refuse early instead of crashing the request. */
    private function ensureMemory(int $w, int $h): void
    {
        $need = (int) ($w * $h * 4 * 2.2) + 32 * 1048576;
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit < 0) {
            return; // unlimited
        }
        $free = $limit - memory_get_usage(true);
        if ($need <= $free) {
            return;
        }
        @ini_set('memory_limit', (string) (memory_get_usage(true) + $need));
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit >= 0 && $limit - memory_get_usage(true) < $need) {
            throw self::bad('This photo is too large for this server to process. Resize it to about 3000 px wide and try again.');
        }
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private function orient(\GdImage $img, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($path);
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $r = match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => null,
        };
        if ($r instanceof \GdImage) {
            return $r;
        }
        if ($o === 2) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        } elseif ($o === 4) {
            imageflip($img, IMG_FLIP_VERTICAL);
        }
        return $img;
    }

    private function resize(\GdImage $src, int $sw, int $sh, int $tw, int $th, bool $flattenOnWhite): \GdImage
    {
        $dst = imagecreatetruecolor($tw, $th);
        if ($dst === false) {
            throw self::bad('Not enough memory to process this photo. Try a smaller one.');
        }
        if ($flattenOnWhite) {
            // JPEG has no transparency: paint white, then draw the picture over it.
            imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
            imagealphablending($dst, true);
        } else {
            // WebP keeps transparency: start fully transparent and copy alpha as is.
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, (int) imagecolorallocatealpha($dst, 255, 255, 255, 127));
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
        return $dst;
    }

    private function targetDir(string $folder = 'products'): string
    {
        $dir = $folder === 'content' ? $this->root . '/content' : $this->root . '/products/' . gmdate('Y') . '/' . gmdate('m');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException(500, 'storage_unavailable', 'The photo folder could not be created. Ask your host to make public_html/uploads writable.');
        }
        if (!is_writable($dir)) {
            throw new ApiException(500, 'storage_unavailable', 'The photo folder is not writable. Ask your host to make public_html/uploads writable.');
        }
        return $dir;
    }

    private function checkDisk(string $dir, int $uploadSize): void
    {
        $free = @disk_free_space($dir);
        if ($free !== false && $free < max(4 * 1048576, $uploadSize * 4)) {
            throw new ApiException(507, 'storage_full', 'The server is out of disk space, so the photo was not saved. Free some space or ask your host.');
        }
    }

    private function failWrite(string $dir): never
    {
        $free = @disk_free_space($dir);
        if ($free !== false && $free < 1048576) {
            throw new ApiException(507, 'storage_full', 'The server ran out of disk space while saving the photo. Nothing was kept. Free some space or ask your host.');
        }
        throw new ApiException(500, 'storage_unavailable', 'The photo could not be written to disk. Ask your host to check the permissions of public_html/uploads.');
    }

    private function randomName(string $dir, string $ext, string $size = '1600'): string
    {
        for ($i = 0; $i < 5; $i++) {
            $name = bin2hex(random_bytes(16));
            if (!is_file("$dir/$name-$size.$ext")) {
                return $name;
            }
        }
        throw new ApiException(500, 'server_error', 'Could not choose a file name. Try again.');
    }

    private function relative(string $file): string
    {
        return ltrim(substr($file, strlen($this->root)), '/');
    }

    private function unlinkAll(array $files): void
    {
        foreach ($files as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    private static function bad(string $msg): ApiException
    {
        return new ApiException(422, 'validation_failed', $msg, ['image' => $msg]);
    }
}
