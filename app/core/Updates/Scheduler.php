<?php

declare(strict_types=1);

namespace Reklamova\Cms\Updates;

use Reklamova\Cms\Database\ConnectionFactory;
use Reklamova\Cms\Database\Migrator;
use Reklamova\Cms\Health\HealthCheck;
use Reklamova\Cms\Modules\ModuleManager;

/**
 * Sprawdza i instaluje aktualizacje bez crona, tak jak WordPress: raz na kilka godzin
 * uruchamia to zwykła wizyta na stronie, już po wysłaniu odpowiedzi gościowi.
 */
final class Scheduler
{
    private const INTERVAL = 6 * 3600;

    public function __construct(private array $container)
    {
    }

    public function recover(): void
    {
        if (!is_file($this->container['storage_path'] . '/update-state.json')) {
            return;
        }
        try {
            (new Updater($this->container))->recoverInterrupted();
        } catch (\Throwable $exception) {
            $this->log($exception);
        }
    }

    public function runAfterResponse(): void
    {
        $finish = function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request' : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : null);
        if ($finish === null || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || isset($_GET['rkv-probe']) || !$this->claim()) {
            return;
        }

        register_shutdown_function(function () use ($finish): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $finish();
            $this->run();
        });
    }

    public function run(): void
    {
        try {
            @ignore_user_abort(true);
            @set_time_limit(0);
            (new Updater($this->container))->recoverInterrupted();
            $pdo = (new ConnectionFactory($this->container))->make();
            $manager = new ModuleManager($this->container);
            $modules = [];
            foreach ($manager->activeModules($pdo) as $slug => $module) {
                $modules[$slug] = (string) ($module['version'] ?? 'unknown');
            }

            $check = (new UpdateClient($this->container))->check((new HealthCheck($this->container))->run(), $modules);
            $policy = $check['body']['module_policy'] ?? null;
            if (is_array($policy) && !empty($policy['modules']) && is_array($policy['modules'])) {
                $manager->applyCentralPolicy($pdo, $policy);
                (new Migrator($this->container))->runActiveModuleMigrations();
            }
            (new UpdateRunner($this->container))->applyAutomatically($check);
        } catch (\Throwable $exception) {
            $this->log($exception);
        }
    }

    /** Tylko jedna wizyta na kilka godzin dostaje to zadanie. */
    public function claim(): bool
    {
        $path = $this->container['storage_path'] . '/update-check.last';
        if (is_file($path) && time() - (int) filemtime($path) < self::INTERVAL) {
            return false;
        }

        $handle = @fopen($path, 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return false;
        }
        clearstatcache(true, $path);
        $due = (int) @filesize($path) === 0 || time() - (int) filemtime($path) >= self::INTERVAL;
        if ($due) {
            ftruncate($handle, 0);
            fwrite($handle, date(DATE_ATOM));
        }
        fclose($handle);

        return $due;
    }

    private function log(\Throwable $exception): void
    {
        $directory = $this->container['storage_path'] . '/logs';
        if (is_dir($directory) || @mkdir($directory, 0775, true)) {
            @file_put_contents($directory . '/cron-update-check.log', date(DATE_ATOM) . ' ' . $exception->getMessage() . "\n", FILE_APPEND);
        }
    }
}
