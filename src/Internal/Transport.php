<?php

declare(strict_types=1);

namespace Redu\Sandbox\Internal;

use Redu\Sandbox\Http\HttpClient;
use Redu\Sandbox\Http\NetworkException;
use Redu\Sandbox\Http\Response;
use Redu\Sandbox\ReduException;

/**
 * Sends requests and turns answers into Responses or ReduExceptions.
 *
 * @internal
 */
final class Transport
{
    /** The longest Retry-After the client waits out by itself; a longer one is thrown. */
    public const MAX_RETRY_AFTER = 60.0;

    /**
     * @param \Closure(): string $token hands the bearer credential to each request
     * @param \Closure(float): void $sleep
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly \Closure $token,
        public readonly string $baseUrl,
        public readonly float $requestTimeout,
        public readonly float $pollInterval,
        public readonly int $maxRateLimitRetries,
        private readonly string $userAgent,
        private readonly \Closure $sleep,
    ) {
    }

    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleep)($seconds);
        }
    }

    /**
     * One HTTP exchange: the 2xx answer, or a ReduException (status 0 when no answer came back).
     *
     * @param array<string, string> $headers
     * @param float|null $timeout seconds this exchange may take instead of the request timeout (a route that redu
     *                            holds open on purpose); null: the request timeout
     * @param bool $jsonText a JSON answer the caller reads itself, from its text (the audit log, whose records are
     *                       hashed as they were written): asked for as JSON, and not checked here
     */
    public function once(string $method, string $path, #[\SensitiveParameter] ?string $body, ?string $contentType, bool $rawAnswer, array $headers, ?float $timeout = null, bool $jsonText = false): Response
    {
        $timeout ??= $this->requestTimeout;
        $token = ($this->token)();
        if (!\is_string($token) || $token === '') {
            throw new \RuntimeException('redu: the token source returned no token');
        }
        $send = [
            'Accept' => $rawAnswer ? 'application/octet-stream, application/json' : 'application/json',
            'User-Agent' => $this->userAgent,
            // The API reads an API key from "Authorization: Bearer <64 hex>"; a session token goes the same way.
            'Authorization' => 'Bearer ' . $token,
        ];
        if ($contentType !== null) {
            $send['Content-Type'] = $contentType;
        }
        foreach ($headers as $k => $v) {
            $send[$k] = $v;
        }
        try {
            $res = $this->http->send($method, $this->baseUrl . $path, $send, $contentType !== null ? (string) $body : null, $timeout);
        } catch (NetworkException $e) {
            $msg = $e->timedOut
                ? sprintf('No answer from redu within %s s.', rtrim(rtrim(number_format($timeout, 3, '.', ''), '0'), '.'))
                : 'The connection to redu failed before an answer came back.';
            throw new ReduException(0, ReduException::NETWORK_ERROR, $msg, method: $method, path: $path, previous: $e);
        }
        if ($res->status >= 400) {
            throw Errors::fromAnswer($res, $method, $path);
        }
        if (!$rawAnswer && !$jsonText && trim($res->body) !== '' && !Json::valid($res->body)) {
            throw new ReduException(
                $res->status, ReduException::UNEXPECTED_ANSWER,
                sprintf('redu answered HTTP %d with a body that is not JSON.', $res->status),
                method: $method, path: $path,
            );
        }
        return $res;
    }

    /**
     * A JSON request (null sends no body), sent again after a 429 rate_limited for up to maxRateLimitRetries
     * times. redu's rate limits answer before any route runs (the API mounts them ahead of the routes), so nothing
     * was done and the same request, with the same Idempotency-Key, is safe to send again. A 429 with any other
     * code (sandbox_busy is the sandbox service's) is not a rate limit and is thrown.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     * @param float|null $timeout as once()'s
     */
    public function request(string $method, string $path, #[\SensitiveParameter] ?array $body = null, array $headers = [], ?float $timeout = null): Response
    {
        if ($body === null) {
            return $this->send($method, $path, null, null, false, $headers, $timeout);
        }
        return $this->send($method, $path, Json::encode((object) $body), 'application/json', false, $headers, $timeout);
    }

    /**
     * request() with any payload: a JSON body, or a file's bytes.
     *
     * @param array<string, string> $headers
     * @param float|null $timeout as once()'s
     */
    public function send(string $method, string $path, #[\SensitiveParameter] ?string $body, ?string $contentType, bool $rawAnswer, array $headers = [], ?float $timeout = null, bool $jsonText = false): Response
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->once($method, $path, $body, $contentType, $rawAnswer, $headers, $timeout, $jsonText);
            } catch (ReduException $e) {
                if ($e->status !== 429 || $e->errorCode !== 'rate_limited' || $attempt >= $this->maxRateLimitRetries) {
                    throw $e;
                }
                $wait = $e->retryAfter ?? $this->pollInterval;
                if ($wait > self::MAX_RETRY_AFTER) {
                    throw $e;
                }
                $this->sleep($wait);
            }
        }
    }
}
