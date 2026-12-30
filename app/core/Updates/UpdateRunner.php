<?php

declare(strict_types=1);

namespace Reklamova\Cms\Updates;

use RuntimeException;

/** Jedna droga aktualizacji dla przycisku w panelu i dla automatu. */
final class UpdateRunner
{
    private UpdateClient $client;

    public function __construct(private array $container, ?UpdateClient $client = null)
    {
        $this->client = $client ?? new UpdateClient($container);
    }

    public function dryRun(array $check): array
    {
        [$zipPath, $package] = $this->fetch($check);
        try {
            return (new Updater($this->container))->dryRun($zipPath, $package);
        } finally {
            @unlink($zipPath);
        }
    }

    public function apply(array $check, bool $automatic = false): array
    {
        $offer = $this->offer($check);
        $context = ['package' => $offer, 'automatic' => $automatic];
        $this->client->report('update-started', $context);
        try {
            [$zipPath, $package] = $this->fetch($check);
            try {
                $result = (new Updater($this->container))->apply($zipPath, $package, $automatic);
            } finally {
                @unlink($zipPath);
            }
        } catch (\Throwable $exception) {
            $this->client->report('update-failed', $context + ['error' => $exception->getMessage()]);
            throw $exception;
        }
        $this->client->report('update-finished', $context + ['result' => $result]);

        return $result;
    }

    /** Automat rusza tylko na wyraźny sygnał serwera i nie ponawia wersji, która się tu nie udała. */
    public function applyAutomatically(array $check): ?array
    {
        $body = $check['body'] ?? [];
        if (empty($body['update_available']) || empty($body['auto_update'])) {
            return null;
        }

        $id = (string) ($body['package']['id'] ?? '');
        $failedPath = $this->container['storage_path'] . '/update-auto-failed.json';
        $failed = is_file($failedPath) ? json_decode((string) file_get_contents($failedPath), true) : [];
        if ($id === '' || (is_array($failed) && isset($failed[$id]))) {
            return null;
        }

        try {
            return $this->apply($check, true);
        } catch (\Throwable $exception) {
            self::rememberFailure($this->container, $id, $exception->getMessage());
            throw $exception;
        }
    }

    public static function rememberFailure(array $container, string $packageId, string $error): void
    {
        if ($packageId === '') {
            return;
        }
        $path = $container['storage_path'] . '/update-auto-failed.json';
        $failed = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        $failed = is_array($failed) ? $failed : [];
        $failed[$packageId] = ['at' => date(DATE_ATOM), 'error' => $error];
        @file_put_contents($path, json_encode($failed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** @return array{0:string, 1:array} */
    private function fetch(array $check): array
    {
        $package = $this->offer($check);
        $zipPath = $this->client->downloadPackage($package);
        try {
            $trustedKeys = require $this->container['app_path'] . '/core/Updates/trusted_keys.php';
            $channel = $this->client->localStatus()['update_channel'] ?? 'stable';
            $manifest = (new PackageVerifier((string) ($trustedKeys[$channel] ?? '')))->verify(
                $zipPath,
                (string) ($package['sha256'] ?? ''),
                (string) ($package['signature'] ?? '')
            );
        } catch (\Throwable $exception) {
            @unlink($zipPath);
            throw $exception;
        }

        return [$zipPath, array_merge($package, $manifest)];
    }

    private function offer(array $check): array
    {
        $package = $check['body']['package'] ?? null;
        if (empty($check['body']['update_available']) || !is_array($package)) {
            throw new RuntimeException('Brak dostępnej aktualizacji dla tej instalacji.');
        }

        return $package;
    }
}
