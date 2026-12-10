<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * WHM standardized hooks (one script, installed in /usr/local/cpanel/3rdparty/bin).
 *
 *  - Account create / modify (pre, blocking): refuse when the account would
 *    put a reseller's branch over a limit anywhere up the tree. WHM itself only
 *    checks the reseller's own limits, not those of the Master or Alpha above.
 *  - Account create / change package (post): apply the package's reseller type.
 *  - Account modify / remove (post): keep the hierarchy in step (renames,
 *    removed resellers) and empty the page cache so the plugin shows it at once.
 *  - Package save (pre, blocking): check the reseller settings on the package.
 *
 * If the plugin itself fails, the hook lets WHM carry on (and logs why):
 * a broken plugin must never stop root from managing the server.
 */
final class Hooks
{
    public const SCRIPT = '/usr/local/cpanel/3rdparty/bin/genhost-reseller-hook';

    /** @return array<int,array<string,mixed>> for manage_hooks (the --describe output) */
    public static function describe(): array
    {
        $h = function (string $event, string $stage, string $mode, bool $blocking) {
            $row = ['category' => 'Whostmgr', 'event' => $event, 'stage' => $stage, 'hook' => self::SCRIPT . ' --' . $mode, 'exectype' => 'script'];
            if ($blocking) {
                $row['blocking'] = 1;
            }
            return $row;
        };
        return [
            $h('Accounts::Create', 'pre', 'create-pre', true),
            $h('Accounts::Create', 'post', 'create-post', false),
            $h('Accounts::Modify', 'pre', 'modify-pre', true),
            $h('Accounts::Modify', 'post', 'modify-post', false),
            $h('Accounts::Remove', 'post', 'remove-post', false),
            $h('Accounts::change_package', 'post', 'package-post', false),
            $h('Packages::verify_input_data', 'pre', 'package-verify', true),
        ];
    }

    /** Handles one event. Returns the line WHM expects: "1 message" or "0 BAILOUT reason". */
    public static function run(string $mode, string $input): string
    {
        $dir = Config::dataDir();
        try {
            $in   = json_decode($input, true);
            $data = is_array($in['data'] ?? null) ? $in['data'] : [];
            self::trace($dir, $mode, $data);
            $store = new Store($dir);
            switch ($mode) {
                case 'create-pre':
                    return self::createPre($store, $data);
                case 'create-post':
                    return self::createPost($store, $data);
                case 'modify-pre':
                    return self::modifyPre($store, $data);
                case 'modify-post':
                    return self::modifyPost($store, $data);
                case 'remove-post':
                    return self::removePost($store, $data);
                case 'package-post':
                    return self::packagePost($store, $data);
                case 'package-verify':
                    $err = PackageExt::invalid(self::flatten($data));
                    return $err === null ? '1 OK' : '0 BAILOUT ' . self::clean($err);
                default:
                    return '1 Unknown hook mode ignored';
            }
        } catch (\Throwable $e) {
            @error_log('[' . Config::APP_NAME . "] hook $mode: " . get_class($e) . ': ' . $e->getMessage() . "\n", 3, $dir . '/error.log');
            return '1 GenHost Reseller Manager hook error (logged); not blocking.';
        }
    }

    /** @param array<string,mixed> $data */
    private static function createPre(Store $store, array $data): string
    {
        $user  = self::str($data, ['user', 'username']);
        $owner = self::str($data, ['owner', 'reseller', 'creator']);
        if ($owner === '') {
            $owner = (string)(getenv('REMOTE_USER') ?: '');
        }
        if ($owner === '' || $owner === 'root' || !Validate::isUsername($owner)) {
            return '1 OK';
        }
        $state = $store->load();
        $hz    = new Hierarchy(Snapshot::fromFiles($state, $store->dir()));
        $err   = $hz->capacityError($owner, 1, 0.0);
        if ($err === null) {
            // A package that makes the new account a reseller also counts as one.
            $ext = PackageExt::readPlan(self::str($data, ['plan', 'pkgname', 'package']));
            if ($ext !== null) {
                $tier      = $ext['ghr_tier'];
                $ownerTier = (string)($state['resellers'][$owner]['tier'] ?? '');
                if (!in_array($tier, Service::CREATABLE[$ownerTier] ?? [], true)) {
                    $err = "$owner cannot create " . Hierarchy::TIER_NAMES[$tier] . ' resellers, which this package would make.';
                } else {
                    $err = $hz->capacityError($owner, 0, 0.0, null, $tier === 'master' ? 1 : 0, $tier === 'whm' ? 1 : 0);
                }
            }
        }
        if ($err !== null) {
            (new Audit($store->dir(), $owner, 'WHM'))->record('create blocked', Validate::isUsername($user) ? $user : '?', false, $err);
            return '0 BAILOUT ' . self::clean('Account limit reached: ' . $err);
        }
        return '1 OK';
    }

    /** @param array<string,mixed> $data */
    private static function createPost(Store $store, array $data): string
    {
        WhmApi::clearCache($store->dir() . '/cache');
        $user = self::str($data, ['user', 'username']);
        $ext  = PackageExt::readPlan(self::str($data, ['plan', 'pkgname', 'package']));
        if ($ext === null || !Validate::isUsername($user)) {
            return '1 OK';
        }
        return self::applyPackage($store, $user, $ext);
    }

    /** @param array<string,mixed> $data */
    private static function modifyPre(Store $store, array $data): string
    {
        $user     = self::str($data, ['user']);
        $newOwner = self::str($data, ['owner', 'OWNER']);
        if (!Validate::isUsername($user) || $newOwner === '' || $newOwner === 'root' || !Validate::isUsername($newOwner)) {
            return '1 OK';
        }
        $state = $store->load();
        $snap  = Snapshot::fromFiles($state, $store->dir());
        if (($snap->accounts[$user]['owner'] ?? '') === $newOwner || !isset($snap->accounts[$user])) {
            return '1 OK';
        }
        $hz  = new Hierarchy($snap);
        $err = $hz->isManaged($user)
            ? null // resellers are moved inside the plugin, which checks the whole branch
            : $hz->capacityError($newOwner, 1, $snap->accounts[$user]['disk_mb'], $user, 0, 0, $snap->bw[$user] ?? 0.0);
        if ($err !== null) {
            (new Audit($store->dir(), 'WHM', 'WHM'))->record('owner change blocked', $user, false, $err);
            return '0 BAILOUT ' . self::clean('Cannot give the account to ' . $newOwner . ': ' . $err);
        }
        return '1 OK';
    }

    /** @param array<string,mixed> $data */
    private static function modifyPost(Store $store, array $data): string
    {
        WhmApi::clearCache($store->dir() . '/cache');
        $user = self::str($data, ['user']);
        $new  = self::str($data, ['newuser', 'new_user']);
        if (Validate::isUsername($user) && Validate::isUsername($new) && $new !== $user) {
            $store->transaction(function (array &$state) use ($user, $new) {
                if (isset($state['resellers'][$user]) && !isset($state['resellers'][$new])) {
                    $state['resellers'][$new] = $state['resellers'][$user];
                    unset($state['resellers'][$user]);
                    foreach ($state['resellers'] as $u => $r) {
                        if (($r['parent'] ?? '') === $user) {
                            $state['resellers'][$u]['parent'] = $new;
                        }
                    }
                }
            });
            PackageExt::sync($store->load());
        }
        return '1 OK';
    }

    /** @param array<string,mixed> $data */
    private static function removePost(Store $store, array $data): string
    {
        WhmApi::clearCache($store->dir() . '/cache');
        $user = self::str($data, ['user', 'username']);
        if (!Validate::isUsername($user)) {
            return '1 OK';
        }
        $changed = $store->transaction(function (array &$state) use ($user) {
            if (!isset($state['resellers'][$user])) {
                return false;
            }
            $parent = (string)($state['resellers'][$user]['parent'] ?? 'root');
            foreach ($state['resellers'] as $u => $r) {
                if (($r['parent'] ?? '') === $user) {
                    $state['resellers'][$u]['parent'] = $parent;
                }
            }
            unset($state['resellers'][$user]);
            return true;
        });
        if ($changed) {
            (new Audit($store->dir(), 'WHM', 'WHM'))->record('removed', $user, true, "The account $user was removed in WHM; resellers under it moved up.");
            PackageExt::sync($store->load());
        }
        return '1 OK';
    }

    /** @param array<string,mixed> $data */
    private static function packagePost(Store $store, array $data): string
    {
        WhmApi::clearCache($store->dir() . '/cache');
        $user = self::str($data, ['user']);
        $ext  = PackageExt::readPlan(self::str($data, ['new_pkg']));
        if ($ext === null || !Validate::isUsername($user)) {
            return '1 OK';
        }
        return self::applyPackage($store, $user, $ext);
    }

    /** @param array<string,string> $ext */
    private static function applyPackage(Store $store, string $user, array $ext): string
    {
        $state = $store->load();
        $snap  = Snapshot::fromFiles($state, $store->dir());
        $owner = (string)($snap->accounts[$user]['owner'] ?? 'root');
        $isRoot = $owner === 'root' || $owner === $user;
        $tier   = $isRoot ? 'root' : (string)($state['resellers'][$owner]['tier'] ?? '');
        $audit  = new Audit($store->dir(), $isRoot ? 'root' : $owner, 'WHM package');
        if (!$isRoot && !in_array($tier, ['alpha', 'master'], true)) {
            $audit->record('package', $user, false, "$owner may not create resellers, so the package's reseller type was not applied.");
            return '1 OK';
        }
        $svc = new Service(new WhmApi($store->dir() . '/cache'), $store, $audit, $isRoot ? 'root' : $owner, $isRoot, $tier);
        try {
            $msg = $svc->applyPackage($user, $ext);
            $audit->record('package', $user, true, $msg);
            PackageExt::sync($store->load());
            return '1 ' . self::clean($msg);
        } catch (UserError | WhmApiException $e) {
            $audit->record('package', $user, false, 'Package reseller type not applied: ' . $e->getMessage());
            return '1 Reseller type not applied: ' . self::clean($e->getMessage());
        }
    }

    // ----------------------------------------------------------------- helpers

    /** @param array<string,mixed> $data @param string[] $keys */
    private static function str(array $data, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($data[$k]) && is_scalar($data[$k]) && (string)$data[$k] !== '') {
                return trim((string)$data[$k]);
            }
        }
        return '';
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private static function flatten(array $data): array
    {
        // Some events nest the posted fields one level down.
        foreach (['args', 'input', 'package'] as $k) {
            if (isset($data[$k]) && is_array($data[$k])) {
                $data = array_merge($data[$k], $data);
            }
        }
        return $data;
    }

    private static function clean(string $s): string
    {
        return substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s) ?? ''), 0, 300);
    }

    /**
     * Notes which keys each event sent (names only, never values: some events
     * carry passwords). Helps confirm the field names on a new cPanel version.
     *
     * @param array<string,mixed> $data
     */
    private static function trace(string $dir, string $mode, array $data): void
    {
        $file = $dir . '/hook-keys.log';
        if (is_file($file) && (int)filesize($file) > 65536) {
            return;
        }
        $keys = implode(',', array_slice(array_map('strval', array_keys($data)), 0, 60));
        @file_put_contents($file, date('c') . " $mode keys=$keys\n", FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
    }
}
