<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * Every change the plugin makes. Each action:
 *  1. re-reads the state under an exclusive lock,
 *  2. checks the logged-in user may act on the target,
 *  3. validates every input,
 *  4. makes the WHM API calls (argument arrays, no shell),
 *  5. saves the state and writes the activity log.
 */
final class Service
{
    /** Which reseller types each logged-in role may create. */
    public const CREATABLE = [
        'root'   => ['alpha', 'master', 'whm'],
        'alpha'  => ['master', 'whm'],
        'master' => ['whm'],
    ];

    private WhmApi $api;
    private Store $store;
    private Audit $audit;
    private string $actor;
    private bool $isRoot;
    private string $actorTier;

    public function __construct(WhmApi $api, Store $store, Audit $audit, string $actor, bool $isRoot, string $actorTier)
    {
        $this->api       = $api;
        $this->store     = $store;
        $this->audit     = $audit;
        $this->actor     = $actor;
        $this->isRoot    = $isRoot;
        $this->actorTier = $isRoot ? 'root' : $actorTier;
    }

    /** Runs one form action and logs it, whether it worked or not. */
    public function dispatch(string $action, Request $in): string
    {
        $target = $in->post('user');
        try {
            switch ($action) {
                case 'create':
                    $msg = $this->create($in);
                    break;
                case 'edit':
                    $msg = $this->edit($in);
                    break;
                case 'tier':
                    $msg = $this->changeTier($in->post('user'), $in->post('to'));
                    break;
                case 'remove':
                    $msg = $this->remove($in->post('user'), $in->post('confirm') === '1');
                    break;
                case 'suspend':
                    $msg = $this->suspend($in->post('user'), true, $in->post('reason'));
                    break;
                case 'unsuspend':
                    $msg = $this->suspend($in->post('user'), false, '');
                    break;
                case 'settings':
                    $target = '-';
                    $msg    = $this->saveSettings($in);
                    break;
                default:
                    throw new UserError('Unknown action.');
            }
        } catch (UserError | WhmApiException $e) {
            $this->audit->record($action, Validate::isUsername($target) ? $target : '?', false, $e->getMessage());
            throw $e;
        }
        $this->audit->record($action, $target === '' ? '-' : $target, true, $msg);
        return $msg;
    }

    // ------------------------------------------------------------------ import

    /**
     * Lists every WHM reseller the plugin does not know yet as a WHM reseller,
     * the way WHM itself sees it. It goes under its owner when that owner is an
     * Alpha or Master reseller, otherwise under root. Nothing is changed in WHM:
     * its current limits stay until someone saves new ones here.
     *
     * @return string[] the usernames added
     */
    public function importUnmanaged(Snapshot $snap): array
    {
        $missing = [];
        foreach (array_keys($snap->resellers) as $u) {
            $u = (string)$u;
            if ($u !== 'root' && Validate::isUsername($u) && isset($snap->accounts[$u]) && !isset($snap->state['resellers'][$u])) {
                $missing[] = $u;
            }
        }
        if (!$missing) {
            return [];
        }
        $added = $this->store->transaction(function (array &$state) use ($snap, $missing) {
            $added = [];
            foreach ($missing as $u) {
                if (isset($state['resellers'][$u])) {
                    continue;
                }
                $owner  = (string)($snap->accounts[$u]['owner'] ?? 'root');
                $otier  = (string)($state['resellers'][$owner]['tier'] ?? '');
                $parent = in_array($otier, ['alpha', 'master'], true) ? $owner : 'root';
                $state['resellers'][$u] = [
                    'tier'       => 'whm',
                    'parent'     => $parent,
                    'limits'     => ['cpanel_limit' => null, 'disk_mb' => null, 'bw_mb' => null, 'oversell_disk' => false, 'oversell_bw' => false],
                    'acl'        => '',
                    'owner_mode' => $owner === $u ? 'self' : ($owner === $parent ? 'parent' : 'root'),
                    'suspended'  => false,
                    'created'    => time(),
                    'created_by' => 'import',
                    'auto'       => true,
                ];
                $added[] = $u;
            }
            return $added;
        });
        foreach ($added as $u) {
            $this->audit->record('import', $u, true, "Found WHM reseller $u and listed it as a WHM reseller.");
        }
        return $added;
    }

    // ------------------------------------------------------------------ create

    public function create(Request $in): string
    {
        return $this->store->transaction(function (array &$state) use ($in) {
            $hz   = $this->hierarchy($state);
            $snap = $hz->snapshot();

            $tier = Validate::tier($in->post('tier'));
            if (!in_array($tier, self::CREATABLE[$this->actorTier] ?? [], true)) {
                throw new UserError('You cannot create ' . Hierarchy::TIER_NAMES[$tier] . ' resellers.');
            }
            $user = Validate::username($in->post('user'));
            if (!isset($snap->accounts[$user])) {
                throw new UserError("There is no cPanel account named $user.");
            }
            if ($hz->isManaged($user)) {
                throw new UserError("$user is already a " . Hierarchy::TIER_NAMES[(string)$hz->tier($user)] . ' reseller.');
            }
            if (!$hz->accountInScope($this->actor, $this->isRoot, $user)) {
                throw new UserError("You do not manage the account $user.");
            }

            $parent = $this->checkParent($hz, $tier, $in->post('parent', $this->isRoot ? 'root' : $this->actor));
            $limits = $this->readLimits($tier, $in);
            $acl    = $this->checkAcl($in->post('acl'), $state, true);
            $owner  = $this->checkOwner($in->post('owner', (string)$state['settings']['default_owner']));
            $this->checkAgainstParents($hz, $state, $parent, $tier, $limits, $tier, null);

            $this->applyToWhm($snap, $user, $limits, $acl, $owner, $parent, !isset($snap->resellers[$user]));

            $state['resellers'][$user] = [
                'tier'       => $tier,
                'parent'     => $parent,
                'limits'     => $limits,
                'acl'        => $acl,
                'owner_mode' => $owner,
                'suspended'  => false,
                'created'    => time(),
                'created_by' => $this->actor,
            ];
            return "$user is now a " . Hierarchy::TIER_NAMES[$tier] . ' reseller' . ($parent === 'root' ? '.' : " under $parent.");
        });
    }

    // -------------------------------------------------------------------- edit

    public function edit(Request $in): string
    {
        return $this->store->transaction(function (array &$state) use ($in) {
            $hz   = $this->hierarchy($state);
            $user = Validate::username($in->post('user'));
            $this->mustManage($hz, $user);
            if (!$hz->isManaged($user)) {
                throw new UserError("$user is not listed yet. Reload the page and try again.");
            }
            $rec    = $hz->record($user);
            $tier   = (string)$rec['tier'];
            $parent = (string)$rec['parent'];
            $limits  = $this->readLimits($tier, $in);
            $current = (string)($rec['acl'] ?? '');
            $posted  = $in->post('acl');
            // An empty or unchanged choice leaves the ACL as it is.
            $acl     = ($posted === '' || $posted === $current) ? '' : $this->checkAcl($posted, $state, false);
            $owner   = $this->checkOwner($in->post('owner', (string)($rec['owner_mode'] ?? 'self')));
            $this->checkAgainstParents($hz, $state, $parent, $tier, $limits, null, $user);

            $this->applyToWhm($hz->snapshot(), $user, $limits, $acl, $owner, $parent, false);

            $state['resellers'][$user]['limits']     = $limits;
            $state['resellers'][$user]['acl']        = $acl !== '' ? $acl : $current;
            $state['resellers'][$user]['owner_mode'] = $owner;
            unset($state['resellers'][$user]['auto']);
            return "Saved $user.";
        });
    }

    // ------------------------------------------------------------ change type

    /** @return array<string,array{to:string,who:string}> allowed changes, keyed "from>to" */
    public static function tierChanges(): array
    {
        return [
            'whm>master'   => ['to' => 'master', 'who' => 'root,alpha'],
            'whm>alpha'    => ['to' => 'alpha', 'who' => 'root'],
            'master>alpha' => ['to' => 'alpha', 'who' => 'root'],
            'alpha>master' => ['to' => 'master', 'who' => 'root'],
            'alpha>whm'    => ['to' => 'whm', 'who' => 'root'],
            'master>whm'   => ['to' => 'whm', 'who' => 'root,alpha'],
        ];
    }

    public static function canChangeTier(string $actorTier, string $from, string $to): bool
    {
        $c = self::tierChanges()[$from . '>' . $to] ?? null;
        return $c !== null && in_array($actorTier, explode(',', $c['who']), true);
    }

    public function changeTier(string $user, string $to): string
    {
        return $this->store->transaction(function (array &$state) use ($user, $to) {
            $hz   = $this->hierarchy($state);
            $user = Validate::username($user);
            $to   = Validate::tier($to);
            $this->mustManage($hz, $user);
            $from = (string)$hz->tier($user);
            if (!self::canChangeTier($this->actorTier, $from, $to)) {
                throw new UserError('You cannot change a ' . Hierarchy::TIER_NAMES[$from] . ' reseller to ' . Hierarchy::TIER_NAMES[$to] . '.');
            }
            $rec    = $hz->record($user);
            $parent = $hz->parent($user);

            // Where the reseller sits after the change.
            if ($to === 'alpha') {
                $newParent = 'root';
            } elseif ($to === 'master') {
                $newParent = $parent;
                while ($newParent !== 'root' && $hz->tier($newParent) !== 'alpha') {
                    $newParent = $hz->parent($newParent);
                }
            } else {
                $newParent = $parent;
            }

            // Keep limits that still apply; new ones start at 0 for resellers, unlimited for root.
            $old    = is_array($rec['limits'] ?? null) ? $rec['limits'] : [];
            $limits = [];
            foreach (Hierarchy::LIMIT_KEYS[$to] as $k) {
                $limits[$k] = array_key_exists($k, $old) ? $old[$k] : ($this->isRoot ? null : 0);
            }
            $limits['oversell_disk'] = !empty($old['oversell_disk']);
            $limits['oversell_bw']   = !empty($old['oversell_bw']);
            $this->checkAgainstParents($hz, $state, $newParent, $to, $limits, $to, $user);

            $this->applyToWhm($hz->snapshot(), $user, $limits, '', 'keep', $newParent, false);

            // Children that cannot stay under the new type move up one level.
            $moved = [];
            foreach ($hz->children($user) as $child) {
                $ct = (string)$hz->tier($child);
                if (!in_array($to, Hierarchy::PARENT_TIERS[$ct], true)) {
                    $state['resellers'][$child]['parent'] = $newParent;
                    $moved[] = $child;
                }
            }

            $state['resellers'][$user] = array_merge($rec, [
                'tier'       => $to,
                'parent'     => $newParent,
                'limits'     => $limits,
                'acl'        => (string)($rec['acl'] ?? ''),
                'owner_mode' => (string)($rec['owner_mode'] ?? 'self'),
                'suspended'  => !empty($rec['suspended']),
            ]);
            unset($state['resellers'][$user]['auto']);
            $msg = "$user is now a " . Hierarchy::TIER_NAMES[$to] . ' reseller.';
            if ($moved) {
                $msg .= ' Moved up to ' . ($newParent === 'root' ? 'root' : $newParent) . ': ' . implode(', ', $moved) . '.';
            }
            return $msg;
        });
    }

    // ------------------------------------------------------------------ remove

    public function remove(string $user, bool $confirmed): string
    {
        if (!$confirmed) {
            throw new UserError('Tick the confirmation box to remove reseller rights.');
        }
        return $this->store->transaction(function (array &$state) use ($user) {
            $hz   = $this->hierarchy($state);
            $user = Validate::username($user);
            $this->mustManage($hz, $user);
            $snap     = $hz->snapshot();
            $parent   = $hz->parent($user);
            $newOwner = $parent === 'root' ? 'root' : $parent;

            $accounts = $hz->ownedAccounts($user);
            foreach ($accounts as $acct) {
                $this->api->call('modifyacct', ['user' => $acct, 'owner' => $newOwner]);
            }
            if (($snap->accounts[$user]['owner'] ?? '') === $user) {
                $this->api->call('modifyacct', ['user' => $user, 'owner' => $newOwner]);
            }
            if (isset($snap->resellers[$user])) {
                $this->api->call('unsetupreseller', ['user' => $user]);
            }
            foreach ($hz->children($user) as $child) {
                $state['resellers'][$child]['parent'] = $parent;
            }
            unset($state['resellers'][$user]);
            return "Removed reseller rights from $user. " . count($accounts) . " account(s) moved to $newOwner.";
        });
    }

    // ----------------------------------------------------------------- suspend

    public function suspend(string $user, bool $on, string $reason): string
    {
        return $this->store->transaction(function (array &$state) use ($user, $on, $reason) {
            $hz   = $this->hierarchy($state);
            $user = Validate::username($user);
            $this->mustManage($hz, $user);
            $snap   = $hz->snapshot();
            $reason = Validate::reason($reason);
            if ($on && $reason === '') {
                $reason = 'Suspended by ' . $this->actor;
            }

            // Everyone below goes with it, the lowest levels first.
            $list = array_merge($hz->subtree($user), [$user]);
            usort($list, function ($a, $b) use ($hz) {
                return count($hz->ancestors($b)) <=> count($hz->ancestors($a));
            });
            $done = 0;
            foreach ($list as $r) {
                if (!isset($snap->resellers[$r])) {
                    continue;
                }
                if ($on) {
                    $this->api->call('suspendreseller', ['user' => $r, 'reason' => $reason, 'disallow' => 1]);
                } else {
                    $this->api->call('unsuspendreseller', ['user' => $r]);
                }
                if (isset($state['resellers'][$r])) {
                    $state['resellers'][$r]['suspended'] = $on;
                }
                $done++;
            }
            return ($on ? 'Suspended ' : 'Unsuspended ') . "$user and its accounts ($done reseller(s)).";
        });
    }

    // ---------------------------------------------------------------- settings

    public function saveSettings(Request $in): string
    {
        if (!$this->isRoot) {
            throw new UserError('Only root can change settings.');
        }
        return $this->store->transaction(function (array &$state) use ($in) {
            $deny    = $in->post('deny_root_acl') === '1';
            $allowed = [];
            foreach ($in->postList('allowed_acls') as $name) {
                $name = Validate::aclName($name);
                if (!Acl::exists($name)) {
                    throw new UserError("ACL list $name does not exist.");
                }
                if ($deny && in_array('all', Acl::privileges($name), true)) {
                    throw new UserError("ACL list $name grants root access (\"all\") and cannot be offered to resellers.");
                }
                $allowed[] = $name;
            }
            $default = $in->post('default_acl');
            if ($default !== '') {
                $default = Validate::aclName($default);
                if (!Acl::exists($default)) {
                    throw new UserError("ACL list $default does not exist.");
                }
                if ($deny && in_array('all', Acl::privileges($default), true)) {
                    throw new UserError("ACL list $default grants root access (\"all\").");
                }
            }
            $state['settings'] = [
                'default_acl'   => $default,
                'allowed_acls'  => array_values(array_unique($allowed)),
                'deny_root_acl' => $deny,
                'default_owner' => Validate::owner($in->post('default_owner', 'self')),
            ];
            return 'Settings saved.';
        });
    }

    // ----------------------------------------------------------------- helpers

    /** @param array<string,mixed> $state */
    private function hierarchy(array $state): Hierarchy
    {
        $this->api->forget(true);
        return new Hierarchy(Snapshot::build($this->api, $state));
    }

    private function mustManage(Hierarchy $hz, string $user): void
    {
        if (!$hz->canManage($this->actor, $this->isRoot, $user)) {
            throw new UserError("You do not manage the reseller $user.");
        }
    }

    private function checkParent(Hierarchy $hz, string $tier, string $parent): string
    {
        if ($parent === 'root') {
            if (!$this->isRoot) {
                throw new UserError('Only root can place resellers directly under root.');
            }
            if (!in_array('root', Hierarchy::PARENT_TIERS[$tier], true)) {
                throw new UserError('This type of reseller cannot sit directly under root.');
            }
            return 'root';
        }
        $parent = Validate::username($parent);
        if (!in_array($parent, $hz->parentChoices($this->actor, $this->isRoot, $tier), true)) {
            throw new UserError("A " . Hierarchy::TIER_NAMES[$tier] . " reseller cannot be placed under $parent.");
        }
        return $parent;
    }

    private function checkOwner(string $owner): string
    {
        $owner = Validate::owner($owner);
        if ($owner === 'root' && !$this->isRoot) {
            throw new UserError('Only root can make root the owner.');
        }
        return $owner;
    }

    /** @return array<string,int|bool|null> */
    private function readLimits(string $tier, Request $in): array
    {
        $limits = [];
        foreach (Hierarchy::LIMIT_KEYS[$tier] as $k) {
            $limits[$k] = Validate::limit($in->post($k), Hierarchy::LIMIT_LABELS[$k]);
        }
        $limits['oversell_disk'] = $in->post('oversell_disk') === '1';
        $limits['oversell_bw']   = $in->post('oversell_bw') === '1';
        return $limits;
    }

    /**
     * An ACL list may be given only if it exists, does not grant root ("all")
     * while that is blocked, and, for a reseller giving it, root has offered
     * it and it grants nothing the reseller lacks.
     *
     * @param array<string,mixed> $state
     */
    private function checkAcl(string $name, array $state, bool $useDefault): string
    {
        $settings = $state['settings'];
        if ($name === '' && $useDefault) {
            $name = (string)$settings['default_acl'];
        }
        if ($name === '') {
            return '';
        }
        $name = Validate::aclName($name);
        if (!Acl::exists($name)) {
            throw new UserError("ACL list $name does not exist.");
        }
        $privs = Acl::privileges($name);
        if (!empty($settings['deny_root_acl']) && in_array('all', $privs, true)) {
            throw new UserError("ACL list $name grants root access and resellers may not have it.");
        }
        if (!$this->isRoot) {
            if (!in_array($name, (array)$settings['allowed_acls'], true)) {
                throw new UserError("Root has not made ACL list $name available to resellers.");
            }
            $mine = Acl::resellerPrivileges($this->actor);
            if (!in_array('all', $mine, true)) {
                $extra = array_diff($privs, $mine);
                if ($extra) {
                    throw new UserError("ACL list $name grants privileges you do not have: " . implode(', ', $extra) . '.');
                }
            }
        }
        return $name;
    }

    /**
     * A reseller's limits cannot be bigger than the limits of anyone above it,
     * and no one above may go over their reseller counts. Root is exempt.
     *
     * @param array<string,mixed>          $state
     * @param array<string,int|bool|null>  $limits
     */
    private function checkAgainstParents(Hierarchy $hz, array $state, string $parent, string $tier, array $limits, ?string $countTier, ?string $exclude): void
    {
        if ($this->isRoot || $parent === 'root') {
            return;
        }
        $chain = array_merge([$parent], $hz->ancestors($parent));
        foreach ($chain as $a) {
            $al = (array)($state['resellers'][$a]['limits'] ?? []);
            if ($countTier !== null) {
                $usage = $hz->usage($a, $exclude);
                if ($countTier === 'master' && isset($al['master_limit']) && $usage['masters'] + 1 > (int)$al['master_limit']) {
                    throw new UserError("$a has reached its Master reseller limit ({$al['master_limit']}).");
                }
                if ($countTier === 'whm' && isset($al['whm_limit']) && $usage['whms'] + 1 > (int)$al['whm_limit']) {
                    throw new UserError("$a has reached its WHM reseller limit ({$al['whm_limit']}).");
                }
            }
            foreach (Hierarchy::LIMIT_KEYS[$tier] as $k) {
                if (!isset($al[$k])) {
                    continue; // unlimited above
                }
                if ($limits[$k] === null || $limits[$k] > (int)$al[$k]) {
                    throw new UserError(Hierarchy::LIMIT_LABELS[$k] . " cannot be more than $a's limit of {$al[$k]}.");
                }
            }
            if (!empty($limits['oversell_disk']) && empty($al['oversell_disk'])) {
                throw new UserError("$a may not oversell disk, so this reseller cannot either.");
            }
            if (!empty($limits['oversell_bw']) && empty($al['oversell_bw'])) {
                throw new UserError("$a may not oversell bandwidth, so this reseller cannot either.");
            }
        }
    }

    /**
     * Makes WHM match the plugin's view of a reseller.
     * @param array<string,int|bool|null> $limits
     */
    private function applyToWhm(Snapshot $snap, string $user, array $limits, string $acl, string $owner, string $parent, bool $setup): void
    {
        if ($setup) {
            $this->api->call('setupreseller', ['user' => $user, 'makeowner' => $owner === 'self' ? 1 : 0]);
        }
        if ($acl !== '') {
            $this->api->call('setacls', ['reseller' => $user, 'acllist' => $acl]);
        }

        $args = ['user' => $user];
        $cp   = $limits['cpanel_limit'] ?? null;
        $args['enable_account_limit'] = $cp === null ? 0 : 1;
        if ($cp !== null) {
            $args['account_limit'] = $cp;
        }
        $disk = $limits['disk_mb'] ?? null;
        $bw   = $limits['bw_mb'] ?? null;
        $args['enable_resource_limits'] = ($disk === null && $bw === null) ? 0 : 1;
        if ($disk !== null) {
            $args['diskspace_limit'] = $disk;
        }
        if ($bw !== null) {
            $args['bandwidth_limit'] = $bw;
        }
        $od = !empty($limits['oversell_disk']);
        $ob = !empty($limits['oversell_bw']);
        $args['enable_overselling']           = ($od || $ob) ? 1 : 0;
        $args['enable_overselling_diskspace'] = $od ? 1 : 0;
        $args['enable_overselling_bandwidth'] = $ob ? 1 : 0;
        $this->api->call('setresellerlimits', $args);

        if ($owner !== 'keep') {
            $want = $owner === 'self' ? $user : ($owner === 'root' || $parent === 'root' ? 'root' : $parent);
            if (($snap->accounts[$user]['owner'] ?? '') !== $want && !($setup && $owner === 'self')) {
                $this->api->call('modifyacct', ['user' => $user, 'owner' => $want]);
            }
        }
    }
}
