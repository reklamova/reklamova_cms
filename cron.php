<?php

declare(strict_types=1);

use Reklamova\Cms\Updates\Scheduler;

require __DIR__ . '/app/bootstrap.php';

file_put_contents($container['storage_path'] . '/cron.last', date(DATE_ATOM));

// Cron bywa ustawiony co minutę, a serwer aktualizacji pytamy raz na kilka godzin.
$scheduler = new Scheduler($container);
$scheduler->recover();
if ($scheduler->claim()) {
    $scheduler->run();
}

echo "Reklamova CMS cron OK\n";
