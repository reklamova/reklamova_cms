<?php
declare(strict_types=1);

namespace Reklamova\Cms\Support;

if (PHP_SAPI !== 'cli') { exit(1); }
$root = dirname(__DIR__) . '/app/core/Support/';
require $root . 'Config.php';
require $root . 'Mailer.php';

/** Zastępuje prawdziwą wysyłkę w tej przestrzeni nazw. */
function mail(string ...$args): bool { $GLOBALS['sent'] = $args; return true; }

$dir = sys_get_temp_dir() . '/rkv-mailer-' . bin2hex(random_bytes(4));
mkdir($dir);
$send = static function (string $url, array $mail) use ($dir): array {
    file_put_contents($dir . '/app.php', '<?php return ' . var_export(['url' => $url, 'name' => 'Test'], true) . ';');
    file_put_contents($dir . '/mail.php', '<?php return ' . var_export($mail, true) . ';');
    (new Mailer(['config_path' => $dir]))->send('klient@example.test', 'Zażółć', 'Treść');
    return $GLOBALS['sent'];
};
$check = static function (bool $ok, string $test): void { if (!$ok) { throw new \RuntimeException($test); } };
$own = $send('https://www.firma.test', ['from' => 'biuro@firma.test', 'from_name' => 'Firma']);
$check(($own[4] ?? '') === '-fbiuro@firma.test', 'own domain sender');
$check(str_starts_with($own[1], '=?UTF-8?B?') && str_contains($own[3], 'From: Firma <'), 'header encoding');
$check(!isset($send('https://firma.test', ['from' => 'biuro@inna.test'])[4]), 'foreign domain');
$check(!isset($send('https://firma.test', [])[4]), 'default address');
array_map('unlink', glob($dir . '/*'));
rmdir($dir);
echo "Mailer: OK\n";
