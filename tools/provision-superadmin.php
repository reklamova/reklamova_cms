<?php

declare(strict_types=1);

/*
 * Creates or repairs the Reklamova super admin account in this installation.
 * It reads a password HASH (never a plain password) from STDIN, so one hash can
 * be used in every installation without the password leaving its owner.
 *
 *   php tools/provision-superadmin.php --email=ADDRESS --status
 *   php tools/provision-superadmin.php --email=ADDRESS --print-hash
 *   php tools/provision-superadmin.php --email=ADDRESS [--name=NAME] < hash
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/app/bootstrap.php';

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$options = getopt('', ['email:', 'name:', 'status', 'print-hash']);
$email = strtolower(trim((string) ($options['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $fail('Missing or invalid --email.');
}

$pdo = (new Reklamova\Cms\Database\ConnectionFactory($container))->make();
$find = $pdo->prepare('SELECT id, role, active, password_hash FROM cms_users WHERE LOWER(email) = ? LIMIT 1');
$find->execute([$email]);
$user = $find->fetch();

if (isset($options['status'])) {
    echo $user ? "FOUND role={$user['role']} active={$user['active']}\n" : "MISSING\n";
    exit(0);
}

if (isset($options['print-hash'])) {
    if (!$user) {
        $fail('MISSING');
    }
    echo $user['password_hash'] . "\n";
    exit(0);
}

$hash = trim((string) stream_get_contents(STDIN));
if (password_get_info($hash)['algo'] === null) {
    $fail('STDIN is not a password hash supported by this PHP.');
}

if ($user) {
    $pdo->prepare('UPDATE cms_users SET password_hash = ?, role = "super_admin", active = 1 WHERE id = ?')
        ->execute([$hash, $user['id']]);
    echo "UPDATED\n";
} else {
    $pdo->prepare('INSERT INTO cms_users (email, name, password_hash, role, active) VALUES (?, ?, ?, "super_admin", 1)')
        ->execute([$email, (string) ($options['name'] ?? 'Reklamova'), $hash]);
    echo "CREATED\n";
}
