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
                case 'move_account':
                    $target = $in->post('account');
                    $msg    = $this->moveAccount($in->post('account'), $in->post('to'));
                    break;
                case 'move_reseller':
                    $msg = $this->moveReseller($in->post('user'), $in->post('parent'));
                    break;
                case 'backup':
                    $target = $in->post('account');
                    $msg    = $this->requestBackup($in->post('account'));
                    break;
                case 'restore':
                    $target = $in->post('id');
                    $msg    = $this->requestRestore($in->post('id'));
                    break;
                case 'backup_delete':
                    $target = $in->post('id');
                    $msg    = $this->deleteBackup($in->post('id'));
                    break;
                case 'transfer':
                    $target = $in->post('local_user') !== '' ? $in->post('local_user') : $in->post('remote_user');
                    $msg    = $this->startTransfer($in);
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
            // Extra tools are granted by root only, and only to Alpha and Master resellers.
            if ($this->isRoot && in_array($tier, ['alpha', 'master'], true)) {
                $state['resellers'][$user]['perms'] = [
                    'backup'   => $in->post('perm_backup') === '1',
                    'transfer' => $in->post('perm_transfer') === '1',
                ];
            }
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
            $days = Validate::limit($in->post('backup_retention_days', '7'), 'Days to keep backups');
            $keep = Validate::limit($in->post('backup_max_per_account', '3'), 'Backups kept per account');
            if ($days === null || $days < 1 || $days > 90) {
                throw new UserError('Keep backups for 1 to 90 days.');
            }
            if ($keep === null || $keep < 1 || $keep > 10) {
                throw new UserError('Keep 1 to 10 backups per account.');
            }
            $state['settings'] = [
                'default_acl'   => $default,
                'allowed_acls'  => array_values(array_unique($allowed)),
                'deny_root_acl' => $deny,
                'default_owner' => Validate::owner($in->post('default_owner', 'self')),
                'backup_retention_days'  => $days,
                'backup_max_per_account' => $keep,
            ];
            return 'Settings saved.';
        });
    }

    // ------------------------------------------------------------- permissions

    /** Root has every tool; Alpha and Master resellers only what root granted. */
    public static function can(array $state, string $actor, bool $isRoot, string $perm): bool
    {
        return $isRoot || !empty($state['resellers'][$actor]['perms'][$perm]);
    }

    private function mustHave(string $perm, string $label): void
    {
        if (!self::can($this->store->load(), $this->actor, $this->isRoot, $perm)) {
            throw new UserError("You do not have permission to use $label. Ask your provider.");
        }
    }

    /** Resellers an account may be given to by the logged-in user. @return string[] */
    public function ownerChoices(Hierarchy $hz): array
    {
        return self::ownerChoicesFor($hz, $this->actor, $this->isRoot);
    }

    /** @return string[] */
    public static function ownerChoicesFor(Hierarchy $hz, string $actor, bool $isRoot): array
    {
        $snap = $hz->snapshot();
        $out  = $isRoot ? ['root'] : [$actor];
        $pool = $isRoot ? array_keys($snap->resellers) : $hz->subtree($actor);
        foreach ($pool as $r) {
            $r = (string)$r;
            if (isset($snap->resellers[$r]) && !in_array($r, $out, true)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ moving

    /** Gives a cPanel account to another reseller in the user's branch. */
    public function moveAccount(string $account, string $to): string
    {
        return $this->store->transaction(function (array &$state) use ($account, $to) {
            $hz   = $this->hierarchy($state);
            $snap = $hz->snapshot();
            $acct = Validate::username($account);
            if (!isset($snap->accounts[$acct])) {
                throw new UserError("There is no account named $acct.");
            }
            if (isset($snap->resellers[$acct])) {
                throw new UserError("$acct is a reseller. Use “Move a reseller” instead.");
            }
            if (!$hz->accountInScope($this->actor, $this->isRoot, $acct)) {
                throw new UserError("You do not manage the account $acct.");
            }
            $to = $to === 'root' ? 'root' : Validate::username($to);
            if (!in_array($to, $this->ownerChoices($hz), true)) {
                throw new UserError("$to is not a reseller in your branch.");
            }
            $from = $snap->accounts[$acct]['owner'];
            if ($from === $to) {
                throw new UserError("$acct already belongs to $to.");
            }
            if (!$this->isRoot) {
                $err = $hz->capacityError($to, 1, $snap->accounts[$acct]['disk_mb'], $acct, 0, 0, $snap->bw[$acct] ?? 0.0);
                if ($err !== null) {
                    throw new UserError($err);
                }
            }
            $this->api->call('modifyacct', ['user' => $acct, 'owner' => $to]);
            return "Moved $acct from $from to $to.";
        });
    }

    /** Places a reseller, with its whole branch, under another parent. */
    public function moveReseller(string $user, string $parent): string
    {
        return $this->store->transaction(function (array &$state) use ($user, $parent) {
            $hz   = $this->hierarchy($state);
            $user = Validate::username($user);
            $this->mustManage($hz, $user);
            if (!$hz->isManaged($user)) {
                throw new UserError("$user is not listed yet. Reload the page and try again.");
            }
            $tier   = (string)$hz->tier($user);
            $parent = $this->checkParent($hz, $tier, $parent);
            if ($parent === $user || ($parent !== 'root' && $hz->isDescendantOf($parent, $user))) {
                throw new UserError('A reseller cannot be placed under itself or under its own branch.');
            }
            $old = $hz->parent($user);
            if ($old === $parent) {
                throw new UserError("$user is already under $parent.");
            }
            $rec = $hz->record($user);
            $this->checkAgainstParents($hz, $state, $parent, $tier, (array)($rec['limits'] ?? []), null, $user);
            if (!$this->isRoot) {
                $err = $hz->branchFitError($user, $parent);
                if ($err !== null) {
                    throw new UserError($err);
                }
            }
            if (($rec['owner_mode'] ?? '') === 'parent') {
                $this->api->call('modifyacct', ['user' => $user, 'owner' => $parent]);
            }
            $state['resellers'][$user]['parent'] = $parent;
            return "Moved $user (and its branch) from $old to $parent.";
        });
    }

    // ----------------------------------------------------------------- backups

    /** May the user see (download, restore, delete) this backup? */
    public static function canSeeBackup(Hierarchy $hz, array $job, string $actor, bool $isRoot): bool
    {
        if ($isRoot) {
            return true;
        }
        $acct = (string)($job['account'] ?? '');
        if (isset($hz->snapshot()->accounts[$acct])) {
            return $acct === $actor || $hz->accountInScope($actor, false, $acct);
        }
        // The account is gone: the person who made the backup, or anyone above them.
        $by = (string)($job['actor'] ?? '');
        return $by === $actor || ($hz->isManaged($by) && $hz->isDescendantOf($by, $actor));
    }

    public function requestBackup(string $account): string
    {
        $this->mustHave('backup', 'backups');
        $hz   = $this->hierarchy($this->store->load());
        $acct = Validate::username($account);
        if (!isset($hz->snapshot()->accounts[$acct])) {
            throw new UserError("There is no account named $acct.");
        }
        if ($acct !== $this->actor && !$hz->accountInScope($this->actor, $this->isRoot, $acct)) {
            throw new UserError("You do not manage the account $acct.");
        }
        $jobs = new Jobs($this->store->dir());
        if ($jobs->activeCount($acct) > 0) {
            throw new UserError("A backup or restore of $acct is already in progress.");
        }
        if (!$this->isRoot && $jobs->activeCount(null, $this->actor) >= 3) {
            throw new UserError('You already have 3 jobs waiting. Try again when one has finished.');
        }
        $jobs->create(['type' => 'backup', 'account' => $acct, 'actor' => $this->actor, 'actor_is_root' => $this->isRoot]);
        Jobs::kick();
        return "Backup of $acct started. It usually takes a few minutes; this page shows when it is ready.";
    }

    public function requestRestore(string $id): string
    {
        $this->mustHave('backup', 'backups');
        $jobs   = new Jobs($this->store->dir());
        $backup = $jobs->get($id);
        if ($backup === null || ($backup['type'] ?? '') !== 'backup' || Jobs::archivePath($backup) === null) {
            throw new UserError('That backup does not exist.');
        }
        $hz = $this->hierarchy($this->store->load());
        if (!self::canSeeBackup($hz, $backup, $this->actor, $this->isRoot)) {
            throw new UserError('That backup does not exist.');
        }
        $acct = (string)$backup['account'];
        if ($jobs->activeCount($acct) > 0) {
            throw new UserError("A backup or restore of $acct is already in progress.");
        }
        if (!$this->isRoot && !isset($hz->snapshot()->accounts[$acct])) {
            $err = $hz->capacityError($this->actor, 1, 0.0);
            if ($err !== null) {
                throw new UserError($err);
            }
        }
        $jobs->create(['type' => 'restore', 'account' => $acct, 'backup' => $backup['id'], 'actor' => $this->actor, 'actor_is_root' => $this->isRoot]);
        Jobs::kick();
        return "Restore of $acct started. The account's current files and settings will be replaced.";
    }

    public function deleteBackup(string $id): string
    {
        $this->mustHave('backup', 'backups');
        $jobs   = new Jobs($this->store->dir());
        $backup = $jobs->get($id);
        if ($backup === null || ($backup['type'] ?? '') !== 'backup') {
            throw new UserError('That backup does not exist.');
        }
        $hz = $this->hierarchy($this->store->load());
        if (!self::canSeeBackup($hz, $backup, $this->actor, $this->isRoot)) {
            throw new UserError('That backup does not exist.');
        }
        if (in_array($backup['status'], Jobs::ACTIVE, true)) {
            throw new UserError('That backup is still running.');
        }
        foreach ($jobs->all('restore') as $r) {
            if (($r['backup'] ?? '') === $id && in_array($r['status'], Jobs::ACTIVE, true)) {
                throw new UserError('That backup is being restored right now.');
            }
        }
        $jobs->delete($id);
        return 'Deleted the backup of ' . $backup['account'] . '.';
    }

    // --------------------------------------------------------------- transfers

    /**
     * Copies one cPanel account from another cPanel server, signing in there as
     * that account. WHM's Transfer Tool does the work (restricted restore for
     * resellers); the background job gives the account to the chosen owner.
     */
    public function startTransfer(Request $in): string
    {
        $this->mustHave('transfer', 'transfers');
        $host   = Validate::host($in->post('host'), $this->isRoot);
        $remote = Validate::username($in->post('remote_user'));
        $local  = $in->post('local_user') !== '' ? Validate::username($in->post('local_user')) : $remote;
        $pass   = Validate::password($in->post('password'));

        $hz    = $this->hierarchy($this->store->load());
        $owner = $in->post('owner', $this->isRoot ? 'root' : $this->actor);
        $owner = $owner === 'root' ? 'root' : Validate::username($owner);
        if (!in_array($owner, $this->ownerChoices($hz), true)) {
            throw new UserError("$owner is not a reseller in your branch.");
        }
        if (isset($hz->snapshot()->accounts[$local]) || Jobs::accountExists($local)) {
            throw new UserError("An account named $local already exists on this server. Choose another local username.");
        }
        if (!$this->isRoot) {
            $err = $hz->capacityError($owner, 1, 0.0);
            if ($err !== null) {
                throw new UserError($err);
            }
        }
        $jobs = new Jobs($this->store->dir());
        if (!$this->isRoot && $jobs->activeCount(null, $this->actor) >= 3) {
            throw new UserError('You already have 3 jobs running. Try again when one has finished.');
        }

        $local_api = new LocalApi($this->api);
        $session   = (string)($local_api->call('create_remote_user_transfer_session', [
            'host'                 => $this->isRoot ? $host : Validate::publicIp($host),
            'user'                 => $remote,
            'password'             => $pass,
            'unrestricted_restore' => $this->isRoot ? 1 : 0,
        ])['transfer_session_id'] ?? '');
        unset($pass);
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $session)) {
            throw new WhmApiException('WHM did not return a transfer session.');
        }
        $this->api->call('enqueue_transfer_item', [
            'transfer_session_id' => $session,
            'module'              => 'AccountRemoteUser',
            'user'                => $remote,
            'localuser'           => $local,
        ]);
        $this->api->call('start_transfer_session', ['transfer_session_id' => $session]);
        $jobs->create([
            'type'        => 'transfer',
            'status'      => 'running',
            'started'     => time(),
            'account'     => $local,
            'remote_user' => $remote,
            'host'        => $host,
            'owner'       => $owner,
            'session'     => $session,
            'actor'       => $this->actor,
            'message'     => 'Transfer started.',
        ]);
        return "Transfer of $remote from $host started as $local. This page shows its progress.";
    }

    // ---------------------------------------------------------------- packages

    /**
     * Makes a freshly created account a reseller because its package says so.
     * Runs as the account's creator: the same rights and limits apply as if
     * that person had used the form.
     *
     * @param array<string,string> $ext package values (PackageExt::readPlan)
     */
    public function applyPackage(string $user, array $ext): string
    {
        $fields = PackageExt::toFields($ext);
        return $this->store->transaction(function (array &$state) use ($user, $fields) {
            $hz   = $this->hierarchy($state);
            $snap = $hz->snapshot();
            $user = Validate::username($user);
            $tier = Validate::tier($fields['tier']);
            if ($hz->isManaged($user)) {
                return "$user is already a reseller.";
            }
            if (!isset($snap->accounts[$user])) {
                throw new UserError("There is no account named $user.");
            }
            if (!in_array($tier, self::CREATABLE[$this->actorTier] ?? [], true)) {
                throw new UserError("{$this->actor} cannot create " . Hierarchy::TIER_NAMES[$tier] . ' resellers.');
            }
            if ($user !== $this->actor && !$hz->accountInScope($this->actor, $this->isRoot, $user)) {
                throw new UserError("{$this->actor} does not manage $user.");
            }
            $parent = $this->isRoot ? 'root' : $this->actor;
            if (!in_array($parent === 'root' ? 'root' : (string)$hz->tier($parent), Hierarchy::PARENT_TIERS[$tier], true)) {
                throw new UserError('A ' . Hierarchy::TIER_NAMES[$tier] . " reseller cannot sit under $parent.");
            }
            $req    = new Request('POST', [], $fields);
            $limits = $this->readLimits($tier, $req);
            $acl    = $this->checkAcl($this->isRoot ? $fields['acl'] : '', $state, true);
            $this->checkAgainstParents($hz, $state, $parent, $tier, $limits, $tier, null);
            $this->applyToWhm($snap, $user, $limits, $acl, 'keep', $parent, !isset($snap->resellers[$user]));
            $owner = $snap->accounts[$user]['owner'];
            $state['resellers'][$user] = [
                'tier'       => $tier,
                'parent'     => $parent,
                'limits'     => $limits,
                'acl'        => $acl,
                'owner_mode' => $owner === $user ? 'self' : ($owner === $parent ? 'parent' : 'root'),
                'suspended'  => false,
                'created'    => time(),
                'created_by' => $this->actor . ' (package)',
            ];
            return "$user is now a " . Hierarchy::TIER_NAMES[$tier] . ' reseller (from its package).';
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
