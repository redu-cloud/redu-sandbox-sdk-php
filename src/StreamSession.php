<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;
use Redu\Sandbox\Internal\Secret;

/**
 * A session through the platform's websocket ($kind "websocket"): a terminal (TerminalSession) or one SSH connection
 * (SshSession). Open $url within 60 seconds, once, with a websocket client of your own, offering subprotocols() (or
 * with token() as a bearer token); binary messages carry the session's bytes both ways.
 *
 * The token is answered once and opens one session. It never shows in a dump of this object (var_dump, print_r,
 * var_export, json_encode), nor do the subprotocols, which carry it; serialize() refuses the object. Read them with
 * token() and subprotocols().
 */
readonly class StreamSession
{
    /** The value of $kind. */
    public const KIND = 'websocket';

    /** The sandbox's id. */
    public string $id;
    public string $kind;
    public string $sessionId;
    public string $url;
    /** The session's protocol: the first of subprotocols(). */
    public string $protocol;
    /** When the token stops opening a session: 60 seconds after it was handed out. */
    public ?string $expiresAt;
    /** Seconds with no byte either way before the session closes. */
    public ?int $idleTimeoutS;
    /** redu's sentence about the session. */
    public ?string $note;
    private Secret $token;
    /** @var list<Secret> */
    private array $subprotocols;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(#[\SensitiveParameter] array $data)
    {
        $f = new Fields($data);
        $this->id = $f->str('id');
        $this->kind = $f->requiredStr('kind');
        $this->sessionId = $f->str('session_id');
        $this->url = $f->requiredStr('url');
        $this->protocol = $f->str('protocol');
        $this->expiresAt = $f->optStr('expires_at');
        $this->idleTimeoutS = $f->optInt('idle_timeout_s');
        $this->note = $f->optStr('note');
        $this->token = new Secret($f->requiredStr('token'));
        $this->subprotocols = array_map(static fn (string $p): Secret => new Secret($p), $f->optStrings('subprotocols') ?? []);
    }

    /** The one-time token: good for 60 seconds and one session. */
    public function token(): string
    {
        return $this->token->reveal();
    }

    /**
     * The websocket subprotocols to offer when opening $url: the protocol, and one that carries the token.
     *
     * @return list<string>
     */
    public function subprotocols(): array
    {
        return array_map(static fn (Secret $p): string => $p->reveal(), $this->subprotocols);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'sessionId' => $this->sessionId, 'url' => $this->url,
            'protocol' => $this->protocol, 'expiresAt' => $this->expiresAt, 'idleTimeoutS' => $this->idleTimeoutS,
            'note' => $this->note, 'token' => '[hidden]', 'subprotocols' => '[hidden]',
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('redu: a session carries a one-time token and is not serialized: open another when you need one');
    }
}
