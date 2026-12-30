<?php

declare(strict_types=1);

// Kontrola strony, przerwa techniczna i przywracanie kopii bez bazy danych.
spl_autoload_register(static function (string $class): void {
    require dirname(__DIR__) . '/app/core/' . str_replace('\\', '/', substr($class, strlen('Reklamova\\Cms\\'))) . '.php';
});

use Reklamova\Cms\Backup\BackupManager;
use Reklamova\Cms\Updates\Maintenance;
use Reklamova\Cms\Updates\Scheduler;
use Reklamova\Cms\Updates\SiteProbe;

$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
};

$root = sys_get_temp_dir() . '/rkv-update-' . bin2hex(random_bytes(4));
$container = ['root_path' => $root . '/cms', 'public_path' => $root . '/www', 'storage_path' => $root . '/cms/app/storage', 'config_path' => $root . '/cms/app/config', 'app_path' => $root . '/cms/app'];
foreach (['/cms/app/storage/backups/b1', '/cms/app/config', '/cms/app/core', '/www/assets/core'] as $directory) {
    mkdir($root . $directory, 0775, true);
}

$maintenance = new Maintenance($container);
$check(!$maintenance->blocks([]), 'strona działa bez przerwy');
$token = $maintenance->enable();
$check($maintenance->blocks([]), 'przerwa zatrzymuje gości');
$check($maintenance->blocks(['HTTP_X_REKLAMOVA_PROBE' => 'zly']), 'zły kod nie omija przerwy');
$check(!$maintenance->blocks(['HTTP_X_REKLAMOVA_PROBE' => $token]), 'kontrola omija przerwę');
file_put_contents($root . '/cms/app/storage/maintenance.lock', json_encode(['started_at' => time() - 1000, 'token' => 'x']));
$check(!$maintenance->blocks([]), 'stara przerwa wygasa');

$pages = ['a' => ['status' => 200, 'body' => '<html></html>'], 'b' => ['status' => 200, 'body' => '<html></html>'], 'c' => ['status' => 200, 'body' => '<html></html>']];
$probe = new SiteProbe($container, static function (string $url) use (&$pages): array {
    return $pages[$url];
});
$before = array_fill_keys(['a', 'b', 'c'], ['status' => 200, 'complete' => true]);
$check($probe->regressions($before, 't') === [], 'działające strony przechodzą');
$pages['a'] = ['status' => 500, 'body' => ''];
$pages['b'] = ['status' => 200, 'body' => '<html><b>Fatal error</b></html>'];
$pages['c'] = ['status' => 200, 'body' => '<html>ucięta'];
$check(count($probe->regressions($before, 't')) === 3, 'błąd 500, błąd PHP i ucięta strona są wykrywane');

$zip = new ZipArchive();
$zip->open($root . '/cms/app/storage/backups/b1/core-files.zip', ZipArchive::CREATE);
$zip->addFromString('app/core/A.php', 'stary');
$zip->addFromString('public/assets/core/a.css', 'stary');
$zip->close();
file_put_contents($root . '/cms/app/core/A.php', 'nowy');
file_put_contents($root . '/www/assets/core/a.css', 'nowy');
(new BackupManager($container))->restore('b1', false);
$check(file_get_contents($root . '/cms/app/core/A.php') === 'stary', 'kopia rdzenia wraca');
$check(file_get_contents($root . '/www/assets/core/a.css') === 'stary', 'pliki publiczne wracają do właściwego katalogu');
$check(!is_dir($root . '/cms/public'), 'kopia nie tworzy drugiego katalogu publicznego');

$scheduler = new Scheduler($container);
$check($scheduler->claim() && !$scheduler->claim(), 'jedno sprawdzenie na kilka godzin');

$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($items as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($root);
echo "PASS update safety\n";
