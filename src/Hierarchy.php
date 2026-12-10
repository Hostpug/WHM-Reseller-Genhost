<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * The reseller tree: root > Alpha > Master > WHM reseller > cPanel accounts.
 *
 * Every reseller is in the plugin's state. WHM resellers made outside the
 * plugin are added on the next page load (Service::importUnmanaged).
 */
final class Hierarchy
{
    /** Which limits each type of reseller has. */
    public const LIMIT_KEYS = [
        'alpha'  => ['master_limit', 'whm_limit', 'cpanel_limit', 'disk_mb', 'bw_mb'],
        'master' => ['whm_limit', 'cpanel_limit', 'disk_mb', 'bw_mb'],
        'whm'    => ['cpanel_limit', 'disk_mb', 'bw_mb'],
    ];

    public const LIMIT_LABELS = [
        'master_limit' => 'Master reseller limit',
        'whm_limit'    => 'WHM reseller limit',
        'cpanel_limit' => 'cPanel account limit',
        'disk_mb'      => 'Disk limit (MB)',
        'bw_mb'        => 'Bandwidth limit (MB)',
    ];

    /** Which types of reseller each type may sit under. */
    public const PARENT_TIERS = [
        'alpha'  => ['root'],
        'master' => ['root', 'alpha'],
        'whm'    => ['root', 'alpha', 'master'],
    ];

    public const TIER_NAMES = [
        'root'   => 'Root',
        'alpha'  => 'Alpha',
        'master' => 'Master',
        'whm'    => 'WHM',
    ];

    private Snapshot $s;
    /** @var array<string,array<string,mixed>> */
    private array $res;

    public function __construct(Snapshot $s)
    {
        $this->s   = $s;
        $this->res = is_array($s->state['resellers'] ?? null) ? $s->state['resellers'] : [];
    }

    public function snapshot(): Snapshot
    {
        return $this->s;
    }

    public function isManaged(string $u): bool
    {
        return isset($this->res[$u]);
    }

    /** @return array<string,mixed> */
    public function record(string $u): array
    {
        return $this->res[$u] ?? [];
    }

    /** 'alpha' | 'master' | 'whm', or null for an account that is not a reseller. */
    public function tier(string $u): ?string
    {
        if (isset($this->res[$u])) {
            return (string)$this->res[$u]['tier'];
        }
        return isset($this->s->resellers[$u]) ? 'whm' : null;
    }

    public function parent(string $u): string
    {
        return isset($this->res[$u]) ? (string)($this->res[$u]['parent'] ?? 'root') : 'root';
    }

    /** @return string[] parent first, up to (not including) root */
    public function ancestors(string $u): array
    {
        $out   = [];
        $cur   = $this->parent($u);
        $guard = 0;
        while ($cur !== 'root' && $guard++ < 64) {
            if ($cur === $u || in_array($cur, $out, true)) {
                break; // damaged data: stop rather than loop
            }
            $out[] = $cur;
            $cur   = $this->parent($cur);
        }
        return $out;
    }

    public function isDescendantOf(string $u, string $ancestor): bool
    {
        if ($u === $ancestor) {
            return false;
        }
        if ($ancestor === 'root') {
            return true;
        }
        return in_array($ancestor, $this->ancestors($u), true);
    }

    /** @return string[] every reseller below $ancestor (all resellers for root) */
    public function subtree(string $ancestor): array
    {
        $out = [];
        foreach (array_keys($this->res) as $u) {
            $u = (string)$u;
            if ($this->isDescendantOf($u, $ancestor)) {
                $out[] = $u;
            }
        }
        if ($ancestor === 'root') {
            foreach (array_keys($this->s->resellers) as $u) {
                $u = (string)$u;
                if (!in_array($u, $out, true)) {
                    $out[] = $u;
                }
            }
        }
        sort($out);
        return $out;
    }

    /** @return string[] managed resellers directly under $parent */
    public function children(string $parent): array
    {
        $out = [];
        foreach ($this->res as $u => $r) {
            if ((string)($r['parent'] ?? 'root') === $parent) {
                $out[] = (string)$u;
            }
        }
        sort($out);
        return $out;
    }

    /** May $actor manage reseller $target? */
    public function canManage(string $actor, bool $isRoot, string $target): bool
    {
        if ($target === $actor || $target === 'root') {
            return false;
        }
        if ($isRoot) {
            return $this->tier($target) !== null;
        }
        return $this->isManaged($target) && $this->isDescendantOf($target, $actor);
    }

    /** Is cPanel account $acct inside $actor's part of the tree? */
    public function accountInScope(string $actor, bool $isRoot, string $acct): bool
    {
        if ($acct === $actor || !isset($this->s->accounts[$acct])) {
            return false;
        }
        if ($isRoot) {
            return true;
        }
        if ($this->isManaged($acct)) {
            return $this->isDescendantOf($acct, $actor);
        }
        $owner = $this->s->accounts[$acct]['owner'];
        if ($owner === $actor) {
            return true;
        }
        return $this->isManaged($owner) && $this->isDescendantOf($owner, $actor);
    }

    /** @return string[] accounts whose owner is $u (not counting $u itself) */
    public function ownedAccounts(string $u): array
    {
        $out = [];
        foreach ($this->s->accounts as $name => $a) {
            if ($a['owner'] === $u && (string)$name !== $u) {
                $out[] = (string)$name;
            }
        }
        return $out;
    }

    /**
     * What $u's part of the tree is using.
     * @return array{masters:int,whms:int,cpanel:int,disk_mb:float,bw_mb:float}
     */
    public function usage(string $u, ?string $exclude = null): array
    {
        $sub = array_values(array_filter($this->subtree($u), function ($r) use ($exclude) {
            return $r !== $exclude;
        }));
        $subSet = array_flip($sub);
        $owners = $subSet;
        $owners[$u] = true;

        $masters = 0;
        $whms    = 0;
        foreach ($sub as $r) {
            $t = $this->tier($r);
            if ($t === 'master') {
                $masters++;
            } elseif ($t === 'whm') {
                $whms++;
            }
        }

        $cp   = 0;
        $disk = 0.0;
        $bw   = 0.0;
        foreach ($this->s->accounts as $name => $a) {
            $name = (string)$name;
            if ($name === $exclude) {
                continue;
            }
            if ($name !== $u && !isset($subSet[$name]) && !isset($owners[$a['owner']])) {
                continue;
            }
            $disk += $a['disk_mb'];
            $bw   += $this->s->bw[$name] ?? 0.0;
            if ($name !== $u && !isset($subSet[$name]) && !isset($this->s->resellers[$name])) {
                $cp++;
            }
        }
        return ['masters' => $masters, 'whms' => $whms, 'cpanel' => $cp, 'disk_mb' => $disk, 'bw_mb' => $bw];
    }

    /**
     * Resellers $actor may place a new reseller of $tier under.
     * @return string[] 'root' and/or usernames
     */
    public function parentChoices(string $actor, bool $isRoot, string $tier): array
    {
        $allowed = self::PARENT_TIERS[$tier] ?? [];
        $out     = [];
        if ($isRoot && in_array('root', $allowed, true)) {
            $out[] = 'root';
        }
        $pool = $isRoot ? array_keys($this->res) : array_merge([$actor], $this->subtree($actor));
        foreach ($pool as $u) {
            $u = (string)$u;
            if ($this->isManaged($u) && in_array($this->tier($u), $allowed, true)) {
                $out[] = $u;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Would giving $owner $addCount more cPanel accounts and $addDisk MB more
     * disk break a limit anywhere up its branch? Returns the reason, or null.
     * $ignore leaves one account out of the current figures (an account being
     * moved is not counted twice).
     */
    public function capacityError(string $owner, int $addCount, float $addDisk, ?string $ignore = null, int $addMasters = 0, int $addWhms = 0, float $addBw = 0.0): ?string
    {
        $chain = [];
        if ($this->isManaged($owner)) {
            $chain[] = $owner;
        }
        foreach ($this->ancestors($owner) as $a) {
            if ($a !== 'root' && $this->isManaged($a)) {
                $chain[] = $a;
            }
        }
        foreach ($chain as $r) {
            $l = (array)($this->record($r)['limits'] ?? []);
            $u = $this->usage($r, $ignore);
            if ($addMasters > 0 && isset($l['master_limit']) && $u['masters'] + $addMasters > (int)$l['master_limit']) {
                return "$r has reached its Master reseller limit ({$l['master_limit']}).";
            }
            if ($addWhms > 0 && isset($l['whm_limit']) && $u['whms'] + $addWhms > (int)$l['whm_limit']) {
                return "$r has reached its WHM reseller limit ({$l['whm_limit']}).";
            }
            if ($addCount > 0 && isset($l['cpanel_limit']) && $u['cpanel'] + $addCount > (int)$l['cpanel_limit']) {
                return "$r has reached its cPanel account limit ({$l['cpanel_limit']}).";
            }
            if (($addCount > 0 || $addDisk > 0) && isset($l['disk_mb']) && empty($l['oversell_disk']) && $u['disk_mb'] + $addDisk > (float)$l['disk_mb']) {
                return "$r has no disk space left in its limit (" . (int)$l['disk_mb'] . ' MB).';
            }
            if (($addCount > 0 || $addBw > 0) && isset($l['bw_mb']) && empty($l['oversell_bw']) && $u['bw_mb'] + $addBw >= (float)$l['bw_mb']) {
                return "$r has used all of its bandwidth limit (" . (int)$l['bw_mb'] . ' MB) this month.';
            }
        }
        return null;
    }

    /**
     * Would moving reseller $user (with its whole branch) under $newParent break
     * a limit of $newParent or anyone above it? Returns the reason, or null.
     */
    public function branchFitError(string $user, string $newParent): ?string
    {
        $u   = $this->usage($user);
        $t   = $this->tier($user);
        $add = [
            'masters' => $u['masters'] + ($t === 'master' ? 1 : 0),
            'whms'    => $u['whms'] + ($t === 'whm' ? 1 : 0),
            'cpanel'  => $u['cpanel'],
            'disk_mb' => $u['disk_mb'],
            'bw_mb'   => $u['bw_mb'],
        ];
        $chain = $this->isManaged($newParent) ? [$newParent] : [];
        foreach ($this->ancestors($newParent) as $a) {
            if ($a !== 'root' && $this->isManaged($a)) {
                $chain[] = $a;
            }
        }
        foreach ($chain as $a) {
            $l   = (array)($this->record($a)['limits'] ?? []);
            $cur = $this->usage($a);
            if ($this->isDescendantOf($user, $a)) {
                foreach ($add as $k => $v) {
                    $cur[$k] -= $v; // already counted there
                }
            }
            $checks = ['master_limit' => 'masters', 'whm_limit' => 'whms', 'cpanel_limit' => 'cpanel'];
            foreach ($checks as $lk => $uk) {
                if (isset($l[$lk]) && $cur[$uk] + $add[$uk] > (int)$l[$lk]) {
                    return "$a does not have room: " . Hierarchy::LIMIT_LABELS[$lk] . " is {$l[$lk]}.";
                }
            }
            if (isset($l['disk_mb']) && empty($l['oversell_disk']) && $cur['disk_mb'] + $add['disk_mb'] > (float)$l['disk_mb']) {
                return "$a does not have enough disk space left in its limit.";
            }
            if (isset($l['bw_mb']) && empty($l['oversell_bw']) && $cur['bw_mb'] + $add['bw_mb'] > (float)$l['bw_mb']) {
                return "$a does not have enough bandwidth left in its limit.";
            }
        }
        return null;
    }

    /** @return string[] accounts $actor could make into a reseller */
    public function promotableAccounts(string $actor, bool $isRoot): array
    {
        $out = [];
        foreach ($this->s->accounts as $name => $a) {
            $name = (string)$name;
            if (!$this->isManaged($name) && $this->accountInScope($actor, $isRoot, $name)) {
                $out[] = $name;
            }
        }
        return $out;
    }
}
