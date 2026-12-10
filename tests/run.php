<?php
// Test suite: php tests/run.php
// Runs the real code against a fake whmapi1 and fake /var/cpanel files.
declare(strict_types=1);

use GenHost\Reseller\App;
use GenHost\Reseller\Audit;
use GenHost\Reseller\Csrf;
use GenHost\Reseller\Request;

$root = sys_get_temp_dir() . '/ghr-test-' . bin2hex(random_bytes(4));
mkdir("$root/data", 0700, true);
mkdir("$root/acllists");
file_put_contents("$root/acllists/basic", "create-acct=1\nlist-accts=1\nkill-acct=0\n");
file_put_contents("$root/acllists/big", "create-acct=1\nlist-accts=1\nkill-acct=1\nedit-dns=1\n");
file_put_contents("$root/acllists/rootish", "all=1\n");
file_put_contents("$root/resellers", "alpha1:create-acct,list-accts,kill-acct\nmaster1:create-acct,list-accts\nplainres:create-acct\n");

$accounts = [
    'alpha1'   => 'root',
    'master1'  => 'alpha1',
    'whm1'     => 'master1',
    'cust1'    => 'whm1',
    'cust2'    => 'master1',
    'cust3'    => 'alpha1',
    'outsider' => 'root',
    'outcust'  => 'outsider',
    'plainres' => 'root',
];
$db = ['accounts' => [], 'resellers' => ['plainres'], 'calls' => []];
foreach ($accounts as $u => $owner) {
    $db['accounts'][$u] = ['owner' => $owner, 'suspended' => 0, 'disk' => 100];
}
file_put_contents("$root/fake.json", json_encode($db));

putenv("GHR_DATA_DIR=$root/data");
putenv("GHR_ACL_DIR=$root/acllists");
putenv("GHR_RESELLERS_FILE=$root/resellers");
putenv("GHR_FAKE_DB=$root/fake.json");
putenv('GHR_WHMAPI_CMD=' . json_encode([PHP_BINARY, __DIR__ . '/fake_whmapi1.php']));

require __DIR__ . '/../src/bootstrap.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  ok   $name\n";
    } else {
        $fail++;
        echo "  FAIL $name" . ($extra !== '' ? "\n       $extra" : '') . "\n";
    }
}
function page(string $user, array $query = []): string
{
    return App::handle(new Request('GET', $query, []), $user, 'sess-' . $user, '203.0.113.9');
}
function submit(string $user, array $fields, array $query = [], ?string $token = null): string
{
    $secret          = Csrf::loadSecret(getenv('GHR_DATA_DIR'));
    $fields['csrf']  = $token ?? (new Csrf($secret, $user, 'sess-' . $user))->token();
    return App::handle(new Request('POST', $query, $fields), $user, 'sess-' . $user, '203.0.113.9');
}
function flash(string $html): string
{
    return preg_match('/<div class="msg (ok|err)"[^>]*>.*?<span class="msg-t">(.*?)<\/span>/s', $html, $m) ? $m[1] . ': ' . html_entity_decode($m[2], ENT_QUOTES) : '(no message)';
}
function state(): array
{
    return json_decode((string)file_get_contents(getenv('GHR_DATA_DIR') . '/state.json'), true) ?: [];
}
function fake(): array
{
    return json_decode((string)file_get_contents(getenv('GHR_FAKE_DB')), true);
}
function calls(string $fn): array
{
    return array_values(array_filter(fake()['calls'], function ($c) use ($fn) {
        return $c['fn'] === $fn;
    }));
}
function expectOk(string $name, string $html): void
{
    $f = flash($html);
    check($name, strpos($f, 'ok:') === 0, $f);
}
function expectErr(string $name, string $html, string $needle): void
{
    $f = flash($html);
    check($name, strpos($f, 'err:') === 0 && stripos($f, $needle) !== false, $f);
}

echo "Access\n";
check('no WHM login is refused', strpos(page(''), 'Not logged in') !== false);
check('bad REMOTE_USER is refused', strpos(page('../etc'), 'Not logged in') !== false);
check('plain cPanel user gets no access', strpos(page('outsider'), 'Not available') !== false);
check('root sees the dashboard', strpos(page('root'), '<h1>Dashboard</h1>') !== false);
$html = page('root', ['view' => 'list', 'tier' => 'whm']);
check('existing WHM reseller is listed automatically', strpos($html, 'plainres') !== false && (state()['resellers']['plainres']['tier'] ?? '') === 'whm');
check('it is placed under root and marked as found', (state()['resellers']['plainres']['parent'] ?? '') === 'root' && !empty(state()['resellers']['plainres']['auto']));
check('listing it changed nothing in WHM', count(calls('setupreseller')) === 0 && count(calls('setresellerlimits')) === 0);
check('no Adopt option is shown', stripos(page('root'), 'Adopt') === false);

echo "Root creates an Alpha\n";
expectErr('root ACL is refused while "never give root access" is on', submit('root', ['action' => 'create', 'tier' => 'alpha', 'user' => 'alpha1', 'parent' => 'root', 'owner' => 'root', 'acl' => 'rootish']), 'root access');
expectOk('create alpha1', submit('root', ['action' => 'create', 'tier' => 'alpha', 'user' => 'alpha1', 'parent' => 'root', 'owner' => 'self', 'acl' => 'basic',
    'master_limit' => '1', 'whm_limit' => '2', 'cpanel_limit' => '10', 'disk_mb' => '5000', 'bw_mb' => '50000']));
check('alpha1 saved as alpha under root', (state()['resellers']['alpha1']['tier'] ?? '') === 'alpha' && state()['resellers']['alpha1']['parent'] === 'root');
check('setupreseller called with makeowner=1', (calls('setupreseller')[0]['args'] ?? []) === ['user' => 'alpha1', 'makeowner' => '1']);
$lim = calls('setresellerlimits')[0]['args'] ?? [];
check('limits sent to WHM', ($lim['account_limit'] ?? '') === '10' && ($lim['diskspace_limit'] ?? '') === '5000' && ($lim['enable_overselling'] ?? '') === '0');
expectErr('cannot create the same reseller twice', submit('root', ['action' => 'create', 'tier' => 'master', 'user' => 'alpha1', 'parent' => 'root']), 'already');

echo "Settings\n";
expectErr('cannot offer a root ACL to resellers', submit('root', ['action' => 'settings', 'allowed_acls' => ['basic', 'rootish'], 'deny_root_acl' => '1', 'default_owner' => 'self']), 'root access');
expectOk('save settings', submit('root', ['action' => 'settings', 'allowed_acls' => ['basic', 'big'], 'deny_root_acl' => '1', 'default_owner' => 'self', 'default_acl' => '']));
expectErr('resellers cannot change settings', submit('alpha1', ['action' => 'settings', 'allowed_acls' => ['rootish'], 'default_owner' => 'self']), 'Only root');

echo "Alpha creates a Master\n";
check('alpha1 sees its dashboard', strpos(page('alpha1'), 'Master resellers') !== false);
expectOk('alpha1 creates master1', submit('alpha1', ['action' => 'create', 'tier' => 'master', 'user' => 'master1', 'parent' => 'alpha1', 'owner' => 'parent', 'acl' => 'basic',
    'whm_limit' => '1', 'cpanel_limit' => '5', 'disk_mb' => '2000', 'bw_mb' => '10000']));
expectErr('Master limit enforced', submit('alpha1', ['action' => 'create', 'tier' => 'master', 'user' => 'cust3', 'parent' => 'alpha1', 'whm_limit' => '0', 'cpanel_limit' => '1', 'disk_mb' => '1', 'bw_mb' => '1']), 'Master reseller limit');
expectErr('cannot promote an account outside its tree', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => 'outsider', 'parent' => 'alpha1', 'cpanel_limit' => '1', 'disk_mb' => '1', 'bw_mb' => '1']), 'do not manage');
expectErr('cannot place under root', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => 'cust3', 'parent' => 'root', 'cpanel_limit' => '1', 'disk_mb' => '1', 'bw_mb' => '1']), 'Only root');
expectErr('cannot create an Alpha', submit('alpha1', ['action' => 'create', 'tier' => 'alpha', 'user' => 'cust3', 'parent' => 'alpha1']), 'cannot create Alpha');
expectErr('cannot give unlimited under a limited parent', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => 'cust3', 'parent' => 'alpha1', 'cpanel_limit' => '', 'disk_mb' => '1', 'bw_mb' => '1']), "alpha1's limit");
expectErr('cannot make root the owner', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => 'cust3', 'parent' => 'alpha1', 'owner' => 'root', 'cpanel_limit' => '1', 'disk_mb' => '1', 'bw_mb' => '1']), 'Only root');
expectErr('cannot oversell when the parent cannot', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => 'cust3', 'parent' => 'alpha1', 'cpanel_limit' => '1', 'disk_mb' => '1', 'bw_mb' => '1', 'oversell_disk' => '1']), 'oversell');

echo "Input that could attack the server\n";
$before = count(fake()['calls']);
expectErr('shell characters in a username', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => 'cust3; rm -rf /', 'parent' => 'alpha1']), 'Invalid username');
expectErr('newline in a username', submit('alpha1', ['action' => 'create', 'tier' => 'whm', 'user' => "cust3\nowner=root", 'parent' => 'alpha1']), 'Invalid username');
expectErr('path in an ACL name', submit('root', ['action' => 'edit', 'user' => 'alpha1', 'acl' => '../../etc/passwd', 'owner' => 'self']), 'Invalid ACL');
expectErr('non-numeric limit', submit('root', ['action' => 'edit', 'user' => 'alpha1', 'owner' => 'self', 'cpanel_limit' => '5 OR 1=1']), 'whole number');
check('none of these reached WHM (no write calls)', count(array_filter(array_slice(fake()['calls'], $before), function ($c) {
    return !in_array($c['fn'], ['listaccts', 'listresellers', 'showbw'], true);
})) === 0);
$html = submit('alpha1', ['action' => 'suspend', 'user' => 'master1', 'reason' => 'x'], [], 'forged-token');
check('a forged form token is refused', strpos(flash($html), 'expired') !== false && empty(state()['resellers']['master1']['suspended']));

echo "Master creates a WHM reseller\n";
expectOk('master1 creates whm1', submit('master1', ['action' => 'create', 'tier' => 'whm', 'user' => 'whm1', 'parent' => 'master1', 'owner' => 'self', 'acl' => 'basic', 'cpanel_limit' => '3', 'disk_mb' => '500', 'bw_mb' => '1000']));
expectErr('WHM reseller limit enforced', submit('master1', ['action' => 'create', 'tier' => 'whm', 'user' => 'cust2', 'parent' => 'master1', 'cpanel_limit' => '1', 'disk_mb' => '1', 'bw_mb' => '1']), 'WHM reseller limit');
expectErr('limit above the parent refused on edit', submit('master1', ['action' => 'edit', 'user' => 'whm1', 'owner' => 'self', 'cpanel_limit' => '999', 'disk_mb' => '500', 'bw_mb' => '1000']), "master1's limit");
expectErr('ACL with privileges the reseller lacks is refused', submit('master1', ['action' => 'edit', 'user' => 'whm1', 'owner' => 'self', 'acl' => 'big', 'cpanel_limit' => '3', 'disk_mb' => '500', 'bw_mb' => '1000']), 'do not have');
expectOk('master1 edits whm1 within limits', submit('master1', ['action' => 'edit', 'user' => 'whm1', 'owner' => 'self', 'acl' => 'basic', 'cpanel_limit' => '2', 'disk_mb' => '400', 'bw_mb' => '900']));
expectErr('master1 cannot edit itself', submit('master1', ['action' => 'edit', 'user' => 'master1', 'owner' => 'self', 'cpanel_limit' => '99']), 'do not manage');
expectErr('master1 cannot edit its parent', submit('master1', ['action' => 'edit', 'user' => 'alpha1', 'owner' => 'self']), 'do not manage');
expectErr('master1 cannot suspend an outside reseller', submit('master1', ['action' => 'suspend', 'user' => 'plainres']), 'do not manage');
check('master1 cannot open the edit page for alpha1', strpos(page('master1', ['view' => 'edit', 'user' => 'alpha1']), 'do not manage it') !== false);
check('master1 cannot open settings', strpos(page('master1', ['view' => 'settings']), '<h1>Settings</h1>') === false);

echo "Suspend\n";
$n = count(calls('suspendreseller'));
expectOk('alpha1 suspends master1', submit('alpha1', ['action' => 'suspend', 'user' => 'master1', 'reason' => 'unpaid']));
$s = array_slice(calls('suspendreseller'), $n);
check('lowest level suspended first (whm1, then master1)', array_column(array_column($s, 'args'), 'user') === ['whm1', 'master1']);
check('master1 cannot log in while suspended', strpos(page('master1'), 'Account suspended') !== false);
expectOk('alpha1 unsuspends master1', submit('alpha1', ['action' => 'unsuspend', 'user' => 'master1']));
check('master1 can log in again', strpos(page('master1'), '<h1>Dashboard</h1>') !== false);

echo "Change type and remove\n";
expectErr('alpha1 cannot upgrade master1 to Alpha', submit('alpha1', ['action' => 'tier', 'user' => 'master1', 'to' => 'alpha']), 'cannot change');
expectOk('alpha1 downgrades master1 to WHM', submit('alpha1', ['action' => 'tier', 'user' => 'master1', 'to' => 'whm']));
check('whm1 moved up under alpha1', (state()['resellers']['whm1']['parent'] ?? '') === 'alpha1');
check('master1 is now a WHM reseller', (state()['resellers']['master1']['tier'] ?? '') === 'whm');
expectErr('remove needs the confirmation box', submit('alpha1', ['action' => 'remove', 'user' => 'master1']), 'confirmation');
expectOk('alpha1 removes reseller rights from master1', submit('alpha1', ['action' => 'remove', 'user' => 'master1', 'confirm' => '1']));
check('cust2 now owned by alpha1', fake()['accounts']['cust2']['owner'] === 'alpha1');
check('master1 no longer a WHM reseller', !in_array('master1', fake()['resellers'], true) && !isset(state()['resellers']['master1']));
expectErr('creating an existing reseller again is refused', submit('root', ['action' => 'create', 'tier' => 'whm', 'user' => 'plainres', 'parent' => 'alpha1', 'owner' => 'parent']), 'already');
expectOk('root upgrades the found WHM reseller straight to Alpha', submit('root', ['action' => 'tier', 'user' => 'plainres', 'to' => 'alpha']));
check('plainres is now an Alpha under root', (state()['resellers']['plainres']['tier'] ?? '') === 'alpha' && (state()['resellers']['plainres']['parent'] ?? '') === 'root' && empty(state()['resellers']['plainres']['auto']));
check('no second setupreseller for an existing reseller', count(array_filter(calls('setupreseller'), function ($c) {
    return $c['args']['user'] === 'plainres';
})) === 0);

echo "Speed\n";
page('root', ['refresh' => '1']);
$before = count(fake()['calls']);
page('root', ['view' => 'list', 'tier' => 'whm']);
page('root', ['view' => 'list', 'tier' => 'alpha']);
check('opening more tabs reuses the short cache (no whmapi1 runs)', count(fake()['calls']) === $before, (string)(count(fake()['calls']) - $before) . ' calls');
page('root', ['refresh' => '1']);
check('Refresh reads the server again', count(fake()['calls']) > $before);

echo "Pages render\n";
foreach (['dashboard', 'create', 'settings', 'log', 'list'] as $v) {
    $html = page('root', ['view' => $v, 'tier' => 'master']);
    check("root: $v", strpos($html, 'Something went wrong') === false && strpos($html, '</html>') !== false);
}
foreach (['edit', 'accounts', 'tier', 'remove', 'suspend', 'unsuspend'] as $v) {
    $html = page('alpha1', ['view' => $v, 'user' => 'whm1', 'to' => 'master']);
    check("alpha1: $v", strpos($html, 'Something went wrong') === false && strpos($html, 'do not manage it') === false);
}
(new Audit(getenv('GHR_DATA_DIR'), 'root', '1.2.3.4'))->record('test', 'x', false, '<script>alert(1)</script>');
$html = page('root', ['view' => 'log']);
check('log output is escaped', strpos($html, '<script>alert(1)') === false && strpos($html, '&lt;script&gt;') !== false);
check('activity log recorded actor and IP', strpos($html, '203.0.113.9') !== false);
check('no PHP errors logged', !is_file(getenv('GHR_DATA_DIR') . '/error.log') || trim((string)file_get_contents(getenv('GHR_DATA_DIR') . '/error.log')) === '',
    is_file(getenv('GHR_DATA_DIR') . '/error.log') ? (string)file_get_contents(getenv('GHR_DATA_DIR') . '/error.log') : '');

// GHR_DUMP_DIR=... saves sample pages for a visual check.
$dump = getenv('GHR_DUMP_DIR');
if (is_string($dump) && $dump !== '' && is_dir($dump)) {
    file_put_contents("$dump/root-dashboard.html", page('root'));
    file_put_contents("$dump/list-alpha.html", page('root', ['view' => 'list', 'tier' => 'alpha']));
    file_put_contents("$dump/list-whm.html", page('root', ['view' => 'list', 'tier' => 'whm']));
    file_put_contents("$dump/list-master-empty.html", page('root', ['view' => 'list', 'tier' => 'master']));
    file_put_contents("$dump/alpha-dashboard.html", page('alpha1'));
    file_put_contents("$dump/create-master.html", page('alpha1', ['view' => 'create', 'tier' => 'master']));
    file_put_contents("$dump/settings.html", page('root', ['view' => 'settings']));
    file_put_contents("$dump/create-root.html", page('root', ['view' => 'create', 'tier' => 'alpha']));
    file_put_contents("$dump/edit.html", page('root', ['view' => 'edit', 'user' => 'alpha1']));
    file_put_contents("$dump/remove.html", page('root', ['view' => 'remove', 'user' => 'alpha1']));
    file_put_contents("$dump/suspend.html", page('root', ['view' => 'suspend', 'user' => 'alpha1']));
    file_put_contents("$dump/tier.html", page('root', ['view' => 'tier', 'user' => 'alpha1', 'to' => 'master']));
    file_put_contents("$dump/accounts.html", page('root', ['view' => 'accounts', 'user' => 'alpha1']));
    file_put_contents("$dump/log.html", page('root', ['view' => 'log']));
    file_put_contents("$dump/denied.html", page(''));
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
