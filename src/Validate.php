<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** Input checks. Every value from a form passes through one of these before use. */
final class Validate
{
    public const TIERS  = ['alpha', 'master', 'whm'];
    public const OWNERS = ['self', 'parent', 'root'];
    public const MAX_LIMIT = 999999999;

    public static function username(string $v): string
    {
        $v = trim($v);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $v) || $v === 'root') {
            throw new UserError('Invalid username.');
        }
        return $v;
    }

    public static function isUsername(string $v): bool
    {
        return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $v);
    }

    public static function tier(string $v): string
    {
        if (!in_array($v, self::TIERS, true)) {
            throw new UserError('Invalid reseller type.');
        }
        return $v;
    }

    public static function owner(string $v): string
    {
        if (!in_array($v, self::OWNERS, true)) {
            throw new UserError('Invalid owner choice.');
        }
        return $v;
    }

    public static function aclName(string $v): string
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $v) || $v[0] === '.') {
            throw new UserError('Invalid ACL list name.');
        }
        return $v;
    }

    /** '' or 'unlimited' means no limit (null). */
    public static function limit(string $v, string $label): ?int
    {
        $v = strtolower(trim($v));
        if ($v === '' || $v === 'unlimited') {
            return null;
        }
        if (!ctype_digit($v) || strlen($v) > 9 || (int)$v > self::MAX_LIMIT) {
            throw new UserError($label . ' must be a whole number or left empty for unlimited.');
        }
        return (int)$v;
    }

    /**
     * A remote server: hostname or IP address. Resellers may not point the
     * server at private, loopback or reserved addresses.
     */
    public static function host(string $v, bool $allowPrivate): string
    {
        $v = strtolower(trim($v));
        $isIp = filter_var($v, FILTER_VALIDATE_IP) !== false;
        if (!$isIp && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $v)) {
            throw new UserError('Enter the remote server as a hostname (server.example.com) or an IP address.');
        }
        if (!$allowPrivate) {
            $ips = $isIp ? [$v] : (gethostbynamel($v) ?: []);
            if (!$ips) {
                throw new UserError("The hostname $v does not resolve.");
            }
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new UserError('Transfers from private or local addresses are not allowed.');
                }
            }
        }
        return $v;
    }

    /**
     * The public IP a checked hostname resolves to. Passing the IP on (not the
     * name) stops the name being re-pointed at an internal address afterwards.
     */
    public static function publicIp(string $host): string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                return $ip;
            }
        }
        throw new UserError('Transfers from private or local addresses are not allowed.');
    }

    /** A password to pass on, unchanged. Only control characters are refused. */
    public static function password(string $v): string
    {
        if ($v === '' || strlen($v) > 512 || preg_match('/[\x00-\x1f\x7f]/', $v)) {
            throw new UserError('Enter the account password.');
        }
        return $v;
    }

    public static function reason(string $v): string
    {
        $v = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $v) ?? '';
        $v = trim($v);
        return function_exists('mb_substr') ? mb_substr($v, 0, 200) : substr($v, 0, 200);
    }
}
