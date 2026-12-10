<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * Background jobs: account backups, restores and remote transfers.
 *
 * The web page only queues a job (a JSON file in the root-only data folder).
 * bin/jobs.php runs the queue as root: started right after a job is queued
 * and every minute by cron, with a lock so only one runner works at a time.
 *
 * Backups are written by cPanel's pkgacct into a root-only folder, and their
 * SHA-256 is recorded. A restore only accepts a backup this plugin made, whose
 * checksum still matches: resellers cannot upload or swap archives.
 */
final class Jobs
{
    public const ACTIVE = ['queued', 'running'];

    private string $dir;

    public function __construct(string $dataDir)
    {
        $this->dir = $dataDir . '/jobs';
    }

    public static function validId(string $id): bool
    {
        return (bool)preg_match('/^[a-f0-9]{16}$/', $id);
    }

    /** @param array<string,mixed> $fields */
    public function create(array $fields): string
    {
        $this->ensure();
        $id  = bin2hex(random_bytes(8));
        $job = array_merge(['id' => $id, 'status' => 'queued', 'created' => time(), 'message' => ''], $fields);
        $this->save($job);
        return $id;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($this->dir . '/' . $id . '.json'), true);
        return is_array($data) ? $data : null;
    }

    /** @return array<int,array<string,mixed>> newest first */
    public function all(?string $type = null): array
    {
        $out = [];
        foreach ((array)glob($this->dir . '/*.json') as $f) {
            $job = json_decode((string)@file_get_contents((string)$f), true);
            if (is_array($job) && isset($job['id']) && ($type === null || ($job['type'] ?? '') === $type)) {
                $out[] = $job;
            }
        }
        usort($out, function ($a, $b) {
            return (int)$b['created'] <=> (int)$a['created'];
        });
        return $out;
    }

    /** @param array<string,mixed> $job */
    public function save(array $job): void
    {
        $this->ensure();
        $file = $this->dir . '/' . $job['id'] . '.json';
        $tmp  = $file . '.tmp';
        file_put_contents($tmp, json_encode($job, JSON_UNESCAPED_SLASHES));
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    public function delete(string $id): void
    {
        if (self::validId($id)) {
            @unlink($this->dir . '/' . $id . '.json');
            self::removeDir(Config::backupDir() . '/' . $id);
        }
    }

    /** Jobs still waiting or running, optionally for one account or one requester. */
    public function activeCount(?string $account = null, ?string $actor = null): int
    {
        $n = 0;
        foreach ($this->all() as $j) {
            if (in_array($j['status'], self::ACTIVE, true)
                && ($account === null || ($j['account'] ?? '') === $account)
                && ($actor === null || ($j['actor'] ?? '') === $actor)) {
                $n++;
            }
        }
        return $n;
    }

    /** Full path of a finished backup's archive, or null. */
    public static function archivePath(array $job): ?string
    {
        if (($job['type'] ?? '') !== 'backup' || ($job['status'] ?? '') !== 'done' || !self::validId((string)$job['id'])
            || !Validate::isUsername((string)($job['account'] ?? ''))) {
            return null;
        }
        $path = Config::backupDir() . '/' . $job['id'] . '/cpmove-' . $job['account'] . '.tar.gz';
        return is_file($path) ? $path : null;
    }

    /** Starts the runner in the background so a new job does not wait for cron. */
    public static function kick(): void
    {
        if (getenv('GHR_NO_KICK') === '1' || DIRECTORY_SEPARATOR === '\\') {
            return;
        }
        // A fixed command: no request data goes into it.
        $cmd = 'nohup ' . escapeshellarg(Config::phpBinary()) . ' ' . escapeshellarg(Config::appDir() . '/bin/jobs.php') . ' >/dev/null 2>&1 &';
        $p   = proc_open(['/bin/sh', '-c', $cmd], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($p)) {
            proc_close($p);
        }
    }

    // ------------------------------------------------------------------ runner

    /** Runs every queued job and checks running transfers. Returns how many jobs were touched. */
    public function run(Store $store, WhmApi $api, int $maxSeconds = 3000): int
    {
        $this->ensure();
        $lock = fopen($this->dir . '/runner.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return 0; // another runner is busy
        }
        $start = time();
        $done  = 0;
        try {
            $jobs = array_reverse($this->all());
            foreach ($jobs as $job) {
                if (time() - $start > $maxSeconds) {
                    break;
                }
                if ($job['status'] === 'queued') {
                    $this->runOne($job, $store, $api);
                    $done++;
                } elseif ($job['status'] === 'running' && ($job['type'] ?? '') === 'transfer') {
                    $this->checkTransfer($job, $store, $api);
                    $done++;
                }
            }
            $this->prune($store);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $done;
    }

    /** @param array<string,mixed> $job */
    private function runOne(array $job, Store $store, WhmApi $api): void
    {
        $job['status']  = 'running';
        $job['started'] = time();
        $this->save($job);
        $audit = new Audit($store->dir(), (string)$job['actor'], 'background job');
        try {
            switch ($job['type']) {
                case 'backup':
                    $job = $this->backup($job, $store);
                    break;
                case 'restore':
                    $job = $this->restore($job, $store, $api);
                    break;
                default:
                    throw new UserError('Unknown job type.');
            }
            $job['status'] = 'done';
            $audit->record($job['type'], (string)$job['account'], true, (string)$job['message']);
        } catch (\Throwable $e) {
            $job['status']  = 'failed';
            $job['message'] = $e instanceof UserError || $e instanceof WhmApiException ? $e->getMessage() : 'Internal error; see error.log.';
            if (!$e instanceof UserError && !$e instanceof WhmApiException) {
                error_log('[' . Config::APP_NAME . '] job ' . $job['id'] . ': ' . $e->getMessage());
            }
            if ($job['type'] === 'backup') {
                self::removeDir(Config::backupDir() . '/' . $job['id']);
            }
            $audit->record($job['type'], (string)$job['account'], false, (string)$job['message']);
        }
        $job['finished'] = time();
        $this->save($job);
        WhmApi::clearCache($store->dir() . '/cache');
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    private function backup(array $job, Store $store): array
    {
        $user = Validate::username((string)$job['account']);
        if (!self::accountExists($user)) {
            throw new UserError("The account $user no longer exists.");
        }
        $base = Config::backupDir();
        if (is_link($base)) {
            throw new \RuntimeException("$base is a symlink; refusing to write backups there.");
        }
        if (!is_dir($base) && !mkdir($base, 0700, true)) {
            throw new \RuntimeException("Cannot create $base");
        }
        @chmod($base, 0700);
        $dir = $base . '/' . $job['id'];
        if (!mkdir($dir, 0700)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        [$code, $tail] = self::exec(array_merge(Config::scriptCommand('pkgacct'), [$user, $dir]));
        $file = $dir . '/cpmove-' . $user . '.tar.gz';
        if ($code !== 0 || !is_file($file)) {
            throw new UserError('pkgacct could not back up the account. ' . $tail);
        }
        @chmod($file, 0600);
        $job['size']    = (int)filesize($file);
        $job['sha256']  = (string)hash_file('sha256', $file);
        $job['message'] = 'Backup ready (' . number_format($job['size'] / 1048576, 1) . ' MB).';

        // Keep only the newest N finished backups per account.
        $keep = max(1, (int)($store->load()['settings']['backup_max_per_account'] ?? 3));
        $have = [];
        foreach ($this->all('backup') as $b) {
            if (($b['account'] ?? '') === $user && $b['status'] === 'done' && $b['id'] !== $job['id']) {
                $have[] = $b;
            }
        }
        foreach (array_slice($have, $keep - 1) as $old) {
            if ($this->activeRestoreOf((string)$old['id']) === 0) {
                $this->delete((string)$old['id']);
            }
        }
        return $job;
    }

    private function activeRestoreOf(string $backupId): int
    {
        $n = 0;
        foreach ($this->all('restore') as $r) {
            if (($r['backup'] ?? '') === $backupId && in_array($r['status'], self::ACTIVE, true)) {
                $n++;
            }
        }
        return $n;
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    private function restore(array $job, Store $store, WhmApi $api): array
    {
        $user   = Validate::username((string)$job['account']);
        $backup = $this->get((string)$job['backup']);
        $path   = $backup ? self::archivePath($backup) : null;
        if ($backup === null || $path === null || ($backup['account'] ?? '') !== $user) {
            throw new UserError('The backup no longer exists.');
        }
        if (!hash_equals((string)$backup['sha256'], (string)hash_file('sha256', $path))) {
            throw new UserError('The backup file has changed since it was made, so it will not be restored.');
        }

        $actor  = (string)$job['actor'];
        $isRoot = !empty($job['actor_is_root']);
        $exists = self::accountExists($user);
        // Checked again now: the account may have moved since the job was queued.
        if (!$isRoot) {
            $api->forget(true);
            $hz = new Hierarchy(Snapshot::build($api, $store->load()));
            if (!Service::canSeeBackup($hz, $backup, $actor, false)) {
                throw new UserError("$user is no longer in your branch.");
            }
        }
        $args   = [];
        if (!$isRoot) {
            $args[] = '--restricted';
        }
        if ($exists) {
            $args[] = '--force';
        }
        $args[] = $path;
        [$code, $tail] = self::exec(array_merge(Config::scriptCommand('restorepkg'), $args));
        if ($code !== 0) {
            throw new UserError('restorepkg could not restore the account. ' . $tail);
        }

        // A reseller's restore stays inside that reseller's branch.
        if (!$isRoot) {
            $api->forget(true);
            $hz = new Hierarchy(Snapshot::build($api, $store->load()));
            if (!$hz->accountInScope($actor, false, $user) && $user !== $actor) {
                $api->call('modifyacct', ['user' => $user, 'owner' => $actor]);
            }
        }
        $job['message'] = "Restored $user from the backup of " . date('Y-m-d H:i', (int)($backup['finished'] ?? $backup['created'])) . '.';
        return $job;
    }

    /** @param array<string,mixed> $job */
    private function checkTransfer(array $job, Store $store, WhmApi $api): void
    {
        $audit = new Audit($store->dir(), (string)$job['actor'], 'background job');
        try {
            $state = (string)($api->call('get_transfer_session_state', ['transfer_session_id' => (string)$job['session']])['state_name'] ?? '');
        } catch (WhmApiException $e) {
            $state = '';
        }
        if ($state === 'COMPLETED') {
            $user  = (string)$job['account'];
            $owner = (string)$job['owner'];
            try {
                if (self::accountExists($user) && $owner !== 'root') {
                    $api->call('modifyacct', ['user' => $user, 'owner' => $owner]);
                }
                $job['status']  = 'done';
                $job['message'] = "Transferred $user from " . $job['host'] . ($owner !== 'root' ? " and gave it to $owner." : '.');
            } catch (WhmApiException $e) {
                $job['status']  = 'failed';
                $job['message'] = 'Transferred, but the owner could not be set: ' . $e->getMessage();
            }
        } elseif (in_array($state, ['FAILED', 'ABORTED'], true)) {
            $job['status']  = 'failed';
            $job['message'] = 'The transfer ' . strtolower($state) . '. See WHM » Transfer Tool for the session log.';
        } elseif (time() - (int)($job['started'] ?? $job['created']) > 86400) {
            $job['status']  = 'failed';
            $job['message'] = 'The transfer did not finish within 24 hours.';
        } else {
            $job['message'] = $state !== '' ? 'Transfer state: ' . $state : 'Waiting for the transfer to report its state.';
            $this->save($job);
            return;
        }
        $job['finished'] = time();
        $this->save($job);
        $audit->record('transfer', (string)$job['account'], $job['status'] === 'done', (string)$job['message']);
        WhmApi::clearCache($store->dir() . '/cache');
    }

    /** Deletes backups past the retention period and old job records. */
    private function prune(Store $store): void
    {
        $days = max(1, (int)($store->load()['settings']['backup_retention_days'] ?? 7));
        foreach ($this->all() as $j) {
            $age = time() - (int)($j['finished'] ?? $j['created']);
            if (($j['type'] ?? '') === 'backup' && $j['status'] === 'done' && $age > $days * 86400 && $this->activeRestoreOf((string)$j['id']) === 0) {
                $this->delete((string)$j['id']);
            } elseif (!in_array($j['status'], self::ACTIVE, true) && ($j['type'] ?? '') !== 'backup' && $age > 60 * 86400) {
                $this->delete((string)$j['id']);
            } elseif (($j['type'] ?? '') === 'backup' && $j['status'] === 'failed' && $age > 7 * 86400) {
                $this->delete((string)$j['id']);
            }
        }
    }

    // ----------------------------------------------------------------- helpers

    public static function accountExists(string $user): bool
    {
        foreach ((array)@file(Config::trueUserOwnersFile(), FILE_IGNORE_NEW_LINES) as $line) {
            if (strpos((string)$line, $user . ':') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs a command (argument array, no shell). Returns the exit code and the
     * last line of output, cleaned, for the job message.
     * @param string[] $cmd
     * @return array{0:int,1:string}
     */
    private static function exec(array $cmd): array
    {
        $p = proc_open($cmd, [0 => ['file', Config::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return [127, 'Could not start the command.'];
        }
        $out = '';
        $err = '';
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        while (true) {
            $r = [$pipes[1], $pipes[2]];
            $w = null;
            $e = null;
            if (@stream_select($r, $w, $e, 5) === false) {
                break;
            }
            foreach ($r as $s) {
                $chunk = (string)fread($s, 65536);
                if ($s === $pipes[1]) {
                    $out = substr($out . $chunk, -8192);
                } else {
                    $err = substr($err . $chunk, -8192);
                }
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code  = proc_close($p);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $err !== '' ? $err : $out))));
        $last  = (string)end($lines);
        $last  = preg_replace('/[^\x20-\x7e]/', '', $last) ?? '';
        return [$code, substr($last, 0, 200)];
    }

    private function ensure(): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach ((array)scandir($dir) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            if (is_dir($p) && !is_link($p)) {
                self::removeDir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
