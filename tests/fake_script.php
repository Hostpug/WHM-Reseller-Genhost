<?php
// Stands in for /usr/local/cpanel/scripts/{pkgacct,restorepkg} in tests.
declare(strict_types=1);

$name   = $argv[1] ?? '';
$args   = array_slice($argv, 2);
$dbFile = getenv('GHR_FAKE_DB');
$db     = json_decode((string)file_get_contents($dbFile), true);
$db['calls'][] = ['fn' => $name, 'args' => $args];
file_put_contents($dbFile, json_encode($db, JSON_PRETTY_PRINT));

if ($name === 'pkgacct') {
    [$user, $dir] = $args;
    if (!isset($db['accounts'][$user])) {
        fwrite(STDERR, "no such user\n");
        exit(1);
    }
    file_put_contents("$dir/cpmove-$user.tar.gz", "FAKE-BACKUP-$user");
    exit(0);
}
if ($name === 'restorepkg') {
    exit(is_file((string)end($args)) ? 0 : 1);
}
exit(2);
