<?php

declare(strict_types=1);

namespace Redu\Sandbox\Http;

/**
 * One HTTP answer: its status, its headers (names in lower case) and its body as bytes.
 *
 * A terminal's answer carries its password, so a dump of a Response never shows the body.
 */
final class Response
{
    /** @var array<string, string> */
    private array $headers = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        array $headers,
        #[\SensitiveParameter] public readonly string $body,
    ) {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower((string) $name)] = $value;
        }
    }

    /** The value of a header, or null when the answer has none. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'headers' => $this->headers, 'body' => '[' . strlen($this->body) . ' bytes]'];
    }
}
