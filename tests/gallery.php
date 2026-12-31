<?php
declare(strict_types=1);
require __DIR__ . '/../app/core/Admin/Thumbnail.php';
use Reklamova\Cms\Admin\Thumbnail;

$check = static function (bool $ok, string $name): void { if (!$ok) { fwrite(STDERR, "FAIL: $name\n"); exit(1); } };
$check(Thumbnail::url('/uploads/a b.jpg') === '/admin/thumb?src=%2Fuploads%2Fa+b.jpg&w=480', 'miniatura z biblioteki');
foreach (['/uploads/logo.svg', 'https://example.test/a.jpg', '//example.test/uploads/a.jpg', '/uploads/../app/a.jpg', ''] as $path) {
    $check(Thumbnail::url($path) === $path, 'bez zmian: ' . $path);
}
$root = sys_get_temp_dir() . '/rkv-thumb-' . bin2hex(random_bytes(4));
mkdir($root . '/public/uploads', 0755, true);
mkdir($root . '/storage');
if (function_exists('imagewebp')) {
    imagejpeg(imagecreatetruecolor(1600, 1200), $root . '/public/uploads/a.jpg');
    copy($root . '/public/uploads/a.jpg', $root . '/public/tajne.jpg');
    $send = static function (string $src, string $width = '480') use ($root): string {
        $_GET = ['src' => $src, 'w' => $width];
        ob_start();
        Thumbnail::send($root . '/public', $root . '/storage');
        return (string) ob_get_clean();
    };
    $image = $send('/uploads/a.jpg');
    $check((getimagesizefromstring($image) ?: [0])[0] === 480, 'szerokość 480');
    $check($send('/uploads/../tajne.jpg') === '' && $send('/tajne.jpg') === '' && $send('/uploads/a.jpg', '99') === '', 'tylko dozwolone pliki i rozmiary');
}
// Formularz modułu może mieć własne pole „gallery” ze zdjęciami i nie może trafić do ekranu zdjęć.
require __DIR__ . '/../app/core/Admin/PhotoGallery.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['title' => 'Kuchnia', 'gallery' => '["/uploads/a.jpg"]'];
$check(!\Reklamova\Cms\Admin\PhotoGallery::requested(), 'pole gallery w formularzu modułu');
$_POST = ['gallery_action' => 'visible'];
$check(\Reklamova\Cms\Admin\PhotoGallery::requested(), 'działanie ekranu zdjęć');
echo "OK\n";
