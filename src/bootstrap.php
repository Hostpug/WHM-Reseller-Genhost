<?php
declare(strict_types=1);

namespace GenHost\Reseller;

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (PHP_VERSION_ID < 70400) {
    echo "Content-Type: text/plain\r\n\r\nGenHost Reseller Manager needs PHP 7.4 or newer.";
    exit(1);
}

foreach (['Config', 'Errors', 'Request', 'Response', 'Validate', 'Acl', 'WhmApi', 'Store', 'Audit', 'Csrf', 'Snapshot', 'Hierarchy', 'PackageExt', 'Jobs', 'LocalApi', 'Collector', 'Service', 'Hooks', 'ViewTools', 'View', 'App'] as $file) {
    require_once __DIR__ . '/' . $file . '.php';
}
