<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** What a page needs to render. */
final class Context
{
    public string $user = '';
    public bool $isRoot = false;
    public string $tier = '';
    public Hierarchy $hz;
    public string $csrf = '';
    /** @var array{0:string,1:string}|null [kind, message] */
    public ?array $flash = null;
    public Request $req;
    /** Form values to show again after a failed submit. */
    public bool $refill = false;
    public string $dataDir = '';
}

/** HTML output. Every value from outside passes through h() or attr(). */
final class View
{
    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function render(string $view, Context $c): string
    {
        switch ($view) {
            case 'create':
                return self::create($c);
            case 'edit':
                return self::edit($c);
            case 'tier':
                return self::tierChange($c);
            case 'remove':
                return self::remove($c);
            case 'suspend':
            case 'unsuspend':
                return self::suspend($c, $view === 'suspend');
            case 'accounts':
                return self::accounts($c);
            case 'settings':
                return $c->isRoot ? self::settings($c) : self::dashboard($c);
            case 'log':
                return $c->isRoot ? self::log($c) : self::dashboard($c);
            default:
                return self::dashboard($c);
        }
    }

    // ---------------------------------------------------------------- layout

    private static function layout(Context $c, string $title, string $body): string
    {
        $h    = [self::class, 'h'];
        $nav  = '<a href="app.cgi">Dashboard</a>';
        foreach (Service::CREATABLE[$c->tier] ?? [] as $t) {
            $nav .= '<a href="app.cgi?view=create&amp;tier=' . $t . '">+ ' . Hierarchy::TIER_NAMES[$t] . ' reseller</a>';
        }
        if ($c->isRoot) {
            $nav .= '<a href="app.cgi?view=settings">Settings</a><a href="app.cgi?view=log">Activity log</a>';
        }
        $flash = '';
        if ($c->flash) {
            $flash = '<div class="msg ' . ($c->flash[0] === 'ok' ? 'ok' : 'err') . '">' . $h($c->flash[1]) . '</div>';
        }
        $role = $c->isRoot ? 'Root' : Hierarchy::TIER_NAMES[$c->tier] . ' reseller';
        return self::page($title, '<header><div><strong>' . $h(Config::APP_NAME) . '</strong> <span class="badge">' . $h($role) . ': ' . $h($c->user) . '</span></div><nav>' . $nav . '</nav></header>'
            . $flash . '<h1>' . $h($title) . '</h1>' . $body
            . '<footer>' . $h(Config::APP_NAME) . ' ' . $h(Config::VERSION) . '</footer>');
    }

    public static function page(string $title, string $body): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . self::h($title) . '</title><style>' . self::css() . '</style></head><body><div class="ghr">' . $body . '</div>'
            . '<script>' . self::js() . '</script></body></html>';
    }

    public static function message(string $title, string $text): string
    {
        return self::page($title, '<h1>' . self::h($title) . '</h1><div class="msg err">' . self::h($text) . '</div>');
    }

    private static function css(): string
    {
        return <<<'CSS'
*{box-sizing:border-box}body{margin:0;font:14px/1.5 -apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1f2933;background:#f5f7fa}
.ghr{max-width:1280px;margin:0 auto;padding:16px}
header{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;background:#fff;border:1px solid #dde3ea;border-radius:8px;padding:10px 14px}
nav a{margin-left:12px;color:#1764b4;text-decoration:none;font-weight:500}nav a:hover{text-decoration:underline}
.badge{display:inline-block;background:#e8f1fb;color:#1764b4;border-radius:12px;padding:1px 10px;font-size:12px;margin-left:6px}
h1{font-size:20px;margin:20px 0 12px}h2{font-size:16px;margin:24px 0 8px}
.msg{padding:10px 14px;border-radius:6px;margin-top:14px}.msg.ok{background:#e6f6ec;color:#1b6b3a;border:1px solid #b5e2c4}.msg.err{background:#fdecec;color:#9b1c1c;border:1px solid #f3c0c0}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.card{background:#fff;border:1px solid #dde3ea;border-radius:8px;padding:12px}.card .k{font-size:12px;color:#616e7c;text-transform:uppercase;letter-spacing:.03em}.card .v{font-size:20px;font-weight:600;margin-top:2px}
.bar{height:6px;background:#e4e7eb;border-radius:3px;margin-top:6px;overflow:hidden}.bar i{display:block;height:100%;background:#1764b4}.bar i.hi{background:#c0392b}
table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #dde3ea;border-radius:8px;overflow:hidden}
th,td{text-align:left;padding:8px 10px;border-bottom:1px solid #edf0f3;vertical-align:top}th{background:#f0f3f7;font-size:12px;color:#52606d;text-transform:uppercase;letter-spacing:.03em}
td.num{white-space:nowrap}td.acts{min-width:220px}.acts a{display:inline-block;margin:0 10px 2px 0;white-space:nowrap;color:#1764b4;text-decoration:none}.tw{overflow-x:auto}.acts a.danger{color:#c0392b}
.muted{color:#7b8794}.tag{display:inline-block;border-radius:10px;padding:0 8px;font-size:12px;background:#eef2f6}.tag.s{background:#fdecec;color:#9b1c1c}
form.box{background:#fff;border:1px solid #dde3ea;border-radius:8px;padding:16px;max-width:760px}
.row{display:grid;grid-template-columns:220px 1fr;gap:10px;align-items:center;margin-bottom:10px}
.row label{font-weight:500}.row small{display:block;color:#7b8794;font-weight:400}
input[type=text],input[type=number],select{width:100%;padding:7px 9px;border:1px solid #cbd2d9;border-radius:6px;font:inherit;background:#fff}
.btn{display:inline-block;background:#1764b4;color:#fff;border:0;border-radius:6px;padding:8px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.btn.danger{background:#c0392b}.btn.light{background:#e4e7eb;color:#1f2933}
.actions{margin-top:16px;display:flex;gap:8px}
footer{margin-top:28px;color:#9aa5b1;font-size:12px}
@media (max-width:700px){.row{grid-template-columns:1fr}}
CSS;
    }

    private static function js(): string
    {
        return <<<'JS'
document.addEventListener('submit',function(e){var m=e.target.getAttribute('data-confirm');if(m&&!window.confirm(m)){e.preventDefault();}});
JS;
    }

    // ----------------------------------------------------------- small parts

    private static function mb(float $mb): string
    {
        return $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, 0) . ' MB';
    }

    private static function used(float $used, $limit, bool $isMb = false): string
    {
        $u = $isMb ? self::mb($used) : number_format($used);
        $l = $limit === null ? '∞' : ($isMb ? self::mb((float)$limit) : number_format((int)$limit));
        return $u . ' / ' . $l;
    }

    private static function card(string $label, float $used, $limit, bool $isMb = false): string
    {
        $bar = '';
        if ($limit !== null && (float)$limit > 0) {
            $pct = min(100, (int)round($used / (float)$limit * 100));
            $bar = '<div class="bar"><i class="' . ($pct >= 90 ? 'hi' : '') . '" style="width:' . $pct . '%"></i></div>';
        }
        return '<div class="card"><div class="k">' . self::h($label) . '</div><div class="v">' . self::h(self::used($used, $limit, $isMb)) . '</div>' . $bar . '</div>';
    }

    private static function hidden(Context $c, string $action): string
    {
        return '<input type="hidden" name="csrf" value="' . self::h($c->csrf) . '"><input type="hidden" name="action" value="' . self::h($action) . '">';
    }

    /** Current value of a field: what was just submitted, else $default. */
    private static function val(Context $c, string $key, string $default): string
    {
        return $c->refill ? $c->req->post($key, $default) : $default;
    }

    // ------------------------------------------------------------- dashboard

    private static function dashboard(Context $c): string
    {
        $hz   = $c->hz;
        $snap = $hz->snapshot();
        $body = '';

        if ($c->isRoot) {
            $count = ['alpha' => 0, 'master' => 0, 'whm' => 0];
            foreach ($hz->subtree('root') as $r) {
                if ($hz->isManaged($r)) {
                    $count[(string)$hz->tier($r)]++;
                }
            }
            $body .= '<div class="cards">'
                . '<div class="card"><div class="k">Alpha resellers</div><div class="v">' . $count['alpha'] . '</div></div>'
                . '<div class="card"><div class="k">Master resellers</div><div class="v">' . $count['master'] . '</div></div>'
                . '<div class="card"><div class="k">WHM resellers (managed)</div><div class="v">' . $count['whm'] . '</div></div>'
                . '<div class="card"><div class="k">cPanel accounts</div><div class="v">' . count($snap->accounts) . '</div></div></div>';
            $scope = $hz->subtree('root');
        } else {
            $rec  = $hz->record($c->user);
            $l    = (array)($rec['limits'] ?? []);
            $u    = $hz->usage($c->user);
            $body .= '<div class="cards">';
            if ($c->tier === 'alpha') {
                $body .= self::card('Master resellers', $u['masters'], $l['master_limit'] ?? null);
            }
            $body .= self::card('WHM resellers', $u['whms'], $l['whm_limit'] ?? null)
                . self::card('cPanel accounts', $u['cpanel'], $l['cpanel_limit'] ?? null)
                . self::card('Disk', $u['disk_mb'], $l['disk_mb'] ?? null, true)
                . self::card('Bandwidth this month', $u['bw_mb'], $l['bw_mb'] ?? null, true)
                . '</div>';
            $scope = $hz->subtree($c->user);
        }

        $groups = ['alpha' => [], 'master' => [], 'whm' => [], 'plain' => []];
        foreach ($scope as $r) {
            if (!$hz->isManaged($r)) {
                $groups['plain'][] = $r;
            } else {
                $groups[(string)$hz->tier($r)][] = $r;
            }
        }
        if ($c->isRoot) {
            $body .= '<h2>Alpha resellers</h2>' . self::table($c, $groups['alpha'], 'alpha');
        }
        if ($c->isRoot || $c->tier === 'alpha') {
            $body .= '<h2>Master resellers</h2>' . self::table($c, $groups['master'], 'master');
        }
        $body .= '<h2>WHM resellers</h2>' . self::table($c, $groups['whm'], 'whm');
        if ($c->isRoot && $groups['plain']) {
            $body .= '<h2>Other WHM resellers <span class="muted">(not yet managed by this plugin)</span></h2>' . self::plainTable($c, $groups['plain']);
        }
        return self::layout($c, 'Dashboard', $body);
    }

    /** @param string[] $users */
    private static function table(Context $c, array $users, string $tier): string
    {
        if (!$users) {
            return '<p class="muted">None yet.</p>';
        }
        $hz   = $c->hz;
        $snap = $hz->snapshot();
        $head = '<tr><th>Username</th><th>Domain</th><th>Under</th><th>Owner</th>';
        if ($tier === 'alpha') {
            $head .= '<th>Masters</th>';
        }
        if ($tier !== 'whm') {
            $head .= '<th>WHM</th>';
        }
        $head .= '<th>cPanel</th><th>Disk</th><th>Bandwidth</th><th>Status</th><th>Actions</th></tr>';
        $rows = '';
        foreach ($users as $r) {
            $rec  = $hz->record($r);
            $l    = (array)($rec['limits'] ?? []);
            $u    = $hz->usage($r);
            $acct = $snap->accounts[$r] ?? ['domain' => '', 'owner' => '?', 'suspended' => false];
            $row  = '<tr><td><strong>' . self::h($r) . '</strong></td><td>' . self::h($acct['domain']) . '</td><td>' . self::h($hz->parent($r)) . '</td><td>' . self::h($acct['owner']) . '</td>';
            if ($tier === 'alpha') {
                $row .= '<td class="num">' . self::used($u['masters'], $l['master_limit'] ?? null) . '</td>';
            }
            if ($tier !== 'whm') {
                $row .= '<td class="num">' . self::used($u['whms'], $l['whm_limit'] ?? null) . '</td>';
            }
            $susp = !empty($acct['suspended']) || !empty($rec['suspended']);
            $row .= '<td class="num">' . self::used($u['cpanel'], $l['cpanel_limit'] ?? null) . '</td>'
                . '<td class="num">' . self::h(self::used($u['disk_mb'], $l['disk_mb'] ?? null, true)) . '</td>'
                . '<td class="num">' . self::h(self::used($u['bw_mb'], $l['bw_mb'] ?? null, true)) . '</td>'
                . '<td>' . ($susp ? '<span class="tag s">Suspended</span>' : '<span class="tag">Active</span>') . '</td>'
                . '<td class="acts">' . self::rowActions($c, $r, $tier, $susp) . '</td></tr>';
            $rows .= $row;
        }
        return '<div class="tw"><table>' . $head . $rows . '</table></div>';
    }

    private static function rowActions(Context $c, string $r, string $tier, bool $suspended): string
    {
        if (!$c->hz->canManage($c->user, $c->isRoot, $r)) {
            return '';
        }
        $q   = '&amp;user=' . rawurlencode($r);
        $out = '<a href="app.cgi?view=edit' . $q . '">Edit</a><a href="app.cgi?view=accounts' . $q . '">Accounts</a>';
        foreach (['alpha', 'master', 'whm'] as $to) {
            if (Service::canChangeTier($c->tier, $tier, $to)) {
                $word = array_search($to, Validate::TIERS, true) < array_search($tier, Validate::TIERS, true) ? 'Upgrade' : 'Downgrade';
                $out .= '<a href="app.cgi?view=tier' . $q . '&amp;to=' . $to . '">' . $word . ' to ' . Hierarchy::TIER_NAMES[$to] . '</a>';
            }
        }
        $out .= $suspended
            ? '<a href="app.cgi?view=unsuspend' . $q . '">Unsuspend</a>'
            : '<a href="app.cgi?view=suspend' . $q . '">Suspend</a>';
        return $out . '<a class="danger" href="app.cgi?view=remove' . $q . '">Remove reseller rights</a>';
    }

    /** @param string[] $users */
    private static function plainTable(Context $c, array $users): string
    {
        $snap = $c->hz->snapshot();
        $rows = '';
        foreach ($users as $r) {
            $a  = $snap->accounts[$r] ?? ['domain' => '', 'owner' => '?'];
            $q  = '&amp;user=' . rawurlencode($r);
            $rows .= '<tr><td><strong>' . self::h($r) . '</strong></td><td>' . self::h($a['domain']) . '</td><td>' . self::h($a['owner']) . '</td><td class="acts">'
                . '<a href="app.cgi?view=create&amp;tier=alpha' . $q . '">Make Alpha</a>'
                . '<a href="app.cgi?view=create&amp;tier=master' . $q . '">Make Master</a>'
                . '<a href="app.cgi?view=create&amp;tier=whm' . $q . '">Manage as WHM</a></td></tr>';
        }
        return '<table><tr><th>Username</th><th>Domain</th><th>Owner</th><th>Actions</th></tr>' . $rows . '</table>';
    }

    // ----------------------------------------------------------------- forms

    private static function create(Context $c): string
    {
        $tier = $c->req->get('tier', 'whm');
        if (!in_array($tier, Service::CREATABLE[$c->tier] ?? [], true)) {
            $tier = (Service::CREATABLE[$c->tier] ?? ['whm'])[0];
        }
        $hz      = $c->hz;
        $state   = $hz->snapshot()->state;
        $choices = $hz->promotableAccounts($c->user, $c->isRoot);
        $parents = $hz->parentChoices($c->user, $c->isRoot, $tier);
        if (!$parents) {
            return self::layout($c, 'Create ' . Hierarchy::TIER_NAMES[$tier] . ' reseller', '<div class="msg err">There is nowhere to place this type of reseller yet.</div>');
        }
        $user = self::val($c, 'user', $c->req->get('user'));

        $list = '';
        foreach ($choices as $a) {
            $list .= '<option value="' . self::h($a) . '">' . self::h($a . ' — ' . ($hz->snapshot()->accounts[$a]['domain'] ?? '')) . '</option>';
        }
        $body = '<form class="box" method="post" action="app.cgi?view=create&amp;tier=' . $tier . '">' . self::hidden($c, 'create')
            . '<input type="hidden" name="tier" value="' . $tier . '">'
            . '<div class="row"><label for="user">cPanel account<small>An existing account to turn into a reseller</small></label>'
            . '<div><input type="text" id="user" name="user" list="accts" required autocomplete="off" value="' . self::h($user) . '"><datalist id="accts">' . $list . '</datalist></div></div>'
            . self::parentRow($c, $parents, self::val($c, 'parent', $c->isRoot ? $parents[0] : $c->user))
            . self::ownerRow($c, self::val($c, 'owner', (string)$state['settings']['default_owner']))
            . self::aclRow($c, self::val($c, 'acl', (string)$state['settings']['default_acl']), true)
            . self::limitRows($c, $tier, [])
            . '<div class="actions"><button class="btn" type="submit">Create ' . Hierarchy::TIER_NAMES[$tier] . ' reseller</button><a class="btn light" href="app.cgi">Cancel</a></div></form>';
        return self::layout($c, 'Create ' . Hierarchy::TIER_NAMES[$tier] . ' reseller', $body);
    }

    private static function edit(Context $c): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        if (!$hz->isManaged($user)) {
            return self::layout($c, 'Edit ' . $user, '<div class="msg err">This is a plain WHM reseller. Use “Manage as WHM” on the dashboard first.</div>');
        }
        $rec  = $hz->record($user);
        $tier = (string)$rec['tier'];
        $body = '<form class="box" method="post" action="app.cgi?view=edit&amp;user=' . rawurlencode($user) . '">' . self::hidden($c, 'edit')
            . '<input type="hidden" name="user" value="' . self::h($user) . '">'
            . '<div class="row"><label>Reseller</label><div><strong>' . self::h($user) . '</strong> — ' . Hierarchy::TIER_NAMES[$tier] . ' under ' . self::h($hz->parent($user)) . '</div></div>'
            . self::ownerRow($c, self::val($c, 'owner', (string)($rec['owner_mode'] ?? 'self')))
            . self::aclRow($c, self::val($c, 'acl', (string)($rec['acl'] ?? '')), false)
            . self::limitRows($c, $tier, (array)($rec['limits'] ?? []))
            . '<div class="actions"><button class="btn" type="submit">Save</button><a class="btn light" href="app.cgi">Cancel</a></div></form>';
        return self::layout($c, 'Edit ' . Hierarchy::TIER_NAMES[$tier] . ' reseller ' . $user, $body);
    }

    /** @param string[] $parents */
    private static function parentRow(Context $c, array $parents, string $current): string
    {
        $opts = '';
        foreach ($parents as $p) {
            $label = $p === 'root' ? 'root (top level)' : $p . ' (' . Hierarchy::TIER_NAMES[(string)$c->hz->tier($p)] . ')';
            $opts .= '<option value="' . self::h($p) . '"' . ($p === $current ? ' selected' : '') . '>' . self::h($label) . '</option>';
        }
        return '<div class="row"><label for="parent">Place under<small>Whose limits this reseller counts against</small></label><select id="parent" name="parent">' . $opts . '</select></div>';
    }

    private static function ownerRow(Context $c, string $current, string $name = "owner", string $label = "Account owner"): string
    {
        $labels = ['self' => 'The reseller owns its own account', 'parent' => 'The reseller above owns it'];
        if ($c->isRoot) {
            $labels['root'] = 'root owns it';
        }
        $opts = '';
        foreach ($labels as $k => $v) {
            $opts .= '<option value="' . $k . '"' . ($k === $current ? ' selected' : '') . '>' . self::h($v) . '</option>';
        }
        return '<div class="row"><label for="' . $name . '">' . self::h($label) . '<small>Who owns the reseller’s own cPanel account</small></label><select id="' . $name . '" name="' . $name . '">' . $opts . '</select></div>';
    }

    private static function aclRow(Context $c, string $current, bool $isNew, string $name = "acl", string $label = "ACL list", string $hint = "What the reseller may do in WHM"): string
    {
        $settings = $c->hz->snapshot()->state['settings'];
        $names    = $c->isRoot ? Acl::lists() : (array)$settings['allowed_acls'];
        $opts     = '<option value="">' . ($isNew ? '(none)' : '(keep current)') . '</option>';
        if (!$isNew && $current !== '' && !in_array($current, $names, true)) {
            $names[] = $current;
        }
        foreach ($names as $n) {
            $n     = (string)$n;
            $root  = in_array('all', Acl::privileges($n), true);
            $opts .= '<option value="' . self::h($n) . '"' . ($n === $current ? ' selected' : '') . '>' . self::h($n . ($root ? '  (root access!)' : '')) . '</option>';
        }
        return '<div class="row"><label for="' . $name . '">' . self::h($label) . '<small>' . self::h($hint) . '</small></label><select id="' . $name . '" name="' . $name . '">' . $opts . '</select></div>';
    }

    /** @param array<string,mixed> $limits */
    private static function limitRows(Context $c, string $tier, array $limits): string
    {
        $out  = '';
        $mine = $c->isRoot ? [] : (array)($c->hz->record($c->user)['limits'] ?? []);
        foreach (Hierarchy::LIMIT_KEYS[$tier] as $k) {
            $cur = array_key_exists($k, $limits) && $limits[$k] !== null ? (string)$limits[$k] : '';
            // A reseller can only hand out what it has, so show its own limit as the ceiling.
            $max  = isset($mine[$k]) ? (int)$mine[$k] : null;
            $hint = $max === null ? 'Leave empty for unlimited' : 'Up to ' . number_format($max) . ' (your limit)';
            $out .= '<div class="row"><label for="' . $k . '">' . self::h(Hierarchy::LIMIT_LABELS[$k]) . '<small>' . self::h($hint) . '</small></label>'
                . '<input type="number" min="0" step="1"' . ($max === null ? '' : ' max="' . $max . '" required') . ' id="' . $k . '" name="' . $k . '" value="' . self::h(self::val($c, $k, $cur)) . '" placeholder="' . ($max === null ? 'Unlimited' : '') . '"></div>';
        }
        foreach (['oversell_disk' => 'Allow disk overselling', 'oversell_bw' => 'Allow bandwidth overselling'] as $k => $label) {
            $on   = $c->refill ? $c->req->post($k) === '1' : !empty($limits[$k]);
            $out .= '<div class="row"><label for="' . $k . '">' . $label . '</label><div><input type="checkbox" id="' . $k . '" name="' . $k . '" value="1"' . ($on ? ' checked' : '') . '></div></div>';
        }
        return $out;
    }

    // --------------------------------------------------------- confirm pages

    private static function tierChange(Context $c): string
    {
        $user = $c->req->get('user');
        $to   = $c->req->get('to');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user) || !in_array($to, Validate::TIERS, true)) {
            return self::notAllowed($c);
        }
        $from = (string)$hz->tier($user);
        if (!Service::canChangeTier($c->tier, $from, $to)) {
            return self::notAllowed($c);
        }
        $moving = [];
        foreach ($hz->children($user) as $child) {
            if (!in_array($to, Hierarchy::PARENT_TIERS[(string)$hz->tier($child)], true)) {
                $moving[] = $child;
            }
        }
        $note = $moving ? '<p>These resellers cannot stay under a ' . Hierarchy::TIER_NAMES[$to] . ' reseller and will move up one level: <strong>' . self::h(implode(', ', $moving)) . '</strong>.</p>' : '';
        $body = '<form class="box" method="post" action="app.cgi?view=tier&amp;user=' . rawurlencode($user) . '&amp;to=' . $to . '">' . self::hidden($c, 'tier')
            . '<input type="hidden" name="user" value="' . self::h($user) . '"><input type="hidden" name="to" value="' . $to . '">'
            . '<p>Change <strong>' . self::h($user) . '</strong> from ' . Hierarchy::TIER_NAMES[$from] . ' to ' . Hierarchy::TIER_NAMES[$to] . ' reseller.</p>'
            . $note . '<p class="muted">Limits that still apply are kept. Check them on the Edit page afterwards.</p>'
            . '<div class="actions"><button class="btn" type="submit">Change type</button><a class="btn light" href="app.cgi">Cancel</a></div></form>';
        return self::layout($c, 'Change reseller type', $body);
    }

    private static function remove(Context $c): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        $parent   = $hz->parent($user);
        $accounts = $hz->ownedAccounts($user);
        $children = $hz->children($user);
        $body = '<form class="box" method="post" action="app.cgi?view=remove&amp;user=' . rawurlencode($user) . '" data-confirm="Remove reseller rights from ' . self::h($user) . '?">' . self::hidden($c, 'remove')
            . '<input type="hidden" name="user" value="' . self::h($user) . '">'
            . '<p><strong>' . self::h($user) . '</strong> will become an ordinary cPanel account. Its website, email and files are not touched.</p>'
            . '<ul><li>' . count($accounts) . ' account(s) it owns will be moved to <strong>' . self::h($parent) . '</strong>.</li>'
            . ($children ? '<li>Resellers under it move up to <strong>' . self::h($parent) . '</strong>: ' . self::h(implode(', ', $children)) . '.</li>' : '')
            . '</ul><label><input type="checkbox" name="confirm" value="1"> I understand</label>'
            . '<div class="actions"><button class="btn danger" type="submit">Remove reseller rights</button><a class="btn light" href="app.cgi">Cancel</a></div></form>';
        return self::layout($c, 'Remove reseller rights', $body);
    }

    private static function suspend(Context $c, bool $on): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        $below = $hz->subtree($user);
        $word  = $on ? 'Suspend' : 'Unsuspend';
        $body  = '<form class="box" method="post" action="app.cgi?view=' . ($on ? 'suspend' : 'unsuspend') . '&amp;user=' . rawurlencode($user) . '" data-confirm="' . $word . ' ' . self::h($user) . ' and everything under it?">'
            . self::hidden($c, $on ? 'suspend' : 'unsuspend') . '<input type="hidden" name="user" value="' . self::h($user) . '">'
            . '<p>' . $word . ' <strong>' . self::h($user) . '</strong> and every account it owns'
            . ($below ? ', plus these resellers and their accounts: <strong>' . self::h(implode(', ', $below)) . '</strong>' : '') . '.</p>'
            . ($on ? '<div class="row"><label for="reason">Reason</label><input type="text" id="reason" name="reason" maxlength="200"></div>' : '')
            . '<div class="actions"><button class="btn' . ($on ? ' danger' : '') . '" type="submit">' . $word . '</button><a class="btn light" href="app.cgi">Cancel</a></div></form>';
        return self::layout($c, $word . ' reseller', $body);
    }

    private static function accounts(Context $c): string
    {
        $user = $c->req->get('user');
        $hz   = $c->hz;
        if (!Validate::isUsername($user) || !$hz->canManage($c->user, $c->isRoot, $user)) {
            return self::notAllowed($c);
        }
        $snap = $hz->snapshot();
        $rows = '';
        foreach ($hz->ownedAccounts($user) as $a) {
            $acct = $snap->accounts[$a];
            $rows .= '<tr><td>' . self::h($a) . (($snap->resellers[$a] ?? false) ? ' <span class="tag">reseller</span>' : '') . '</td><td>' . self::h($acct['domain']) . '</td><td>' . self::h($acct['plan'])
                . '</td><td class="num">' . self::h(self::mb($acct['disk_mb'])) . '</td><td class="num">' . self::h(self::mb($snap->bw[$a] ?? 0.0)) . '</td><td>'
                . ($acct['suspended'] ? '<span class="tag s">Suspended</span>' : '<span class="tag">Active</span>') . '</td></tr>';
        }
        $body = $rows === '' ? '<p class="muted">This reseller owns no accounts.</p>'
            : '<table><tr><th>Username</th><th>Domain</th><th>Package</th><th>Disk</th><th>Bandwidth</th><th>Status</th></tr>' . $rows . '</table>';
        return self::layout($c, 'Accounts owned by ' . $user, $body);
    }

    // -------------------------------------------------------- root-only pages

    private static function settings(Context $c): string
    {
        $s       = $c->hz->snapshot()->state['settings'];
        $allowed = $c->refill ? $c->req->postList('allowed_acls') : (array)$s['allowed_acls'];
        $checks  = '';
        foreach (Acl::lists() as $n) {
            $root    = in_array('all', Acl::privileges($n), true);
            $checks .= '<label style="display:block"><input type="checkbox" name="allowed_acls[]" value="' . self::h($n) . '"' . (in_array($n, $allowed, true) ? ' checked' : '') . '> ' . self::h($n) . ($root ? ' <span class="tag s">root access</span>' : '') . '</label>';
        }
        if ($checks === '') {
            $checks = '<span class="muted">No ACL lists saved yet. Create them in WHM under Edit Reseller Nameservers and Privileges.</span>';
        }
        $deny = $c->refill ? $c->req->post('deny_root_acl') === '1' : !empty($s['deny_root_acl']);
        $body = '<form class="box" method="post" action="app.cgi?view=settings">' . self::hidden($c, 'settings')
            . self::aclRow($c, self::val($c, 'default_acl', (string)$s['default_acl']), true, 'default_acl', 'Default ACL list', 'Used when none is chosen')
            . '<div class="row"><label>ACL lists resellers may give<small>Alpha and Master resellers can only assign these</small></label><div>' . $checks . '</div></div>'
            . self::ownerRow($c, self::val($c, 'default_owner', (string)$s['default_owner']), 'default_owner', 'Default account owner')
            . '<div class="row"><label for="deny_root_acl">Never give root access<small>Refuse ACL lists that include “all”</small></label><div><input type="checkbox" id="deny_root_acl" name="deny_root_acl" value="1"' . ($deny ? ' checked' : '') . '></div></div>'
            . '<div class="actions"><button class="btn" type="submit">Save settings</button></div></form>';
        return self::layout($c, 'Settings', $body);
    }

    private static function log(Context $c): string
    {
        $rows = '';
        foreach (Audit::tail($c->dataDir, 300) as $e) {
            $rows .= '<tr><td class="num">' . self::h((string)($e['time'] ?? '')) . '</td><td>' . self::h((string)($e['actor'] ?? '')) . '</td><td>' . self::h((string)($e['ip'] ?? ''))
                . '</td><td>' . self::h((string)($e['action'] ?? '')) . '</td><td>' . self::h((string)($e['target'] ?? '')) . '</td><td>'
                . (!empty($e['ok']) ? '<span class="tag">OK</span>' : '<span class="tag s">Failed</span>') . '</td><td>' . self::h((string)($e['detail'] ?? '')) . '</td></tr>';
        }
        $body = $rows === '' ? '<p class="muted">Nothing logged yet.</p>'
            : '<table><tr><th>Time</th><th>User</th><th>IP</th><th>Action</th><th>Target</th><th>Result</th><th>Detail</th></tr>' . $rows . '</table>';
        return self::layout($c, 'Activity log', $body);
    }

    private static function notAllowed(Context $c): string
    {
        return self::layout($c, 'Not available', '<div class="msg err">That reseller does not exist or you do not manage it.</div>');
    }
}
