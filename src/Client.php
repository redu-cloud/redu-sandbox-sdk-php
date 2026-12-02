<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Http\CurlHttpClient;
use Redu\Sandbox\Http\HttpClient;
use Redu\Sandbox\Internal\Errors;
use Redu\Sandbox\Internal\Json;
use Redu\Sandbox\Internal\Secret;
use Redu\Sandbox\Internal\Transport;

/**
 * A client for the redu.cloud API. Version 0.1 covers sandboxes: isolated machines started from a template,
 * for running commands.
 *
 *     $client = new Redu\Sandbox\Client(apiKey: getenv('REDU_API_KEY'));
 *     $sb = $client->sandboxes->create(template: 'ubuntu-node');
 *     $out = $client->sandboxes->exec($sb->id, 'node -v');
 *
 * Every refusal or failure is a ReduException carrying redu's stable code, its message and hint.
 */
final class Client
{
    /** This client's version, sent in its User-Agent. */
    public const VERSION = '0.1.0';
    /** Where the API is when neither $baseUrl nor REDU_API_BASE says otherwise. */
    public const DEFAULT_BASE_URL = 'https://console.redu.cloud';
    /** One HTTP request, in seconds. redu holds a sandbox request up to about 40 s before it answers 202, and this leaves room for that. */
    public const DEFAULT_REQUEST_TIMEOUT = 120.0;
    /** Between reads of a request that answered 202, in seconds. */
    public const DEFAULT_POLL_INTERVAL = 5.0;
    /** How many times a 429 rate_limited is sent again after its Retry-After. */
    public const DEFAULT_MAX_RATE_LIMIT_RETRIES = 2;

    /** Every /v1/sandboxes route. */
    public readonly Sandboxes $sandboxes;
    private readonly Transport $transport;

    /**
     * Give one credential: $apiKey, $token or $tokenSource. With none, the client reads REDU_API_KEY from the
     * environment.
     *
     * @param string|null $apiKey an API key, sent as "Authorization: Bearer <key>". A key reaches sandboxes only
     *                            when it was granted sandbox:* or the route's own sandbox:<action>: a full-access
     *                            "*" key does not include them (403 insufficient_scope).
     * @param string|null $token a signed-in session's access token, sent as "Authorization: Bearer <token>"
     * @param (callable(): string)|null $tokenSource hands a fresh session token to each request
     * @param string|null $baseUrl where the API is: default REDU_API_BASE, else DEFAULT_BASE_URL
     * @param float $requestTimeout seconds one HTTP request may take; 0 means no limit
     * @param float $pollInterval seconds between reads of a request that answered 202
     * @param int $maxRateLimitRetries how many times a request refused by redu's rate limits (429 rate_limited)
     *                                 is sent again after its Retry-After. Safe for every route: the limits
     *                                 answer before any route runs.
     * @param string|null $userAgent default "redu-sandbox-sdk-php/<VERSION>"
     * @param HttpClient|null $httpClient what sends the requests; default CurlHttpClient
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        #[\SensitiveParameter] ?string $token = null,
        ?callable $tokenSource = null,
        ?string $baseUrl = null,
        float $requestTimeout = self::DEFAULT_REQUEST_TIMEOUT,
        float $pollInterval = self::DEFAULT_POLL_INTERVAL,
        int $maxRateLimitRetries = self::DEFAULT_MAX_RATE_LIMIT_RETRIES,
        ?string $userAgent = null,
        ?HttpClient $httpClient = null,
    ) {
        $given = ($apiKey !== null ? 1 : 0) + ($token !== null ? 1 : 0) + ($tokenSource !== null ? 1 : 0);
        if ($given > 1) {
            throw new \InvalidArgumentException('redu: give an API key or a token, not both');
        }
        if ($apiKey === '' || $token === '') {
            throw new \InvalidArgumentException('redu: a credential cannot be empty');
        }
        if ($requestTimeout < 0 || $pollInterval < 0 || $maxRateLimitRetries < 0) {
            throw new \InvalidArgumentException('redu: the request timeout, the poll interval and the rate limit retries cannot be negative');
        }
        if ($given === 0) {
            $env = getenv('REDU_API_KEY');
            if (!\is_string($env) || $env === '') {
                throw new \InvalidArgumentException('redu: no credential: give apiKey or token, or set REDU_API_KEY');
            }
            $apiKey = $env;
        }
        if ($tokenSource !== null) {
            $source = \Closure::fromCallable($tokenSource);
            $credential = static function () use ($source): string {
                $t = $source();
                if (!\is_string($t) || $t === '') {
                    throw new \RuntimeException('redu: the token source returned no token');
                }
                return $t;
            };
        } else {
            $secret = new Secret((string) ($apiKey ?? $token));
            $credential = static fn (): string => $secret->reveal();
        }
        if ($baseUrl === null || $baseUrl === '') {
            $env = getenv('REDU_API_BASE');
            $baseUrl = \is_string($env) && $env !== '' ? $env : self::DEFAULT_BASE_URL;
        }
        $baseUrl = rtrim($baseUrl, '/');
        if (!str_starts_with($baseUrl, 'http://') && !str_starts_with($baseUrl, 'https://')) {
            throw new \InvalidArgumentException(sprintf('redu: the base URL must start with http:// or https://, got "%s"', $baseUrl));
        }
        $this->transport = new Transport(
            $httpClient ?? new CurlHttpClient(),
            $credential,
            $baseUrl,
            $requestTimeout,
            $pollInterval,
            $maxRateLimitRetries,
            $userAgent ?? 'redu-sandbox-sdk-php/' . self::VERSION,
            static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            },
        );
        $this->sandboxes = new Sandboxes($this->transport);
    }

    /** The base URL this client calls, without a trailing slash. */
    public function baseUrl(): string
    {
        return $this->transport->baseUrl;
    }

    /**
     * GET /v1/capabilities: what the API offers this caller (its scopes, and which features are on for it).
     *
     * @return array<string, mixed>
     */
    public function capabilities(): array
    {
        $path = '/v1/capabilities';
        $res = $this->transport->request('GET', $path);
        if (trim($res->body) === '') {
            return [];
        }
        $out = Json::object($res->body);
        if ($out === null) {
            throw Errors::unexpected($res, 'GET', $path, 'the capabilities');
        }
        return $out;
    }

    /**
     * Whether sandboxes are on for this caller, from the sandboxes block of GET /v1/capabilities (which follows the same
     * gate as the routes). For an API key it says whether they are open to the key's account; the key still needs a
     * sandbox scope.
     */
    public function sandboxesEnabled(): bool
    {
        $caps = $this->capabilities();
        $s = $caps['sandboxes'] ?? null;
        return \is_array($s) && ($s['enabled'] ?? false) === true;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->transport->baseUrl];
    }
}
