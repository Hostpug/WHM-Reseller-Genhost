<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * Calls WHM API 1 through the whmapi1 command-line tool.
 *
 * The command runs with an argument array (proc_open without a shell), so
 * form input never reaches a shell. No API token is needed or stored: the
 * plugin already runs as root inside cpsrvd.
 */
final class WhmApi
{
    /**
     * Read-only calls kept on disk between page loads, in seconds. These are the
     * slow part of a page (each whmapi1 run starts a new process). Any change
     * made through call() empties this cache.
     */
    private const DISK_TTL = ['listaccts' => 30, 'listresellers' => 30, 'showbw' => 300];

    /** @var array<string,array<string,mixed>> */
    private array $memo = [];
    private ?string $cacheDir;
    /** When set, cached() ignores the disk cache (still refills it). */
    private bool $fresh = false;

    public function __construct(?string $cacheDir = null)
    {
        $this->cacheDir = $cacheDir;
    }

    /**
     * @param array<string,scalar> $args
     * @return array<string,mixed> the "data" part of the response
     */
    public function call(string $function, array $args = []): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $function)) {
            throw new \InvalidArgumentException('Bad API function name.');
        }
        $cmd   = Config::whmapiCommand();
        $cmd[] = '--output=json';
        $cmd[] = $function;
        foreach ($args as $key => $value) {
            $key = (string)$key;
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $key)) {
                throw new \InvalidArgumentException('Bad API argument name.');
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $value = (string)$value;
            if (strpbrk($value, "\0\r\n") !== false) {
                throw new UserError('A value contains characters that are not allowed.');
            }
            $cmd[] = $key . '=' . $value;
        }

        $spec = [
            0 => ['file', Config::nullDevice(), 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', Config::nullDevice(), 'w'],
        ];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new WhmApiException("Could not run whmapi1 ($function).");
        }
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($proc);

        $json = json_decode($out, true);
        if (!is_array($json)) {
            throw new WhmApiException("whmapi1 $function returned no usable output (exit code $exit).");
        }
        $meta = is_array($json['metadata'] ?? null) ? $json['metadata'] : [];
        if ((int)($meta['result'] ?? 0) !== 1) {
            $reason = trim((string)($meta['reason'] ?? 'unknown error'));
            throw new WhmApiException("$function failed: $reason");
        }
        if (!isset(self::DISK_TTL[$function])) {
            $this->clearDisk();
        }
        $data = $json['data'] ?? [];
        return is_array($data) ? $data : [];
    }

    /**
     * Read-only calls, remembered for the rest of the request.
     * @param array<string,scalar> $args
     * @return array<string,mixed>
     */
    public function cached(string $function, array $args = []): array
    {
        $key = $function . '?' . http_build_query($args);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $file = null;
        if ($this->cacheDir !== null && isset(self::DISK_TTL[$function])) {
            $file = $this->cacheDir . '/' . $function . '-' . md5($key) . '.json';
            if (!$this->fresh && is_file($file) && filemtime($file) > time() - self::DISK_TTL[$function]) {
                $data = json_decode((string)@file_get_contents($file), true);
                if (is_array($data)) {
                    return $this->memo[$key] = $data;
                }
            }
        }
        $data = $this->call($function, $args);
        if ($file !== null && (is_dir($this->cacheDir) || @mkdir($this->cacheDir, 0700))) {
            $tmp = $file . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, json_encode($data)) !== false) {
                @chmod($tmp, 0600);
                @rename($tmp, $file);
            }
        }
        return $this->memo[$key] = $data;
    }

    /**
     * Drops what this request remembered. With $fresh, the next reads also skip
     * the disk cache: used before checking and making changes, and on Refresh.
     */
    public function forget(bool $fresh = false): void
    {
        $this->memo = [];
        if ($fresh) {
            $this->fresh = true;
        }
    }

    private function clearDisk(): void
    {
        if ($this->cacheDir !== null) {
            self::clearCache($this->cacheDir);
        }
    }

    /** Empties the short page cache, e.g. after WHM itself changed an account. */
    public static function clearCache(string $cacheDir): void
    {
        foreach ((array)glob($cacheDir . '/*.json') as $f) {
            @unlink((string)$f);
        }
    }
}
