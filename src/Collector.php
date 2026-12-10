<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * The 15-minute background job (bin/collect.php, run by cron as root):
 *  - saves every account's disk and bandwidth (usage.json), which the WHM
 *    hooks use to check limits without slow API calls;
 *  - adds a point to the server history and a daily figure per reseller
 *    branch, for the charts;
 *  - rewrites the package extension so its reseller lists stay current.
 */
final class Collector
{
    private const SERVER_DAYS = 400;
    private const BRANCH_DAYS = 400;

    public static function run(Store $store, WhmApi $api): void
    {
        $dir   = $store->dir();
        $state = $store->load();
        $api->forget(true);
        $snap = Snapshot::build($api, $state);
        $hz   = new Hierarchy($snap);
        $now  = time();

        $acc = [];
        foreach ($snap->accounts as $u => $a) {
            $acc[$u] = [round($a['disk_mb'], 1), round($snap->bw[$u] ?? 0.0, 1)];
        }
        self::writeJson($dir . '/usage.json', ['time' => $now, 'accounts' => $acc]);

        // Server point.
        $load = array_map('floatval', array_slice(explode(' ', trim((string)@file_get_contents(Config::loadavgFile()))), 0, 3)) + [0.0, 0.0, 0.0];
        $susp = 0;
        $disk = 0.0;
        $bw   = 0.0;
        foreach ($snap->accounts as $u => $a) {
            $susp += $a['suspended'] ? 1 : 0;
            $disk += $a['disk_mb'];
            $bw   += $snap->bw[$u] ?? 0.0;
        }
        $tiers = ['alpha' => 0, 'master' => 0, 'whm' => 0];
        foreach ((array)$state['resellers'] as $r) {
            $t = (string)($r['tier'] ?? '');
            if (isset($tiers[$t])) {
                $tiers[$t]++;
            }
        }
        $home  = is_dir('/home') ? '/home' : $dir;
        $point = [
            't'         => $now,
            'load'      => round($load[0], 2),
            'accounts'  => count($snap->accounts),
            'suspended' => $susp,
            'disk_mb'   => round($disk, 1),
            'bw_mb'     => round($bw, 1),
            'alpha'     => $tiers['alpha'],
            'master'    => $tiers['master'],
            'whm'       => $tiers['whm'],
            'fs_total'  => (int)(@disk_total_space($home) / 1048576),
            'fs_free'   => (int)(@disk_free_space($home) / 1048576),
        ];
        $hdir = $dir . '/history';
        if (!is_dir($hdir)) {
            @mkdir($hdir, 0700, true);
        }
        @file_put_contents($hdir . '/server.jsonl', json_encode($point) . "\n", FILE_APPEND | LOCK_EX);
        @chmod($hdir . '/server.jsonl', 0600);

        // Daily branch figures (the last run of the day wins).
        $day = [];
        foreach ((array)$state['resellers'] as $u => $r) {
            $u     = (string)$u;
            $use   = $hz->usage($u);
            $day[$u] = [$use['cpanel'], round($use['disk_mb'], 1), round($use['bw_mb'], 1)];
        }
        self::writeJson($hdir . '/day-' . date('Y-m-d', $now) . '.json', $day);

        self::prune($hdir, $now);
        PackageExt::sync($state);
    }

    private static function prune(string $hdir, int $now): void
    {
        $stamp = $hdir . '/.pruned';
        if (is_file($stamp) && filemtime($stamp) > $now - 86400) {
            return;
        }
        @touch($stamp);
        foreach ((array)glob($hdir . '/day-*.json') as $f) {
            if (preg_match('/day-(\d{4}-\d{2}-\d{2})\.json$/', (string)$f, $m) && strtotime($m[1]) < $now - self::BRANCH_DAYS * 86400) {
                @unlink((string)$f);
            }
        }
        $file = $hdir . '/server.jsonl';
        $keep = [];
        foreach ((array)@file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $p = json_decode((string)$line, true);
            if (is_array($p) && (int)($p['t'] ?? 0) >= $now - self::SERVER_DAYS * 86400) {
                $keep[] = $line;
            }
        }
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, $keep ? implode("\n", $keep) . "\n" : '') !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $file);
        }
    }

    /** @param array<mixed> $data */
    private static function writeJson(string $file, array $data): void
    {
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, json_encode($data)) !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $file);
        }
    }

    // ------------------------------------------------------------- reading

    /**
     * Server history, one point per sample for short ranges and one per day
     * (the day's peak load and last figures) for long ones.
     * @return array<int,array<string,float|int>>
     */
    public static function serverHistory(string $dataDir, int $days): array
    {
        $since = time() - $days * 86400;
        $out   = [];
        $h     = @fopen($dataDir . '/history/server.jsonl', 'rb');
        if ($h === false) {
            return [];
        }
        while (($line = fgets($h)) !== false) {
            $p = json_decode($line, true);
            if (is_array($p) && (int)($p['t'] ?? 0) >= $since) {
                $out[] = $p;
            }
        }
        fclose($h);
        if ($days <= 7) {
            return $out;
        }
        $byDay = [];
        foreach ($out as $p) {
            $d = date('Y-m-d', (int)$p['t']);
            $peak = max((float)($byDay[$d]['load'] ?? 0), (float)$p['load']);
            $byDay[$d] = $p;
            $byDay[$d]['load'] = $peak;
        }
        return array_values($byDay);
    }

    /**
     * Daily figures for one reseller branch: [timestamp, accounts, disk MB, bandwidth MB].
     * @return array<int,array{0:int,1:float,2:float,3:float}>
     */
    public static function branchHistory(string $dataDir, string $user, int $days): array
    {
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $t    = strtotime('-' . $i . ' days');
            $file = $dataDir . '/history/day-' . date('Y-m-d', $t) . '.json';
            if (!is_file($file)) {
                continue;
            }
            $d = json_decode((string)file_get_contents($file), true);
            if (is_array($d) && isset($d[$user]) && is_array($d[$user])) {
                $out[] = [(int)strtotime(date('Y-m-d 12:00', $t)), (float)$d[$user][0], (float)$d[$user][1], (float)$d[$user][2]];
            }
        }
        return $out;
    }
}
