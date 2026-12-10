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
    /** @var array<string,array<string,mixed>> */
    private array $memo = [];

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
        if (!isset($this->memo[$key])) {
            $this->memo[$key] = $this->call($function, $args);
        }
        return $this->memo[$key];
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
