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

    public static function reason(string $v): string
    {
        $v = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $v) ?? '';
        $v = trim($v);
        return function_exists('mb_substr') ? mb_substr($v, 0, 200) : substr($v, 0, 200);
    }
}
