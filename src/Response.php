<?php
declare(strict_types=1);

namespace GenHost\Reseller;

final class Response
{
    private const HEADERS = [
        'Content-Type'           => 'text/html; charset=utf-8',
        'Cache-Control'          => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options'        => 'SAMEORIGIN',
        'Referrer-Policy'        => 'no-referrer',
        'Content-Security-Policy'=> "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'self'; base-uri 'none'",
    ];

    public static function send(string $html): void
    {
        if (PHP_SAPI === 'cli') {
            // CGI under the PHP CLI: the program writes its own headers.
            foreach (self::HEADERS as $k => $v) {
                echo $k, ': ', $v, "\r\n";
            }
            echo "\r\n";
        } else {
            foreach (self::HEADERS as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        echo $html;
    }
}
