<?php

declare(strict_types=1);

namespace Reklamova\Cms\Updates;

use Reklamova\Cms\Backup\BackupManager;
use Reklamova\Cms\Database\ConnectionFactory;
use Reklamova\Cms\Database\Migrator;
use Reklamova\Cms\Health\HealthCheck;
use RuntimeException;
use ZipArchive;

final class Updater
{
    private const PROTECTED_PATHS = [
        'app/config',
        'app/themes',
        'app/modules/custom',
        'public/uploads',
        'app/storage/backups',
        'app/storage/logs',
    ];

    private const ALLOWED_PROTECTED_FILES = [
        'app/config/placements.example.php',
    ];

    private const STALE_AFTER = 900;

    /** @var array{backup_id?:string, log_id?:?int, package_id?:string, added?:string[], migrating?:bool} */
    private array $state = [];

    public function __construct(private array $container, private ?SiteProbe $probe = null)
    {
    }

    /**
     * @param bool $automatic automat wymaga działającej kontroli strony, człowiek może zaktualizować bez niej
     */
    public function apply(string $zipPath, array $package, bool $automatic = false): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $this->recoverInterrupted();

        $lock = $this->container['storage_path'] . '/update.lock';
        $this->ensureDirectory(dirname($lock));
        $handle = @fopen($lock, 'x');
        if ($handle === false) {
            throw new RuntimeException('Another update is already running.');
        }
        fwrite($handle, date(DATE_ATOM));
        fclose($handle);

        $maintenance = new Maintenance($this->container);
        $logId = $this->startUpdateLog($package);
        $stagingPath = null;
        $finished = false;
        // Przekroczony limit czasu lub pamięci omija catch, więc strona wraca do kopii tutaj.
        register_shutdown_function(function () use (&$finished): void {
            if (!$finished) {
                $this->recoverInterrupted(true);
            }
        });

        try {
            $this->assertRequirements($package);
            $stagingPath = $this->extractToStaging($zipPath);
            $this->assertProtectedPathsAreClean($stagingPath);
            $probe = $this->probe ?? new SiteProbe($this->container);
            $baseline = $probe->baseline();
            if ($automatic && $baseline === []) {
                throw new RuntimeException('Nie można otworzyć strony przed aktualizacją, więc automat jej nie rusza.');
            }

            $backupId = (new BackupManager($this->container))->createPreUpdateBackup($this->container['cms_version']);
            $this->state = ['backup_id' => $backupId, 'log_id' => $logId, 'package_id' => (string) ($package['id'] ?? $package['package_id'] ?? ''), 'added' => [], 'migrating' => false];
            $this->saveState();
            $token = $maintenance->enable();
            $this->copyCoreFiles($stagingPath, $package);
            $this->resetOpcache();

            $this->state['migrating'] = true;
            $this->saveState();
            $migrator = new Migrator($this->container);
            $migrator->runCoreMigrations();
            $migrator->runActiveModuleMigrations();
            $this->clearCache();

            $health = (new HealthCheck($this->container))->run();
            if (!$health['php']['supported']) {
                throw new RuntimeException('Health check failed after update.');
            }
            $broken = $probe->regressions($baseline, $token);
            if ($broken !== []) {
                throw new RuntimeException('Po aktualizacji przestały działać: ' . implode(', ', $broken));
            }

            @unlink($this->statePath());
            $maintenance->disable();
            $this->finishUpdateLog($logId, 'updated', $backupId);

            return ['status' => 'updated', 'backup_id' => $backupId, 'package' => $package['package_id'] ?? null, 'checked_pages' => count($baseline)];
        } catch (\Throwable $exception) {
            $backupId = $this->state['backup_id'] ?? null;
            $this->rollback();
            $this->finishUpdateLog($logId, 'failed', $backupId, $exception->getMessage());
            throw $exception;
        } finally {
            $finished = true;
            if ($stagingPath !== null) {
                $this->removeStaging($stagingPath);
            }
            @unlink($lock);
        }
    }

    /** Przywraca stronę po aktualizacji, której proces został przerwany. Wywołuje to też cron. */
    public function recoverInterrupted(bool $now = false): bool
    {
        $lock = $this->container['storage_path'] . '/update.lock';
        if (!$now && is_file($lock) && time() - (int) filemtime($lock) < self::STALE_AFTER) {
            return false;
        }

        $guard = @fopen($this->container['storage_path'] . '/update-recover.lock', 'c');
        if (!$now && $guard !== false && !flock($guard, LOCK_EX | LOCK_NB)) {
            return false;
        }

        $state = is_file($this->statePath()) ? json_decode((string) file_get_contents($this->statePath()), true) : null;
        if (is_array($state) && !empty($state['backup_id'])) {
            $this->state = $state;
            $this->rollback();
            $this->finishUpdateLog(isset($state['log_id']) ? (int) $state['log_id'] : null, 'failed', (string) $state['backup_id'], 'Aktualizacja została przerwana. Przywrócono poprzednią wersję.');
            @unlink($lock);
            $packageId = (string) ($state['package_id'] ?? '');
            UpdateRunner::rememberFailure($this->container, $packageId, 'Aktualizacja została przerwana.');
            (new UpdateClient($this->container))->report('update-failed', ['package' => ['id' => $packageId], 'error' => 'Aktualizacja została przerwana.']);

            return true;
        }
        @unlink($lock);

        return false;
    }

    private function rollback(): void
    {
        if (!empty($this->state['backup_id'])) {
            foreach ($this->state['added'] ?? [] as $relative) {
                @unlink($this->targetPath((string) $relative));
            }
            // Baza wraca tylko wtedy, gdy mogły ją zmienić migracje. Inaczej zostają nowe zapytania i treści.
            (new BackupManager($this->container))->restore((string) $this->state['backup_id'], !empty($this->state['migrating']));
            $this->resetOpcache();
            $this->clearCache();
        }
        $this->state = [];
        @unlink($this->statePath());
        (new Maintenance($this->container))->disable();
    }

    private function assertRequirements(array $package): void
    {
        $required = (string) ($package['requires']['php'] ?? '');
        if (preg_match('/^>=\s*([0-9.]+)$/', $required, $match) && version_compare(PHP_VERSION, $match[1], '<')) {
            throw new RuntimeException('Ta wersja wymaga PHP ' . $match[1] . ' lub nowszego.');
        }
    }

    private function statePath(): string
    {
        return $this->container['storage_path'] . '/update-state.json';
    }

    private function saveState(): void
    {
        if (file_put_contents($this->statePath(), json_encode($this->state)) === false) {
            throw new RuntimeException('Cannot save update state.');
        }
    }

    private function resetOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function removeStaging(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }

    public function dryRun(string $zipPath, array $package): array
    {
        $stagingPath = $this->extractToStaging($zipPath);
        $this->assertProtectedPathsAreClean($stagingPath);
        $migrations = $this->pendingMigrationNames($stagingPath);
        $this->removeStaging($stagingPath);

        $health = (new HealthCheck($this->container))->run();
        $freeSpace = @disk_free_space($this->container['storage_path']);
        $checks = [
            'php_supported' => !empty($health['php']['supported']),
            'storage_writable' => !empty($health['writable_paths']['app/storage']),
            'backup_directory_writable' => $this->canWriteDirectory($this->container['storage_path'] . '/backups'),
            'free_space_ok' => $freeSpace === false || $freeSpace > 50 * 1024 * 1024,
            'zip_readable' => is_file($zipPath) && is_readable($zipPath),
            'protected_paths_clean' => true,
            'target_version' => (string) ($package['version'] ?? $package['to_version'] ?? ''),
            'free_space_bytes' => $freeSpace === false ? null : (int) $freeSpace,
        ];

        return [
            'status' => in_array(false, $checks, true) ? 'blocked' : 'ok',
            'checks' => $checks,
            'migrations' => $migrations,
        ];
    }

    private function extractToStaging(string $zipPath): string
    {
        $stagingPath = $this->container['storage_path'] . '/update-staging/' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $this->ensureDirectory($stagingPath);

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Cannot open update package.');
        }

        $zip->extractTo($stagingPath);
        $zip->close();

        return $stagingPath;
    }

    private function assertProtectedPathsAreClean(string $stagingPath): void
    {
        $filesPath = $stagingPath . '/files';
        if (!is_dir($filesPath)) {
            throw new RuntimeException('Package files directory is missing.');
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($filesPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relative = trim(str_replace('\\', '/', $iterator->getSubPathName()), '/');
            if (!$this->isProtectedRelativePath($relative)) {
                continue;
            }

            if ($this->isAllowedProtectedPackagePath($relative, $item->isDir())) {
                continue;
            }

            throw new RuntimeException('Package tries to modify protected path: ' . $relative);
        }
    }

    private function isProtectedRelativePath(string $relative): bool
    {
        foreach (self::PROTECTED_PATHS as $protectedPath) {
            if ($relative === $protectedPath || str_starts_with($relative, $protectedPath . '/')) {
                return true;
            }
        }

        return false;
    }

    private function isAllowedProtectedPackagePath(string $relative, bool $directory): bool
    {
        foreach (self::ALLOWED_PROTECTED_FILES as $allowedFile) {
            if ($relative === $allowedFile) {
                return !$directory;
            }

            if ($directory && str_starts_with($allowedFile, $relative . '/')) {
                return true;
            }
        }

        return false;
    }

    private function copyCoreFiles(string $stagingPath, array $package): void
    {
        $files = [];
        foreach ($this->corePaths($package) as $relativePath) {
            $source = $stagingPath . '/files/' . $relativePath;
            if (is_file($source)) {
                $files[$relativePath] = $source;
                continue;
            }
            if (!is_dir($source)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                $files[$relativePath . '/' . str_replace('\\', '/', $iterator->getSubPathName())] = $item->getPathname();
            }
        }

        // Lista nowych plików jest zapisana przed kopiowaniem, żeby wycofanie usunęło także je.
        foreach (array_keys($files) as $relative) {
            if ($this->isProtectedRelativePath($relative) && !$this->isAllowedProtectedPackagePath($relative, false)) {
                unset($files[$relative]);
            } elseif (!is_file($this->targetPath($relative))) {
                $this->state['added'][] = $relative;
            }
        }
        $this->saveState();

        foreach ($files as $relative => $source) {
            $this->copyFile($source, $this->targetPath($relative));
        }
    }

    private function targetPath(string $relativePath): string
    {
        if ($relativePath === 'public') {
            return $this->container['public_path'];
        }

        if (str_starts_with($relativePath, 'public/')) {
            return rtrim($this->container['public_path'], '/') . '/' . substr($relativePath, strlen('public/'));
        }

        return $this->container['root_path'] . '/' . $relativePath;
    }

    private function corePaths(array $package = []): array
    {
        $manifest = $package;
        if (empty($manifest['core_paths']) || !is_array($manifest['core_paths'])) {
            $manifestPath = $this->container['root_path'] . '/reklamova.json';
            $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) ?: [] : [];
        }

        $paths = $manifest['core_paths'] ?? ['app/core', 'app/migrations/core', 'app/modules', 'public/assets/core'];

        return array_values(array_filter($paths, static fn (string $path): bool => $path !== 'app/modules/custom'));
    }

    /** Podmiana przez rename: nikt nie trafi na plik zapisany do połowy. */
    private function copyFile(string $source, string $target): void
    {
        $this->ensureDirectory(dirname($target));
        $temporary = $target . '.rkv-new';
        if (!@copy($source, $temporary) || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new RuntimeException('Nie można zapisać pliku: ' . $target);
        }
    }

    private function clearCache(): void
    {
        foreach (glob($this->container['storage_path'] . '/cache/*') ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (!@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create directory: ' . $path);
        }
    }

    private function startUpdateLog(array $package): ?int
    {
        try {
            $pdo = (new ConnectionFactory($this->container))->make();
            $statement = $pdo->prepare('INSERT INTO cms_update_log (from_version, to_version, package_id, status, started_at) VALUES (?, ?, ?, "running", CURRENT_TIMESTAMP)');
            $statement->execute([
                (string) ($this->container['cms_version'] ?? ''),
                (string) ($package['version'] ?? $package['to_version'] ?? ''),
                (string) ($package['package_id'] ?? $package['id'] ?? ''),
            ]);
            return (int) $pdo->lastInsertId();
        } catch (\Throwable) {
            return null;
        }
    }

    private function finishUpdateLog(?int $logId, string $status, ?string $backupId = null, ?string $error = null): void
    {
        if (!$logId) {
            return;
        }

        try {
            $pdo = (new ConnectionFactory($this->container))->make();
            $statement = $pdo->prepare('UPDATE cms_update_log SET status = ?, backup_id = ?, error_message = ?, finished_at = CURRENT_TIMESTAMP WHERE id = ?');
            $statement->execute([$status, $backupId, $error, $logId]);
        } catch (\Throwable) {
            return;
        }
    }

    private function canWriteDirectory(string $path): bool
    {
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }

        return is_dir($path) && is_writable($path);
    }

    /**
     * @return array<int, string>
     */
    private function pendingMigrationNames(string $stagingPath): array
    {
        $names = [];
        foreach (glob($stagingPath . '/files/app/migrations/core/*.php') ?: [] as $file) {
            $names[] = basename($file, '.php');
        }
        foreach (glob($stagingPath . '/files/app/modules/*/migrations/*.php') ?: [] as $file) {
            $names[] = basename(dirname(dirname($file))) . ':' . basename($file, '.php');
        }

        return $names;
    }
}
