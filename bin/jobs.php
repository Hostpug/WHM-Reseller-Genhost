<?php
// GenHost Reseller Manager: runs queued backups and restores and follows transfers.
// Started by the plugin when a job is queued, and by cron every minute.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || (function_exists('posix_geteuid') && posix_geteuid() !== 0 && getenv('GHR_DATA_DIR') === false)) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require (getenv('GHR_SRC_DIR') ?: __DIR__ . '/../src') . '/bootstrap.php';

use GenHost\Reseller\Config;
use GenHost\Reseller\Jobs;
use GenHost\Reseller\Store;
use GenHost\Reseller\WhmApi;

$store = new Store(Config::dataDir());
$store->ensureDir();
ini_set('log_errors', '1');
ini_set('error_log', $store->dir() . '/error.log');
(new Jobs($store->dir()))->run($store, new WhmApi($store->dir() . '/cache'));
