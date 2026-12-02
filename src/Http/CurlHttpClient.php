<?php

declare(strict_types=1);

namespace Redu\Sandbox\Http;

/**
 * The default HttpClient, on PHP's curl extension.
 *
 * Every request gets a new handle and a new connection (CURLOPT_FRESH_CONNECT, CURLOPT_FORBID_REUSE). libcurl
 * sends a request again by itself when a kept-alive connection turns out to be closed after the request went
 * out, and a command start or a create sent twice can run twice: a connection that is never reused cannot be
 * retried that way. Redirects are not followed, and only http and https are spoken.
 */
final class CurlHttpClient implements HttpClient
{
    /** The most of one answer's body that is kept: 32 MiB. The rest is read and dropped. */
    public const MAX_BODY = 32 * 1024 * 1024;

    public function __construct()
    {
        if (!\function_exists('curl_init')) {
            throw new \LogicException('redu: the curl extension is not loaded; install it, or give the Client an HttpClient of your own');
        }
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, float $timeout): Response
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new NetworkException('curl could not make a handle.');
        }
        $buffer = '';
        $answerHeaders = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        // libcurl adds "Expect: 100-continue" to a large body and waits for it; redu does not need it.
        $lines[] = 'Expect:';
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$buffer): int {
                $room = self::MAX_BODY - \strlen($buffer);
                if ($room > 0) {
                    $buffer .= \strlen($chunk) <= $room ? $chunk : substr($chunk, 0, $room);
                }
                return \strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$answerHeaders): int {
                $trimmed = trim($line);
                if (str_starts_with($trimmed, 'HTTP/')) {
                    // a new status line (after a 100 Continue): only the last answer's headers count
                    $answerHeaders = [];
                } elseif ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $answerHeaders[strtolower(trim($name))] = trim($value);
                }
                return \strlen($line);
            },
        ];
        if (\defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } elseif ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($timeout > 0) {
            $options[CURLOPT_TIMEOUT_MS] = (int) ceil($timeout * 1000);
            $options[CURLOPT_CONNECTTIMEOUT_MS] = (int) ceil($timeout * 1000);
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        if ($ok === false || $errno !== 0 || $status === 0) {
            $timedOut = $errno === CURLE_OPERATION_TIMEDOUT;
            throw new NetworkException($error !== '' ? $error : 'no answer', $timedOut);
        }
        return new Response($status, $answerHeaders, $buffer);
    }
}
