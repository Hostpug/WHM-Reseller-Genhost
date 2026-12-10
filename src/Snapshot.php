<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** The server's accounts, resellers and bandwidth plus the plugin's saved state, read once per request. */
final class Snapshot
{
    /** @var array<string,array{user:string,owner:string,domain:string,plan:string,suspended:bool,disk_mb:float}> */
    public array $accounts = [];
    /** @var array<string,bool> usernames that are WHM resellers */
    public array $resellers = [];
    /** @var array<string,float> bandwidth used this month, MB */
    public array $bw = [];
    /** @var array<string,mixed> */
    public array $state = [];

    /** @param array<string,mixed> $state */
    public static function build(WhmApi $api, array $state): self
    {
        $s        = new self();
        $s->state = $state;

        $data = $api->cached('listaccts', ['want' => 'user,owner,domain,plan,suspended,diskused']);
        foreach ((array)($data['acct'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['user'])) {
                continue;
            }
            $u = (string)$a['user'];
            $s->accounts[$u] = [
                'user'      => $u,
                'owner'     => (string)($a['owner'] ?? 'root'),
                'domain'    => (string)($a['domain'] ?? ''),
                'plan'      => (string)($a['plan'] ?? ''),
                'suspended' => !empty($a['suspended']),
                'disk_mb'   => self::toMb((string)($a['diskused'] ?? '0')),
            ];
        }
        ksort($s->accounts);

        $data = $api->cached('listresellers');
        foreach ((array)($data['reseller'] ?? []) as $u) {
            if (is_string($u) && $u !== '') {
                $s->resellers[$u] = true;
            }
        }

        try {
            $data = $api->cached('showbw');
            foreach ((array)($data['acct'] ?? []) as $a) {
                if (is_array($a) && isset($a['user'])) {
                    $s->bw[(string)$a['user']] = round(((float)($a['totalbytes'] ?? 0)) / 1048576, 1);
                }
            }
        } catch (WhmApiException $e) {
            // Bandwidth is for display only; the page still works without it.
        }
        return $s;
    }

    /** "512M", "1.5G", "none", "unlimited" -> MB */
    public static function toMb(string $v): float
    {
        if (!preg_match('/^\s*([0-9.]+)\s*([KMGT]?)/i', $v, $m)) {
            return 0.0;
        }
        $n = (float)$m[1];
        switch (strtoupper($m[2])) {
            case 'K':
                return round($n / 1024, 2);
            case 'G':
                return $n * 1024;
            case 'T':
                return $n * 1048576;
            default:
                return $n;
        }
    }
}
