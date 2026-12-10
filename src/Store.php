<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * The plugin's own data: the reseller hierarchy and settings, in one JSON
 * file in a root-only folder. Writes take an exclusive lock, go through a
 * temporary file and keep the last 20 versions as backups.
 */
final class Store
{
    private const KEEP_BACKUPS = 20;

    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = $dir;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'schema'    => 1,
            'resellers' => [],
            'settings'  => [
                'default_acl'   => '',
                'allowed_acls'  => [],
                'deny_root_acl' => true,
                'default_owner' => 'self',
                'backup_retention_days'  => 7,
                'backup_max_per_account' => 3,
            ],
        ];
    }

    public function ensureDir(): void
    {
        foreach ([$this->dir, $this->dir . '/backups'] as $d) {
            if (!is_dir($d) && !mkdir($d, 0700, true) && !is_dir($d)) {
                throw new \RuntimeException("Cannot create $d");
            }
            @chmod($d, 0700);
        }
    }

    /** @return array<string,mixed> */
    public function load(): array
    {
        $lock = $this->lock(LOCK_SH);
        try {
            return $this->read();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Runs $fn with the state locked. $fn takes the state by reference; if it
     * changes it, the new state is saved. If $fn throws, nothing is saved.
     *
     * @param callable $fn function (array &$state)
     * @return mixed what $fn returns
     */
    public function transaction(callable $fn)
    {
        $lock = $this->lock(LOCK_EX);
        try {
            $state  = $this->read();
            $before = json_encode($state);
            $result = $fn($state);
            if (json_encode($state) !== $before) {
                $this->write($state);
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return resource */
    private function lock(int $mode)
    {
        $this->ensureDir();
        $h = fopen($this->dir . '/state.lock', 'c');
        if ($h === false || !flock($h, $mode)) {
            throw new \RuntimeException('Cannot lock the data file.');
        }
        return $h;
    }

    /** @return array<string,mixed> */
    private function read(): array
    {
        $file  = $this->dir . '/state.json';
        $state = self::defaults();
        if (is_file($file)) {
            $data = json_decode((string)file_get_contents($file), true);
            if (!is_array($data)) {
                throw new \RuntimeException("$file is damaged; restore one of the copies in backups/.");
            }
            $state['resellers'] = is_array($data['resellers'] ?? null) ? $data['resellers'] : [];
            if (is_array($data['settings'] ?? null)) {
                $state['settings'] = array_merge($state['settings'], $data['settings']);
            }
        }
        return $state;
    }

    /** @param array<string,mixed> $state */
    private function write(array $state): void
    {
        $file = $this->dir . '/state.json';
        if (is_file($file)) {
            $copy = sprintf('%s/backups/state-%s-%s.json', $this->dir, date('Ymd-His'), bin2hex(random_bytes(3)));
            @copy($file, $copy);
            @chmod($copy, 0600);
            $old = glob($this->dir . '/backups/state-*.json') ?: [];
            sort($old);
            while (count($old) > self::KEEP_BACKUPS) {
                @unlink((string)array_shift($old));
            }
        }
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $tmp  = $file . '.tmp';
        if ($json === false || file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Cannot write the data file.');
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) {
            throw new \RuntimeException('Cannot replace the data file.');
        }
    }
}
