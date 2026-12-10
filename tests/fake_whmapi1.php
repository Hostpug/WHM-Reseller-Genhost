<?php
// Stands in for /usr/local/cpanel/bin/whmapi1 in tests. State is in the JSON
// file named by GHR_FAKE_DB; every call is appended to its "calls" list.
declare(strict_types=1);

$dbFile = getenv('GHR_FAKE_DB');
$db     = json_decode((string)file_get_contents($dbFile), true);
$args   = array_slice($argv, 1);
if (($args[0] ?? '') !== '--output=json') {
    fwrite(STDERR, "expected --output=json first\n");
    exit(2);
}
$fn     = $args[1] ?? '';
$params = [];
foreach (array_slice($args, 2) as $a) {
    $pos = strpos($a, '=');
    $params[substr($a, 0, $pos)] = substr($a, $pos + 1);
}
$db['calls'][] = ['fn' => $fn, 'args' => $params];

function out(int $ok, string $reason, array $data = []): void
{
    echo json_encode(['metadata' => ['result' => $ok, 'reason' => $reason], 'data' => $data]);
}

$user = $params['user'] ?? ($params['reseller'] ?? '');
$needUser = !in_array($fn, ['listaccts', 'listresellers', 'showbw'], true);
if ($needUser && !isset($db['accounts'][$user])) {
    out(0, "User $user does not exist");
} else {
    switch ($fn) {
        case 'listaccts':
            $list = [];
            foreach ($db['accounts'] as $u => $a) {
                $list[] = ['user' => $u, 'owner' => $a['owner'], 'domain' => "$u.test", 'plan' => 'default', 'suspended' => $a['suspended'] ?? 0, 'diskused' => ($a['disk'] ?? 100) . 'M'];
            }
            out(1, 'OK', ['acct' => $list]);
            break;
        case 'listresellers':
            out(1, 'OK', ['reseller' => array_values($db['resellers'])]);
            break;
        case 'showbw':
            $list = [];
            foreach ($db['accounts'] as $u => $a) {
                $list[] = ['user' => $u, 'totalbytes' => 1048576 * 10];
            }
            out(1, 'OK', ['acct' => $list]);
            break;
        case 'setupreseller':
            $db['resellers'][] = $user;
            $db['resellers'] = array_values(array_unique($db['resellers']));
            if (($params['makeowner'] ?? '0') === '1') {
                $db['accounts'][$user]['owner'] = $user;
            }
            out(1, 'OK');
            break;
        case 'unsetupreseller':
            $db['resellers'] = array_values(array_diff($db['resellers'], [$user]));
            out(1, 'OK');
            break;
        case 'modifyacct':
            $db['accounts'][$user]['owner'] = $params['owner'];
            out(1, 'OK');
            break;
        case 'suspendreseller':
        case 'unsuspendreseller':
            $on = $fn === 'suspendreseller' ? 1 : 0;
            foreach ($db['accounts'] as $u => $a) {
                if ($u === $user || $a['owner'] === $user) {
                    $db['accounts'][$u]['suspended'] = $on;
                }
            }
            out(1, 'OK');
            break;
        case 'setacls':
        case 'setresellerlimits':
            out(1, 'OK');
            break;
        default:
            out(0, "Unknown function $fn");
    }
}
file_put_contents($dbFile, json_encode($db, JSON_PRETTY_PRINT));
