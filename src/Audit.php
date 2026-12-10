<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** Activity log: one JSON line per change, with who made it and from which IP. */
final class Audit
{
    private const MAX_BYTES = 5242880;

    private string $file;
    private string $actor;
    private string $ip;

    public function __construct(string $dir, string $actor, string $ip)
    {
        $this->file  = $dir . '/audit.log';
        $this->actor = $actor;
        $this->ip    = $ip;
    }

    public function record(string $action, string $target, bool $ok, string $detail = ''): void
    {
        if (is_file($this->file) && (int)filesize($this->file) > self::MAX_BYTES) {
            @rename($this->file, $this->file . '.1');
        }
        $line = json_encode([
            'time'   => date('c'),
            'actor'  => $this->actor,
            'ip'     => $this->ip,
            'action' => $action,
            'target' => $target,
            'ok'     => $ok,
            'detail' => $detail,
        ], JSON_UNESCAPED_SLASHES);
        @file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX);
        @chmod($this->file, 0600);
    }

    /** @return array<int,array<string,mixed>> newest first */
    public static function tail(string $dir, int $max = 200): array
    {
        $file = $dir . '/audit.log';
        if (!is_file($file)) {
            return [];
        }
        $size = (int)filesize($file);
        $h    = fopen($file, 'rb');
        if ($h === false) {
            return [];
        }
        $read = min($size, 262144);
        fseek($h, $size - $read);
        $chunk = (string)fread($h, $read);
        fclose($h);
        $lines = array_reverse(array_filter(explode("\n", $chunk)));
        $out   = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $out[] = $row;
                if (count($out) >= $max) {
                    break;
                }
            }
        }
        return $out;
    }
}
