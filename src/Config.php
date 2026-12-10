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
    public const VERSION  = '1.0.0-stage1';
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
