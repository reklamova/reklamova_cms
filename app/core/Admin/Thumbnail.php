<?php
declare(strict_types=1);
namespace Reklamova\Cms\Admin;

/** Małe wersje zdjęć dla panelu. Oryginały z aparatu mają po kilka MB i spowalniają listy. */
final class Thumbnail
{
    private const WIDTHS = [480, 1200];

    /** Adres miniatury. Plik, którego nie zmniejszamy (np. SVG albo z innej domeny), zostaje bez zmian. */
    public static function url(string $image, int $width = 480): string
    {
        return preg_match('~^/(?:uploads|assets)/[^?#\\\\]+\.(?:jpe?g|png|webp)$~iD', $image) && !str_contains($image, '..')
            ? '/admin/thumb?' . http_build_query(['src' => rawurldecode($image), 'w' => $width])
            : $image;
    }

    /** Wysyła miniaturę. Tworzy ją raz, przy pierwszym wyświetleniu. */
    public static function send(string $public, string $storage): void
    {
        $src = is_string($_GET['src'] ?? null) ? $_GET['src'] : '';
        $width = (int) ($_GET['w'] ?? 0);
        $file = self::source($public, $src);
        if ($file === null || !in_array($width, self::WIDTHS, true)) {
            http_response_code(404);
            header('Cache-Control: no-store');
            return;
        }
        // Sesja nie może blokować pozostałych miniatur na ekranie.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header_remove('Pragma');
        header_remove('Expires');
        header('Cache-Control: private, max-age=604800');
        $target = $storage . '/thumbs/' . hash('sha256', $file . '|' . filemtime($file) . '|' . filesize($file) . '|' . $width) . '.webp';
        if (!is_file($target) && !self::create($file, $target, $width)) {
            header('Location: ' . implode('/', array_map('rawurlencode', explode('/', $src))), true, 302);
            return;
        }
        header('Content-Type: image/webp');
        header('Content-Length: ' . filesize($target));
        header('X-Content-Type-Options: nosniff');
        readfile($target);
    }

    private static function source(string $public, string $src): ?string
    {
        if (!preg_match('~^/(uploads|assets)/[^\x00\\\\]+\.(?:jpe?g|png|webp)$~iD', $src, $match)) {
            return null;
        }
        $root = realpath($public . '/' . $match[1]);
        $file = realpath($public . $src);
        return $root && $file && is_file($file) && str_starts_with($file, $root . DIRECTORY_SEPARATOR) ? $file : null;
    }

    private static function create(string $file, string $target, int $width): bool
    {
        if (!function_exists('imagewebp') || !is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            return false;
        }
        // Po jednym zdjęciu naraz: kilka dużych plików jednocześnie wyczerpałoby pamięć hostingu.
        $lock = @fopen(dirname($target) . '/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            return false;
        }
        try {
            clearstatcache(true, $target);
            return is_file($target) || self::resize($file, $target, $width);
        } catch (\Throwable) {
            return false;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function resize(string $file, string $target, int $width): bool
    {
        $info = @getimagesize($file);
        if (!$info || $info[0] < 1 || $info[1] < 1 || !self::fits($info[0] * $info[1])) {
            return false;
        }
        $image = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file),
            default => false,
        };
        if (!$image) {
            return false;
        }
        // Zdjęcie pionowe z telefonu bywa zapisane bokiem z informacją o obrocie.
        $turn = $info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? (int) ((@exif_read_data($file) ?: [])['Orientation'] ?? 1) : 1;
        $side = in_array($turn, [5, 6, 7, 8], true);
        $scale = min(1, $width / ($side ? $info[1] : $info[0]));
        $w = max(1, (int) round($info[0] * $scale));
        $h = max(1, (int) round($info[1] * $scale));
        $small = imagecreatetruecolor($w, $h);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        unset($image);
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$turn] ?? 0;
        if ($angle) {
            $small = imagerotate($small, $angle, 0);
        }
        if (in_array($turn, [2, 4, 5, 7], true)) {
            imageflip($small, IMG_FLIP_HORIZONTAL);
        }
        $temporary = $target . '.' . bin2hex(random_bytes(4));
        if (!@imagewebp($small, $temporary, 80) || !@filesize($temporary) || !@rename($temporary, $target)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }

    private static function fits(int $pixels): bool
    {
        $limit = function_exists('ini_parse_quantity') ? ini_parse_quantity((string) ini_get('memory_limit')) : 128 * 1048576;
        return $limit <= 0 || $pixels * 5 + 16 * 1048576 < $limit - memory_get_usage(true);
    }
}
