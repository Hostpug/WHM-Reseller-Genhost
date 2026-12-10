<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * Pages for the tools: history charts, moving accounts, backups and transfers.
 * Used by View, so it shares View's layout and helpers.
 */
trait ViewTools
{
    // ------------------------------------------------------------------ charts

    /** Range picker for the history charts: 1, 7, 30 or 90 days. */
    private static function range(Context $c, array $allowed, int $default): int
    {
        $r = (int)$c->req->get('range', (string)$default);
        return in_array($r, $allowed, true) ? $r : $default;
    }

    private static function rangeLinks(int $current, array $allowed): string
    {
        $out = '';
        foreach ($allowed as $d) {
            $out .= '<a class="btn sm ' . ($d === $current ? 'pri' : 'sec') . '" href="app.cgi?range=' . $d . '">' . ($d === 1 ? '24 hours' : $d . ' days') . '</a>';
        }
        return '<div class="tools">' . $out . '</div>';
    }

    /**
     * A simple area chart as inline SVG (no outside scripts or fonts).
     * @param array<int,array{0:int,1:float}> $pts [timestamp, value]
     */
    private static function chart(string $title, array $pts, string $color, bool $isMb = false, bool $decimals = false): string
    {
        $head = '<div class="ch-h"><span>' . self::h($title) . '</span>';
        if (count($pts) < 2) {
            return '<div class="chart">' . $head . '</div><div class="ch-empty">Not enough data yet. Figures are collected every 15 minutes.</div></div>';
        }
        // At most 240 points.
        if (count($pts) > 240) {
            $step = (int)ceil(count($pts) / 240);
            $pts  = array_values(array_filter($pts, function ($k) use ($step) {
                return $k % $step === 0;
            }, ARRAY_FILTER_USE_KEY));
        }
        $last = end($pts);
        $fmt  = function (float $v) use ($isMb, $decimals): string {
            return $isMb ? self::mb($v) : ($decimals ? number_format($v, 2) : number_format($v));
        };
        $head .= '<b>' . self::h($fmt((float)$last[1])) . '</b></div>';

        $w = 640;
        $h = 200;
        $l = 58;
        $r = 12;
        $t = 12;
        $b = 26;
        $t0 = (int)$pts[0][0];
        $t1 = max($t0 + 1, (int)$last[0]);
        $max = 0.0;
        foreach ($pts as $p) {
            $max = max($max, (float)$p[1]);
        }
        $max = self::niceMax($max);
        $x = function (int $ts) use ($t0, $t1, $l, $r, $w): float {
            return $l + ($ts - $t0) / ($t1 - $t0) * ($w - $l - $r);
        };
        $y = function (float $v) use ($max, $t, $b, $h): float {
            return $h - $b - ($v / $max) * ($h - $t - $b);
        };
        $line = '';
        foreach ($pts as $i => $p) {
            $line .= ($i === 0 ? 'M' : 'L') . round($x((int)$p[0]), 1) . ',' . round($y((float)$p[1]), 1);
        }
        $area = $line . 'L' . round($x($t1), 1) . ',' . ($h - $b) . 'L' . $l . ',' . ($h - $b) . 'Z';

        $grid = '';
        for ($i = 0; $i <= 4; $i++) {
            $v  = $max * $i / 4;
            $yy = round($y($v), 1);
            $grid .= '<line x1="' . $l . '" y1="' . $yy . '" x2="' . ($w - $r) . '" y2="' . $yy . '" class="gl"/>'
                . '<text x="' . ($l - 8) . '" y="' . ($yy + 4) . '" text-anchor="end">' . self::h($fmt($v)) . '</text>';
        }
        $span = $t1 - $t0;
        $ticks = $span < 3600 ? [0, 3] : [0, 1, 2, 3];
        foreach ($ticks as $i) {
            $ts   = (int)($t0 + $span * $i / 3);
            $grid .= '<text x="' . round($x($ts), 1) . '" y="' . ($h - 6) . '" text-anchor="' . ($i === 0 ? 'start' : ($i === 3 ? 'end' : 'middle')) . '">'
                . self::h(date($span <= 2 * 86400 ? 'H:i' : 'd M', $ts)) . '</text>';
        }
        $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . self::h($title) . ' chart">'
            . $grid . '<path d="' . $area . '" fill="' . $color . '" fill-opacity=".12"/><path d="' . $line . '" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linejoin="round"/>'
            . '<circle cx="' . round($x((int)$last[0]), 1) . '" cy="' . round($y((float)$last[1]), 1) . '" r="3.5" fill="' . $color . '"/></svg>';
        return '<div class="chart">' . $head . $svg . '</div>';
    }

    private static function niceMax(float $v): float
    {
        if ($v <= 0) {
            return 1.0;
        }
        $mag  = pow(10, floor(log10($v)));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($v <= $m * $mag) {
                return $m * $mag;
            }
        }
        return 10 * $mag;
    }

    private static function serverCharts(Context $c): string
    {
        $range = self::range($c, [1, 7, 30, 90], 7);
        $pts   = Collector::serverHistory($c->dataDir, $range);
        $col   = function (string $k) use ($pts): array {
            $out = [];
            foreach ($pts as $p) {
                $out[] = [(int)$p['t'], (float)($p[$k] ?? 0)];
            }
            return $out;
        };
        $usage = Snapshot::readUsage($c->dataDir);
        $when  = isset($usage['time']) ? 'Last collected ' . self::ago((int)$usage['time']) . '.' : 'The background job has not run yet.';
        return '<section class="card"><div class="card-h"><div><h2>Server history</h2><p>' . self::h($when) . '</p></div>' . self::rangeLinks($range, [1, 7, 30, 90]) . '</div>'
            . '<div class="card-b charts">'
            . self::chart($range > 7 ? 'Load average (daily peak)' : 'Load average', $col('load'), '#c9301f', false, true)
            . self::chart('cPanel accounts', $col('accounts'), '#b45309')
            . self::chart('Disk used by accounts', $col('disk_mb'), '#0369a1', true)
            . self::chart('Bandwidth this month', $col('bw_mb'), '#be185d', true)
            . '</div></section>';
    }

    private static function branchCharts(Context $c, string $user): string
    {
        $range = self::range($c, [30, 90], 30);
        $rows  = Collector::branchHistory($c->dataDir, $user, $range);
        $col   = function (int $i) use ($rows): array {
            $out = [];
            foreach ($rows as $r) {
                $out[] = [$r[0], $r[$i]];
            }
            return $out;
        };
        return '<section class="card"><div class="card-h"><div><h2>Branch history</h2><p>One figure per day for your whole branch.</p></div>' . self::rangeLinks($range, [30, 90]) . '</div>'
            . '<div class="card-b charts">'
            . self::chart('cPanel accounts', $col(1), '#b45309')
            . self::chart('Disk used', $col(2), '#0369a1', true)
            . self::chart('Bandwidth this month', $col(3), '#be185d', true)
            . '</div></section>';
    }

    private static function ago(int $ts): string
    {
        $s = max(0, time() - $ts);
        if ($s < 90) {
            return 'just now';
        }
        if ($s < 5400) {
            return round($s / 60) . ' minutes ago';
        }
        if ($s < 172800) {
            return round($s / 3600) . ' hours ago';
        }
        return round($s / 86400) . ' days ago';
    }

    // ------------------------------------------------------------ move accounts

    private static function movePage(Context $c): string
    {
        $hz     = $c->hz;
        $snap   = $hz->snapshot();
        $owners = Service::ownerChoicesFor($hz, $c->user, $c->isRoot);

        $accts = '';
        foreach ($snap->accounts as $u => $a) {
            $u = (string)$u;
            if (!isset($snap->resellers[$u]) && $hz->accountInScope($c->user, $c->isRoot, $u)) {
                $accts .= '<option value="' . self::h($u) . '">' . self::h($u . ' — ' . $a['domain'] . ' (owner: ' . $a['owner'] . ')') . '</option>';
            }
        }
        $dest = '';
        foreach ($owners as $o) {
            $label = $o === 'root' ? 'root' : $o . ($hz->isManaged($o) ? ' (' . Hierarchy::TIER_NAMES[(string)$hz->tier($o)] . ')' : '');
            $dest .= '<option value="' . self::h($o) . '">' . self::h($label) . '</option>';
        }
        $acctForm = $accts === '' ? self::emptyState('users', 'No accounts to move', 'Accounts you manage will appear here.')
            : '<form method="post" action="app.cgi?view=move">' . self::hidden($c, 'move_account') . '<div class="card-b"><div class="grid2">'
            . self::field('account', 'Account', '<select id="account" name="account" required>' . $accts . '</select>', 'Websites, email and files are not touched; only the owner changes.')
            . self::field('to', 'Give it to', '<select id="to" name="to" required>' . $dest . '</select>', 'The new owner’s limits, and those above it, are checked first.')
            . '</div></div><div class="cf-foot" style="padding:16px 20px"><button class="btn pri" type="submit">' . self::icon('move') . 'Move account</button></div></form>';

        $resOpts = '';
        foreach ($hz->subtree($c->isRoot ? 'root' : $c->user) as $r) {
            if ($hz->isManaged($r) && $hz->canManage($c->user, $c->isRoot, $r)) {
                $t = (string)$hz->tier($r);
                $resOpts .= '<option value="' . self::h($r) . '" data-tier="' . $t . '">' . self::h($r . ' (' . Hierarchy::TIER_NAMES[$t] . ', under ' . $hz->parent($r) . ')') . '</option>';
            }
        }
        $parents = [];
        foreach (['alpha', 'master', 'whm'] as $t) {
            foreach ($hz->parentChoices($c->user, $c->isRoot, $t) as $p) {
                $parents[$p][] = $t;
            }
        }
        $parOpts = '';
        foreach ($parents as $p => $tiers) {
            $label = $p === 'root' ? 'root (top level)' : $p . ' (' . Hierarchy::TIER_NAMES[(string)$hz->tier((string)$p)] . ')';
            $parOpts .= '<option value="' . self::h((string)$p) . '" data-for="' . implode(' ', $tiers) . '">' . self::h($label) . '</option>';
        }
        $resForm = $resOpts === '' ? self::emptyState('stack', 'No resellers to move', 'Resellers in your branch will appear here.')
            : '<form method="post" action="app.cgi?view=move" id="move-res">' . self::hidden($c, 'move_reseller') . '<div class="card-b"><div class="grid2">'
            . self::field('mv-user', 'Reseller', '<select id="mv-user" name="user" required>' . $resOpts . '</select>', 'Its accounts and every reseller under it move along.')
            . self::field('mv-parent', 'Place under', '<select id="mv-parent" name="parent" required>' . $parOpts . '</select>', 'Alpha sits under root; Master under root or an Alpha; WHM under root, an Alpha or a Master.')
            . '</div></div><div class="cf-foot" style="padding:16px 20px"><button class="btn pri" type="submit">' . self::icon('move') . 'Move reseller</button></div></form>';

        $body = '<section class="card"><div class="card-h"><div><h2>Move a cPanel account</h2><p>Give an account to another reseller in your branch.</p></div></div>' . $acctForm . '</section>'
            . '<section class="card"><div class="card-h"><div><h2>Move a reseller</h2><p>Place a reseller, with everything under it, under a different parent.</p></div></div>' . $resForm . '</section>';
        return self::layout($c, 'Move accounts', $body, ['tab' => 'move', 'sub' => 'Change who owns an account, or where a reseller sits in the hierarchy.']);
    }

    // ----------------------------------------------------------------- backups

    private static function statusTag(string $status): string
    {
        $map = ['queued' => ['t-plain', 'Waiting'], 'running' => ['t-master', 'Running'], 'done' => ['st-ok', 'Done'], 'failed' => ['st-off', 'Failed']];
        $m   = $map[$status] ?? ['t-plain', $status];
        return '<span class="pill ' . $m[0] . '"><i class="dot"></i>' . self::h($m[1]) . '</span>';
    }

    private static function when(array $job): string
    {
        $ts = (int)($job['finished'] ?? ($job['started'] ?? $job['created']));
        return date('d M Y, H:i', $ts);
    }

    private static function backupsPage(Context $c): string
    {
        if (!$c->canBackup) {
            return self::notAllowed($c);
        }
        $hz    = $c->hz;
        $snap  = $hz->snapshot();
        $jobs  = new Jobs($c->dataDir);
        $state = $snap->state['settings'];

        $opts = '';
        foreach ($snap->accounts as $u => $a) {
            $u = (string)$u;
            if ($u === $c->user || $hz->accountInScope($c->user, $c->isRoot, $u)) {
                $opts .= '<option value="' . self::h($u) . '">' . self::h($u . ' — ' . $a['domain']) . '</option>';
            }
        }
        $form = '<form method="post" action="app.cgi?view=backups">' . self::hidden($c, 'backup') . '<div class="card-b"><div class="grid2">'
            . self::field('account', 'Account', '<select id="account" name="account" required>' . $opts . '</select>',
                'A full cPanel backup (files, databases, email, DNS). Kept ' . (int)$state['backup_retention_days'] . ' days; the newest ' . (int)$state['backup_max_per_account'] . ' per account.')
            . '</div></div><div class="cf-foot" style="padding:16px 20px"><button class="btn pri" type="submit">' . self::icon('archive') . 'Back up now</button></div></form>';

        $rows   = '';
        $active = false;
        foreach ($jobs->all() as $j) {
            if (!in_array($j['type'] ?? '', ['backup', 'restore'], true) || !Service::canSeeBackup($hz, $j, $c->user, $c->isRoot)) {
                continue;
            }
            $active = $active || in_array($j['status'], Jobs::ACTIVE, true);
            $acts   = '';
            if ($j['type'] === 'backup' && Jobs::archivePath($j) !== null) {
                $id    = self::h((string)$j['id']);
                $acts .= '<a class="btn sec sm" href="app.cgi?view=download&amp;id=' . $id . '">' . self::icon('download') . 'Download</a>'
                    . '<form method="post" action="app.cgi?view=backups" data-confirm="Restore ' . self::h((string)$j['account']) . ' from this backup? Its current files, databases and email are replaced.">'
                    . self::hidden($c, 'restore') . '<input type="hidden" name="id" value="' . $id . '"><button class="btn sec sm" type="submit">' . self::icon('restore') . 'Restore</button></form>'
                    . '<form method="post" action="app.cgi?view=backups" data-confirm="Delete this backup?">' . self::hidden($c, 'backup_delete')
                    . '<input type="hidden" name="id" value="' . $id . '"><button class="btn sec sm ico" type="submit" aria-label="Delete backup">' . self::icon('trash') . '</button></form>';
            }
            $size  = isset($j['size']) ? self::mb((float)$j['size'] / 1048576) : '—';
            $rows .= '<tr><td><b style="color:var(--ink)">' . self::h((string)$j['account']) . '</b></td>'
                . '<td>' . ($j['type'] === 'backup' ? '<span class="chip">Backup</span>' : '<span class="chip">Restore</span>') . '</td>'
                . '<td class="hide-sm">' . self::h((string)$j['actor']) . '</td><td class="nw">' . self::h(self::when($j)) . '</td>'
                . '<td class="nw hide-sm">' . self::h($j['type'] === 'backup' ? $size : '') . '</td><td>' . self::statusTag((string)$j['status']) . '</td>'
                . '<td class="det hide-md">' . self::h((string)$j['message']) . '</td><td><div class="acts">' . $acts . '</div></td></tr>';
        }
        $table = $rows === '' ? self::emptyState('archive', 'No backups yet', 'Backups you make appear here, ready to download or restore.')
            : '<div class="tw"><table class="tbl"><thead><tr><th>Account</th><th>Type</th><th class="hide-sm">By</th><th>When</th><th class="hide-sm">Size</th><th>Status</th><th class="hide-md">Details</th><th class="r"><span hidden>Actions</span></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';

        $body = '<section class="card"><div class="card-h"><div><h2>Make a backup</h2><p>Runs in the background; you can leave this page.</p></div></div>' . $form . '</section>'
            . '<section class="card"' . ($active ? ' data-refresh="app.cgi?view=backups"' : '') . '><div class="card-h"><div><h2>Backups and restores</h2><p>'
            . ($active ? 'Updating every 10 seconds while a job runs.' : 'Only backups made here can be restored, and only if unchanged since.') . '</p></div></div>' . $table . '</section>';
        return self::layout($c, 'Backups', $body, ['tab' => 'backups', 'sub' => 'Back up, download and restore the accounts in your branch.']);
    }

    // --------------------------------------------------------------- transfers

    private static function transfersPage(Context $c): string
    {
        if (!$c->canTransfer) {
            return self::notAllowed($c);
        }
        $hz   = $c->hz;
        $dest = '';
        foreach (Service::ownerChoicesFor($hz, $c->user, $c->isRoot) as $o) {
            $sel   = self::val($c, 'owner', $c->isRoot ? 'root' : $c->user) === $o ? ' selected' : '';
            $dest .= '<option value="' . self::h($o) . '"' . $sel . '>' . self::h($o) . '</option>';
        }
        $form = '<form method="post" action="app.cgi?view=transfers" autocomplete="off">' . self::hidden($c, 'transfer') . '<div class="card-b"><div class="grid2">'
            . self::field('host', 'Remote server', '<input type="text" id="host" name="host" required spellcheck="false" placeholder="server.example.com" value="' . self::h(self::val($c, 'host', '')) . '">', 'Hostname or IP address of the other cPanel server.')
            . self::field('remote_user', 'cPanel username there', '<input type="text" id="remote_user" name="remote_user" required spellcheck="false" value="' . self::h(self::val($c, 'remote_user', '')) . '">', 'The account to copy.')
            . self::field('password', 'cPanel password there', '<input type="password" id="password" name="password" required autocomplete="new-password">', 'Used once to sign in. It is not saved anywhere.')
            . self::field('local_user', 'Username on this server', '<input type="text" id="local_user" name="local_user" spellcheck="false" placeholder="Same as remote" value="' . self::h(self::val($c, 'local_user', '')) . '">', 'Optional. Must not exist here yet.')
            . self::field('owner', 'Give it to', '<select id="owner" name="owner">' . $dest . '</select>', 'Counted against this reseller’s limits and those above it.')
            . '</div></div><div class="cf-foot" style="padding:16px 20px"><button class="btn pri" type="submit">' . self::icon('globe') . 'Start transfer</button></div></form>';

        $rows   = '';
        $active = false;
        foreach ((new Jobs($c->dataDir))->all('transfer') as $j) {
            if (!Service::canSeeBackup($hz, $j, $c->user, $c->isRoot)) {
                continue;
            }
            $active = $active || in_array($j['status'], Jobs::ACTIVE, true);
            $rows  .= '<tr><td><b style="color:var(--ink)">' . self::h((string)$j['account']) . '</b><div class="mu" style="font-size:12.5px">from ' . self::h((string)$j['remote_user'] . '@' . (string)$j['host']) . '</div></td>'
                . '<td class="hide-sm">' . self::h((string)$j['owner']) . '</td><td class="hide-sm">' . self::h((string)$j['actor']) . '</td><td class="nw">' . self::h(self::when($j)) . '</td>'
                . '<td>' . self::statusTag((string)$j['status']) . '</td><td class="det hide-md">' . self::h((string)$j['message']) . '</td></tr>';
        }
        $table = $rows === '' ? self::emptyState('globe', 'No transfers yet', 'Transfers you start appear here with their progress.')
            : '<div class="tw"><table class="tbl"><thead><tr><th>Account</th><th class="hide-sm">Given to</th><th class="hide-sm">By</th><th>Started</th><th>Status</th><th class="hide-md">Details</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';

        $body = '<div class="note info">' . self::icon('info') . '<div><b>How it works</b>WHM’s Transfer Tool signs in to the other server as that cPanel account and copies it here. '
            . 'The other server must accept connections from this one on port 2087. ' . ($c->isRoot ? '' : 'Accounts are restored in restricted mode for safety.') . '</div></div>'
            . '<section class="card"><div class="card-h"><div><h2>Transfer an account from another server</h2></div></div>' . $form . '</section>'
            . '<section class="card"' . ($active ? ' data-refresh="app.cgi?view=transfers"' : '') . '><div class="card-h"><div><h2>Transfers</h2><p>'
            . ($active ? 'Updating every 10 seconds while a transfer runs.' : 'Recent transfers into your branch.') . '</p></div></div>' . $table . '</section>';
        return self::layout($c, 'Transfers', $body, ['tab' => 'transfers', 'sub' => 'Bring cPanel accounts over from another server.']);
    }
}
