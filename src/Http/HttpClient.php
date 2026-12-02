<?php

declare(strict_types=1);

namespace Redu\Sandbox\Http;

/**
 * Sends one HTTP request and returns its answer, whatever its status. The default is CurlHttpClient; give the
 * Client another one to send requests through your own stack (a proxy, a PSR-18 client, a test double).
 *
 * An implementation must never send a request again by itself: a command sent twice can run twice. It throws
 * NetworkException when no answer came back at all.
 */
interface HttpClient
{
    /**
     * @param array<string, string> $headers names as the client sets them, one value each
     * @param string|null $body the request body, or null to send none
     * @param float $timeout seconds the whole exchange may take; 0 means no limit
     *
     * @throws NetworkException when no answer came back (the connection failed, or the timeout cut it)
     */
    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, float $timeout): Response;
}
