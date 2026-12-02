<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;
use Redu\Sandbox\Internal\Secret;

/**
 * A sandbox's web terminal ($kind "web"): a root shell in the browser at $url, behind HTTP basic auth with $username
 * and password(). Anyone with the URL and the password has the shell. Where the platform offers terminals over its
 * websocket, Sandboxes::openTerminal() answers a TerminalSession instead.
 *
 * The password is answered once, by the open, and is not kept anywhere: to get a new one, open the terminal
 * again (the old one stops working, the URL stays). It never shows in a dump of this object (var_dump, print_r,
 * var_export, json_encode, serialize); read it with password().
 */
final readonly class Terminal
{
    /** The terminal's port in the sandbox, the port its public name forwards to. */
    public const PORT = 7681;
    /** The value of $kind. */
    public const KIND = 'web';

    /** "web" (an answer from before the field reads "web" too). */
    public string $kind;

    /** The id of the terminal's public name (port 7681). Sandboxes::closeTerminal() removes it. */
    public string $dnsId;
    public string $domain;
    public int $port;
    public string $url;
    /** The basic-auth user name. */
    public string $username;
    /** redu's sentence about the terminal. */
    public ?string $note;
    private ?Secret $password;

    /**
     * @param array<string, mixed> $data the JSON object redu answered
     * @param PendingRequest|null $pending the open's 202, whose username, password and note fill what the
     *                                     request's end does not carry
     */
    public function __construct(#[\SensitiveParameter] array $data, ?PendingRequest $pending = null)
    {
        $f = new Fields($data);
        $this->kind = $f->optStr('kind') ?? self::KIND;
        $id = $data['dns_id'] ?? '';
        $this->dnsId = \is_int($id) ? (string) $id : $f->str('dns_id');
        $this->domain = $f->str('domain');
        $this->port = $f->int('port');
        $this->url = $f->requiredStr('url');
        $username = $f->str('username');
        $this->username = $username === '' && $pending !== null ? (string) $pending->username : $username;
        $note = $f->optStr('note');
        $this->note = ($note === null || $note === '') && $pending !== null ? $pending->note : $note;
        $password = $pending !== null ? $pending->password() : $f->optStr('password');
        $this->password = $password === null || $password === '' ? null : new Secret($password);
    }

    /**
     * The basic-auth password, answered only by the open. Null on a terminal read from a request's end without
     * its 202 (Sandboxes::getRequest()).
     */
    public function password(): ?string
    {
        return $this->password?->reveal();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'kind' => $this->kind, 'dnsId' => $this->dnsId, 'domain' => $this->domain, 'port' => $this->port, 'url' => $this->url,
            'username' => $this->username, 'note' => $this->note, 'password' => $this->password === null ? null : '[hidden]',
        ];
    }

    /** @return array<string, mixed> serialized without the password */
    public function __serialize(): array
    {
        return [
            'kind' => $this->kind, 'dns_id' => $this->dnsId, 'domain' => $this->domain, 'port' => $this->port, 'url' => $this->url,
            'username' => $this->username, 'note' => $this->note,
        ];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->kind = (string) ($data['kind'] ?? self::KIND);
        $this->dnsId = (string) ($data['dns_id'] ?? '');
        $this->domain = (string) ($data['domain'] ?? '');
        $this->port = (int) ($data['port'] ?? 0);
        $this->url = (string) ($data['url'] ?? '');
        $this->username = (string) ($data['username'] ?? '');
        $this->note = $data['note'] ?? null;
        $this->password = null;
    }
}
