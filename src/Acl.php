<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** Reads WHM's saved ACL lists and the privileges each reseller holds. */
final class Acl
{
    /** @return string[] names of saved ACL lists */
    public static function lists(): array
    {
        $dir = Config::aclDir();
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach ((array)scandir($dir) as $f) {
            $f = (string)$f;
            if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,63}$/', $f) && is_file($dir . '/' . $f)) {
                $out[] = $f;
            }
        }
        sort($out);
        return $out;
    }

    public static function exists(string $name): bool
    {
        return in_array($name, self::lists(), true);
    }

    /** @return string[] privileges switched on in an ACL list */
    public static function privileges(string $name): array
    {
        $name = Validate::aclName($name);
        $file = Config::aclDir() . '/' . $name;
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach ((array)file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\s*([A-Za-z0-9_-]+)\s*[=:]\s*(\S+)/', (string)$line, $m) && $m[2] === '1') {
                $out[] = $m[1];
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    /** @return string[] every WHM reseller listed in /var/cpanel/resellers */
    public static function resellerNames(): array
    {
        $file = Config::resellersFile();
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach ((array)file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $pos = strpos((string)$line, ':');
            $u   = $pos === false ? trim((string)$line) : substr((string)$line, 0, $pos);
            if (Validate::isUsername($u)) {
                $out[] = $u;
            }
        }
        return $out;
    }

    /** @return string[] privileges of a reseller, from /var/cpanel/resellers ("user:priv1,priv2") */
    public static function resellerPrivileges(string $user): array
    {
        $file = Config::resellersFile();
        if ($user === '' || !is_file($file)) {
            return [];
        }
        foreach ((array)file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $line = (string)$line;
            $pos  = strpos($line, ':');
            if ($pos !== false && substr($line, 0, $pos) === $user) {
                return array_values(array_filter(array_map('trim', explode(',', substr($line, $pos + 1)))));
            }
        }
        return [];
    }
}
