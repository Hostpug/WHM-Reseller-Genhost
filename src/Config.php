<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * Paths and constants. The GHR_* environment variables exist only so the
 * test suite can point the code at fixtures. cpsrvd builds the CGI
 * environment itself and maps request headers to HTTP_*, so a browser
 * cannot set these.
 */
final class Config
{
    public const VERSION  = '2.0.0';
    public const APP_NAME = 'GenHost Reseller Manager';

    public static function dataDir(): string
    {
        return self::env('GHR_DATA_DIR', '/var/cpanel/genhost-reseller');
    }

    /** @return string[] command prefix used to run whmapi1 */
    public static function whmapiCommand(): array
    {
        $json = getenv('GHR_WHMAPI_CMD');
        if (is_string($json) && $json !== '') {
            $cmd = json_decode($json, true);
            if (is_array($cmd) && $cmd !== []) {
                return array_values(array_map('strval', $cmd));
            }
        }
        return ['/usr/local/cpanel/bin/whmapi1'];
    }

    public static function resellersFile(): string
    {
        return self::env('GHR_RESELLERS_FILE', '/var/cpanel/resellers');
    }

    public static function aclDir(): string
    {
        return self::env('GHR_ACL_DIR', '/var/cpanel/acllists');
    }

    /** Where account backups are kept: root-only, outside every user's home. */
    public static function backupDir(): string
    {
        return self::env('GHR_BACKUP_DIR', '/home/genhost-reseller-backups');
    }

    /** "user: owner" for every account; kept up to date by cPanel. */
    public static function trueUserOwnersFile(): string
    {
        return self::env('GHR_TRUEUSEROWNERS', '/etc/trueuserowners');
    }

    public static function packageDir(): string
    {
        return self::env('GHR_PACKAGE_DIR', '/var/cpanel/packages');
    }

    public static function loadavgFile(): string
    {
        return self::env('GHR_LOADAVG', '/proc/loadavg');
    }

    /**
     * Command for a cPanel script such as pkgacct or restorepkg.
     * @return string[]
     */
    public static function scriptCommand(string $name): array
    {
        if (!preg_match('/^[a-z_]+$/', $name)) {
            throw new \InvalidArgumentException('Bad script name.');
        }
        $json = getenv('GHR_SCRIPT_CMD');
        if (is_string($json) && $json !== '') {
            $cmd = json_decode($json, true);
            if (is_array($cmd) && $cmd !== []) {
                return array_merge(array_values(array_map('strval', $cmd)), [$name]);
            }
        }
        return ['/usr/local/cpanel/scripts/' . $name];
    }

    /** cPanel's PHP, used to start the background job runner. */
    public static function phpBinary(): string
    {
        return self::env('GHR_PHP', '/usr/local/cpanel/3rdparty/bin/php');
    }

    public static function appDir(): string
    {
        return self::env('GHR_APP_DIR', '/usr/local/genhost-reseller');
    }

    public static function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    private static function env(string $name, string $default): string
    {
        $v = getenv($name);
        return (is_string($v) && $v !== '') ? rtrim($v, '/\\') : $default;
    }
}
