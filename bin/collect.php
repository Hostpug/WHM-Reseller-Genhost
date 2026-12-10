<?php
// GenHost Reseller Manager: usage figures and history. Run by cron as root every 15 minutes.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || (function_exists('posix_geteuid') && posix_geteuid() !== 0 && getenv('GHR_DATA_DIR') === false)) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require (getenv('GHR_SRC_DIR') ?: __DIR__ . '/../src') . '/bootstrap.php';

use GenHost\Reseller\Collector;
use GenHost\Reseller\Config;
use GenHost\Reseller\Store;
use GenHost\Reseller\WhmApi;

$store = new Store(Config::dataDir());
$store->ensureDir();
ini_set('log_errors', '1');
ini_set('error_log', $store->dir() . '/error.log');
$lock = fopen($store->dir() . '/collect.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // the previous run is still going
}
Collector::run($store, new WhmApi($store->dir() . '/cache'));
