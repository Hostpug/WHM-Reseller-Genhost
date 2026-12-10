<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/**
 * WHM API 1 calls that carry a secret (a remote account's password).
 *
 * whmapi1 takes its arguments on the command line, where any local user can
 * read them in the process list. So for these calls the plugin makes a
 * short-lived root API token (only usable from 127.0.0.1, expiring in ten
 * minutes), sends the request to WHM on 127.0.0.1 over HTTPS with the secret
 * in the POST body, and revokes the token straight after. The secret is never
 * written to disk or to a log.
 */
final class LocalApi
{
    private WhmApi $cli;

    public function __construct(WhmApi $cli)
    {
        $this->cli = $cli;
    }

    /**
     * @param array<string,scalar> $args
     * @return array<string,mixed> the "data" part of the response
     */
    public function call(string $function, array $args): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $function)) {
            throw new \InvalidArgumentException('Bad API function name.');
        }
        // Test suite only: the fake whmapi1 stands in for WHM.
        if (getenv('GHR_LOCALAPI_VIA_CLI') === '1') {
            return $this->cli->call($function, $args);
        }

        $name  = 'genhost_reseller_' . bin2hex(random_bytes(6));
        $made  = $this->cli->call('api_token_create', [
            'token_name'     => $name,
            'expires_at'     => time() + 600,
            'whitelist_ip-0' => '127.0.0.1',
        ]);
        $token = (string)($made['token'] ?? '');
        try {
            if (!preg_match('/^[A-Za-z0-9]{16,128}$/', $token)) {
                throw new WhmApiException('WHM did not return an API token.');
            }
            $body = http_build_query(array_merge($args, ['api.version' => 1]), '', '&', PHP_QUERY_RFC3986);
            $ctx  = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Authorization: whm root:$token\r\nContent-Type: application/x-www-form-urlencoded\r\nConnection: close\r\n",
                    'content'       => $body,
                    'timeout'       => 120,
                    'ignore_errors' => true,
                ],
                // Loopback only: WHM's certificate is issued for the hostname, not 127.0.0.1.
                'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $out = @file_get_contents('https://127.0.0.1:2087/json-api/' . $function, false, $ctx);
            unset($body, $ctx);
        } finally {
            try {
                $this->cli->call('api_token_revoke', ['token_name' => $name]);
            } catch (\Throwable $e) {
                error_log('[' . Config::APP_NAME . "] could not revoke temporary API token $name; it expires in 10 minutes.");
            }
        }
        $json = is_string($out) ? json_decode($out, true) : null;
        if (!is_array($json)) {
            throw new WhmApiException("WHM did not answer $function.");
        }
        $meta = is_array($json['metadata'] ?? null) ? $json['metadata'] : [];
        if ((int)($meta['result'] ?? 0) !== 1) {
            throw new WhmApiException("$function failed: " . trim((string)($meta['reason'] ?? 'unknown error')));
        }
        $data = $json['data'] ?? [];
        return is_array($data) ? $data : [];
    }
}
