<?php

declare(strict_types=1);

namespace Reklamova\Cms\Updates;

/** Przerwa techniczna na czas podmiany plików. Wygasa sama, żeby przerwana aktualizacja nie zablokowała strony. */
final class Maintenance
{
    public const PROBE_HEADER = 'X-Reklamova-Probe';
    private const MAX_AGE = 900;

    public function __construct(private array $container)
    {
    }

    /** @return string jednorazowy kod, z którym kontrola strony omija przerwę */
    public function enable(): string
    {
        $token = bin2hex(random_bytes(16));
        $directory = dirname($this->path());
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        if (@file_put_contents($this->path(), json_encode(['started_at' => time(), 'token' => $token])) === false) {
            throw new \RuntimeException('Cannot create maintenance lock file: ' . $this->path());
        }

        return $token;
    }

    public function disable(): void
    {
        @unlink($this->path());
    }

    /** Kontrola po aktualizacji. Serwer WWW trzyma stary kod w pamięci osobno od crona, więc czyści ją tutaj. */
    public function refreshForProbe(array $server): void
    {
        if (isset($server['HTTP_X_REKLAMOVA_PROBE']) && is_file($this->path()) && !$this->blocks($server) && function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    public function blocks(array $server): bool
    {
        if (!is_file($this->path())) {
            return false;
        }

        $state = json_decode((string) @file_get_contents($this->path()), true);
        if (!is_array($state) || time() - (int) ($state['started_at'] ?? 0) > self::MAX_AGE) {
            return false;
        }

        $token = (string) ($state['token'] ?? '');

        return $token === '' || !hash_equals($token, (string) ($server['HTTP_X_REKLAMOVA_PROBE'] ?? ''));
    }

    public function respond(): void
    {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Krótka przerwa techniczna</title>'
            . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;box-sizing:border-box;color:#14161a;font-family:Arial,sans-serif}main{max-width:480px}h1{font-size:28px;line-height:1.2;margin:0 0 12px}p{margin:0;line-height:1.6;color:#565d6b}</style>'
            . '</head><body><main><h1>Krótka przerwa techniczna</h1><p>Aktualizujemy stronę. Odśwież ją za minutę.</p></main></body></html>';
    }

    private function path(): string
    {
        return $this->container['storage_path'] . '/maintenance.lock';
    }
}
