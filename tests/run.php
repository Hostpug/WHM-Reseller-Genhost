<?php
// Test suite: php tests/run.php
// Runs the real code against a fake whmapi1 and fake /var/cpanel files.
declare(strict_types=1);

use GenHost\Reseller\App;
use GenHost\Reseller\Audit;
use GenHost\Reseller\Csrf;
use GenHost\Reseller\Collector;
use GenHost\Reseller\Hooks;
use GenHost\Reseller\Jobs;
use GenHost\Reseller\Request;
use GenHost\Reseller\Store;
use GenHost\Reseller\WhmApi;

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
putenv('GHR_SCRIPT_CMD=' . json_encode([PHP_BINARY, __DIR__ . '/fake_script.php']));
putenv("GHR_TRUEUSEROWNERS=$root/trueuserowners");
putenv("GHR_BACKUP_DIR=$root/backups");
putenv("GHR_PACKAGE_DIR=$root/packages");
putenv("GHR_LOADAVG=$root/loadavg");
putenv('GHR_NO_KICK=1');
putenv('GHR_LOCALAPI_VIA_CLI=1');
mkdir("$root/packages");
file_put_contents("$root/loadavg", "0.52 0.40 0.30 1/200 999\n");
$owners = '';
foreach ($accounts as $u => $o) {
    $owners .= "$u: $o\n";
}
file_put_contents("$root/trueuserowners", $owners);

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

// --------------------------------------------------------------- stage 2-4
function hook(string $mode, array $data): string
{
    return Hooks::run($mode, (string)json_encode(['context' => ['category' => 'Whostmgr'], 'data' => $data]));
}
function setState(callable $fn): void
{
    (new Store(getenv('GHR_DATA_DIR')))->transaction($fn);
}
function setLimit(string $u, string $k, $v): void
{
    setState(function (array &$s) use ($u, $k, $v) {
        $s['resellers'][$u]['limits'][$k] = $v;
    });
}
function grant(string $u, string $perm): void
{
    setState(function (array &$s) use ($u, $perm) {
        $s['resellers'][$u]['perms'][$perm] = true;
    });
}
function addAccount(string $u, string $owner): void
{
    $db = fake();
    $db['accounts'][$u] = ['owner' => $owner, 'suspended' => 0, 'disk' => 100];
    file_put_contents(getenv('GHR_FAKE_DB'), json_encode($db));
    $lines = '';
    foreach ($db['accounts'] as $n => $a) {
        $lines .= "$n: {$a['owner']}\n";
    }
    file_put_contents(getenv('GHR_TRUEUSEROWNERS'), $lines);
}
function runJobs(): void
{
    $dir = getenv('GHR_DATA_DIR');
    (new Jobs($dir))->run(new Store($dir), new WhmApi($dir . '/cache'));
}
function lastJob(string $type): array
{
    return (new Jobs(getenv('GHR_DATA_DIR')))->all($type)[0] ?? [];
}
function download(string $user, string $id): array
{
    ob_start();
    $ok = App::download(new Request('GET', ['view' => 'download', 'id' => $id], []), $user);
    return [$ok, (string)ob_get_clean()];
}
$data = getenv('GHR_DATA_DIR');
page('root', ['refresh' => '1']);

echo "WHM hooks\n";
$d = Hooks::describe();
check('hooks cover create, modify, remove, package change and package save', count($d) === 7);
check('the limit checks are blocking hooks', count(array_filter($d, function ($h) {
    return !empty($h['blocking']);
})) === 3);
setLimit('alpha1', 'cpanel_limit', 3);
check('WHM create is blocked when an Alpha above is full', strpos(hook('create-pre', ['user' => 'newbie', 'owner' => 'whm1', 'password' => 'Secret123!']), '0 BAILOUT') === 0);
$keys = (string)@file_get_contents("$data/hook-keys.log");
check('hook log keeps key names only, never values', strpos($keys, 'password') !== false && strpos($keys, 'Secret123!') === false);
check('accounts created for root are not limited', hook('create-pre', ['user' => 'x1', 'owner' => 'root']) === '1 OK');
check('moving an account inside the same full branch is allowed', hook('modify-pre', ['user' => 'cust1', 'owner' => 'alpha1']) === '1 OK');
check('moving an outside account into a full branch is blocked', strpos(hook('modify-pre', ['user' => 'outcust', 'owner' => 'whm1']), '0 BAILOUT') === 0);
setLimit('alpha1', 'cpanel_limit', 10);
check('WHM create is allowed when there is room', hook('create-pre', ['user' => 'newbie', 'owner' => 'whm1']) === '1 OK');
check('a broken hook input never blocks WHM', strpos(Hooks::run('create-pre', '{not json'), '1') === 0);
check('package form: an unknown reseller type is refused', strpos(hook('package-verify', ['ghr_tier' => 'god']), '0 BAILOUT') === 0);
check('package form: a bad limit is refused', strpos(hook('package-verify', ['ghr_tier' => 'whm', 'ghr_disk_mb' => '5; rm -rf /']), '0 BAILOUT') === 0);
check('package form: valid values pass', hook('package-verify', ['ghr_tier' => 'master', 'ghr_cpanel_limit' => '5']) === '1 OK');
file_put_contents("$root/packages/alpha1_master", "QUOTA=1000\n_PACKAGE_EXTENSIONS=genhost_reseller\nghr_tier=master\nghr_cpanel_limit=3\nghr_whm_limit=1\nghr_master_limit=\nghr_disk_mb=1000\nghr_bw_mb=1000\nghr_oversell_disk=0\nghr_oversell_bw=0\nghr_acl=\n");
addAccount('newmaster', 'alpha1');
hook('create-post', ['user' => 'newmaster', 'plan' => 'alpha1_master']);
$nm = state()['resellers']['newmaster'] ?? [];
check('a package with a reseller type makes the new account a Master under its creator', ($nm['tier'] ?? '') === 'master' && ($nm['parent'] ?? '') === 'alpha1' && ($nm['limits']['cpanel_limit'] ?? null) === 3);
check('package rights are checked: a Master package needs Master room', strpos(hook('create-pre', ['user' => 'm2', 'owner' => 'alpha1', 'plan' => 'alpha1_master']), '0 BAILOUT') === 0);
file_put_contents("$root/packages/../evil", "x");
check('package names cannot leave the packages folder', \GenHost\Reseller\PackageExt::readPlan('../evil') === null);
check('the package extension is written for WHM', is_file("$root/packages/extensions/genhost_reseller") && strpos((string)@file_get_contents("$root/packages/extensions/genhost_reseller.tt2"), "'alpha1'") !== false);
hook('remove-post', ['user' => 'newmaster']);
check('removing an account in WHM removes it from the hierarchy', !isset(state()['resellers']['newmaster']));
$db = fake();
unset($db['accounts']['newmaster']);
file_put_contents(getenv('GHR_FAKE_DB'), json_encode($db));

echo "History and charts\n";
$store = new Store($data);
Collector::run($store, new WhmApi("$data/cache"));
Collector::run($store, new WhmApi("$data/cache"));
$usage = json_decode((string)file_get_contents("$data/usage.json"), true);
check('the background job saves usage figures', isset($usage['accounts']['alpha1']));
check('the server history has points', count(Collector::serverHistory($data, 1)) >= 2);
check('a branch has a daily figure', count(Collector::branchHistory($data, 'alpha1', 30)) === 1);
check('the root dashboard draws charts', strpos(page('root'), '<svg viewBox') !== false);
check('an Alpha sees its branch history', strpos(page('alpha1'), 'Branch history') !== false);

echo "Moving accounts\n";
expectOk('alpha1 gives cust3 to whm1', submit('alpha1', ['action' => 'move_account', 'account' => 'cust3', 'to' => 'whm1']));
check('cust3 is now owned by whm1', fake()['accounts']['cust3']['owner'] === 'whm1');
expectErr('alpha1 cannot give an account outside its branch', submit('alpha1', ['action' => 'move_account', 'account' => 'cust3', 'to' => 'outsider']), 'not a reseller in your branch');
expectErr('alpha1 cannot take an account it does not manage', submit('alpha1', ['action' => 'move_account', 'account' => 'outcust', 'to' => 'whm1']), 'do not manage');
expectErr('resellers are moved with "Move a reseller"', submit('alpha1', ['action' => 'move_account', 'account' => 'whm1', 'to' => 'alpha1']), 'Move a reseller');
setLimit('alpha1', 'cpanel_limit', 1);
expectErr('a full branch cannot take more accounts', submit('plainres', ['action' => 'move_account', 'account' => 'cust3', 'to' => 'plainres']), 'do not manage');
setLimit('alpha1', 'cpanel_limit', 10);
expectErr('only root can move a reseller to the top', submit('alpha1', ['action' => 'move_reseller', 'user' => 'whm1', 'parent' => 'root']), 'root');
expectOk('root moves whm1 under plainres', submit('root', ['action' => 'move_reseller', 'user' => 'whm1', 'parent' => 'plainres']));
check('whm1 now sits under plainres', (state()['resellers']['whm1']['parent'] ?? '') === 'plainres');
expectOk('root moves whm1 back', submit('root', ['action' => 'move_reseller', 'user' => 'whm1', 'parent' => 'alpha1']));

echo "Backups\n";
expectErr('no backups without permission', submit('alpha1', ['action' => 'backup', 'account' => 'cust2']), 'permission');
grant('alpha1', 'backup');
expectErr('cannot back up an account outside the branch', submit('alpha1', ['action' => 'backup', 'account' => 'outcust']), 'do not manage');
expectOk('alpha1 backs up cust2', submit('alpha1', ['action' => 'backup', 'account' => 'cust2']));
expectErr('one job per account at a time', submit('alpha1', ['action' => 'backup', 'account' => 'cust2']), 'in progress');
runJobs();
$b    = lastJob('backup');
$path = Jobs::archivePath($b);
check('the backup finished with a checksum', ($b['status'] ?? '') === 'done' && strlen((string)($b['sha256'] ?? '')) === 64 && $path !== null);
check('backups are kept outside the data the web page serves', $path !== null && strpos($path, "$root/backups/") === 0);
[$ok, $out] = download('alpha1', (string)$b['id']);
check('alpha1 downloads its backup', $ok && strpos($out, 'FAKE-BACKUP-cust2') !== false && strpos($out, 'Content-Disposition: attachment; filename="cpmove-cust2-') !== false);
grant('plainres', 'backup');
check('another reseller cannot download it', !download('plainres', (string)$b['id'])[0]);
check('a made-up or path-like id is refused', !download('alpha1', '../../../etc/passwd')[0] && !download('alpha1', 'ffffffffffffffff')[0]);
expectOk('alpha1 restores cust2', submit('alpha1', ['action' => 'restore', 'id' => (string)$b['id']]));
runJobs();
$restore = array_values(array_filter(fake()['calls'], function ($c) {
    return $c['fn'] === 'restorepkg';
}));
$args = end($restore)['args'] ?? [];
check('the restore ran in restricted mode over the existing account', (lastJob('restore')['status'] ?? '') === 'done' && in_array('--restricted', $args, true) && in_array('--force', $args, true));
file_put_contents((string)$path, 'TAMPERED');
expectOk('a restore of a changed file is queued', submit('alpha1', ['action' => 'restore', 'id' => (string)$b['id']]));
runJobs();
check('…and refused because the checksum no longer matches', (lastJob('restore')['status'] ?? '') === 'failed' && strpos((string)lastJob('restore')['message'], 'changed') !== false);
check('the backups page lists it', strpos(page('alpha1', ['view' => 'backups']), 'Backups and restores') !== false);
expectOk('alpha1 deletes the backup', submit('alpha1', ['action' => 'backup_delete', 'id' => (string)$b['id']]));
check('the archive is gone', !is_file((string)$path));

echo "Transfers\n";
expectErr('no transfers without permission', submit('alpha1', ['action' => 'transfer', 'host' => '8.8.8.8', 'remote_user' => 'newsite', 'password' => 'pw']), 'permission');
grant('alpha1', 'transfer');
expectErr('resellers cannot reach private addresses', submit('alpha1', ['action' => 'transfer', 'host' => '10.0.0.5', 'remote_user' => 'newsite', 'password' => 'pw']), 'private');
expectErr('resellers cannot reach this server itself', submit('alpha1', ['action' => 'transfer', 'host' => '127.0.0.1', 'remote_user' => 'newsite', 'password' => 'pw']), 'private');
expectErr('a hostname with odd characters is refused', submit('alpha1', ['action' => 'transfer', 'host' => 'a.com;id', 'remote_user' => 'newsite', 'password' => 'pw']), 'hostname');
expectErr('an existing local username is refused', submit('alpha1', ['action' => 'transfer', 'host' => '8.8.8.8', 'remote_user' => 'cust1', 'password' => 'pw']), 'already exists');
expectErr('cannot give the account outside the branch', submit('alpha1', ['action' => 'transfer', 'host' => '8.8.8.8', 'remote_user' => 'newsite', 'password' => 'pw', 'owner' => 'outsider']), 'branch');
expectOk('alpha1 starts a transfer', submit('alpha1', ['action' => 'transfer', 'host' => '8.8.8.8', 'remote_user' => 'newsite', 'password' => 'TopSecret!9', 'owner' => 'alpha1']));
$sess = calls('create_remote_user_transfer_session');
check('resellers get a restricted restore', (end($sess)['args']['unrestricted_restore'] ?? '') === '0');
$leak = false;
$it   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($data, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && strpos((string)file_get_contents($f->getPathname()), 'TopSecret!9') !== false) {
        $leak = true;
    }
}
check('the password is not written anywhere in the data folder', !$leak);
$db = fake();
$db['transfer_state'] = 'COMPLETED';
file_put_contents(getenv('GHR_FAKE_DB'), json_encode($db));
runJobs();
check('the finished transfer is given to alpha1', (lastJob('transfer')['status'] ?? '') === 'done' && (fake()['accounts']['newsite']['owner'] ?? '') === 'alpha1');
check('the transfers page shows it', strpos(page('alpha1', ['view' => 'transfers']), 'newsite') !== false);
check('master-level pages hide tools that were not granted', strpos(page('plainres'), 'view=transfers') === false);

echo "Settings\n";
expectErr('backup retention must be 1-90 days', submit('root', ['action' => 'settings', 'allowed_acls' => ['basic'], 'deny_root_acl' => '1', 'default_owner' => 'self', 'backup_retention_days' => '0', 'backup_max_per_account' => '3']), '1 to 90');
expectOk('backup settings save', submit('root', ['action' => 'settings', 'allowed_acls' => ['basic', 'big'], 'deny_root_acl' => '1', 'default_owner' => 'self', 'backup_retention_days' => '14', 'backup_max_per_account' => '2']));
check('…and are stored', (state()['settings']['backup_retention_days'] ?? 0) === 14);

echo "Pages render\n";
foreach (['dashboard', 'create', 'settings', 'log', 'list', 'move', 'backups', 'transfers'] as $v) {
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
    file_put_contents("$dump/alpha-backups.html", page('alpha1', ['view' => 'backups']));
    file_put_contents("$dump/alpha-transfers.html", page('alpha1', ['view' => 'transfers']));
    file_put_contents("$dump/alpha-move.html", page('alpha1', ['view' => 'move']));
    file_put_contents("$dump/edit-perms.html", page('root', ['view' => 'edit', 'user' => 'alpha1']));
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
