<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * What a request that answered 202 is, read from its workflow id (the shapes the API gives them).
 */
enum RequestKind: string
{
    case Create = 'create';
    case Delete = 'delete';
    case AddPublicName = 'add_public_name';
    case RemovePublicName = 'remove_public_name';
    /**
     * A terminal's open or its close: they share one workflow id per sandbox. A finished one sets
     * RequestState::$terminal (an open) or RequestState::$terminalClosed (a close).
     */
    case Terminal = 'terminal';
    /** An extend. A finished one sets RequestState::$extended. */
    case Extend = 'extend';
    /** A pause, a suspend or a resume: they share one workflow id per sandbox. A finished one sets RequestState::$state. */
    case StateChange = 'state';
    /** A snapshot's take: one workflow id per sandbox ("sandbox-snapshot-<id>"). A finished one sets RequestState::$snapshot. */
    case Snapshot = 'snapshot';
    /** A snapshot's delete. */
    case DeleteSnapshot = 'delete_snapshot';
    /** A fork. A finished one sets RequestState::$sandbox: the new copy. */
    case Fork = 'fork';
    /** A resize: one workflow id per sandbox ("sandbox-resize-<id>"). A finished one sets RequestState::$resized. */
    case Resize = 'resize';
    /**
     * A change of a sandbox's egress rules: one workflow id per sandbox ("sandbox-egress-rules-<id>"). A finished one
     * sets RequestState::$egress.
     */
    case ChangeEgress = 'change_egress';
    /**
     * A change of a sandbox's lifecycle: one at a time per sandbox ("sandbox-lifecycle-<id>"). A finished one sets
     * RequestState::$lifecycle.
     */
    case Lifecycle = 'lifecycle';
    /** A change of a sandbox's secrets: one at a time per sandbox ("sandbox-secrets-<id>"). A finished one sets RequestState::$secrets. */
    case Secrets = 'secrets';
    /**
     * A change of a sandbox's SSH keys ("sandbox-ssh-keys-<id>"), or a removal of every key ("sandbox-ssh-revoke-<id>").
     * A finished one sets RequestState::$ssh.
     */
    case SshKeys = 'ssh_keys';
    /** A template build's start ("sandbox-template-build-<uuid>"). A finished one sets RequestState::$build. */
    case TemplateBuild = 'template_build';
    /** A built template's delete ("sandbox-template-delete-<template id>-<uuid>"). */
    case DeleteTemplate = 'delete_template';

    private const PREFIXES = [
        'sandbox-create-' => 'create',
        'sandbox-delete-' => 'delete',
        'sandbox-dns-add-' => 'add_public_name',
        'sandbox-dns-remove-' => 'remove_public_name',
        'sandbox-terminal-' => 'terminal',
        'sandbox-extend-' => 'extend',
        'sandbox-state-' => 'state',
        'sandbox-fork-' => 'fork',
        'sandbox-snapshot-delete-' => 'delete_snapshot',
        'sandbox-resize-' => 'resize',
        'sandbox-egress-rules-' => 'change_egress',
        'sandbox-lifecycle-' => 'lifecycle',
        'sandbox-secrets-' => 'secrets',
        'sandbox-ssh-keys-' => 'ssh_keys',
        'sandbox-ssh-revoke-' => 'ssh_keys',
    ];

    /**
     * A snapshot's take, by its whole shape: "sandbox-snapshot-" and the sandbox's id. A snapshot's delete
     * ("sandbox-snapshot-delete-...") and its read ("sandbox-snapshot-get-...") share the prefix, so
     * the API tells them apart this way, and so does this client.
     */
    private const SNAPSHOT_TAKE = '/^sandbox-snapshot-[0-9a-f-]{36}$/D';

    /**
     * A template build's start and a template's delete, by their whole shapes: a build's read
     * ("sandbox-template-build-get-...") and its cancel ("sandbox-template-build-delete-...") are not requests read at
     * /v1/sandboxes/requests.
     */
    private const TEMPLATE_BUILD = '/^sandbox-template-build-[0-9a-f-]{36}$/D';
    private const TEMPLATE_DELETE = '/^sandbox-template-delete-[0-9a-f-]{36}-[0-9a-f-]{36}$/D';

    /** The kind of a workflow id, or null for an id of another shape. */
    public static function ofWorkflowId(string $workflowId): ?self
    {
        $id = strtolower($workflowId);
        if (preg_match(self::SNAPSHOT_TAKE, $id) === 1) {
            return self::Snapshot;
        }
        if (preg_match(self::TEMPLATE_BUILD, $id) === 1) {
            return self::TemplateBuild;
        }
        if (preg_match(self::TEMPLATE_DELETE, $id) === 1) {
            return self::DeleteTemplate;
        }
        foreach (self::PREFIXES as $prefix => $kind) {
            if (str_starts_with($id, $prefix)) {
                return self::from($kind);
            }
        }
        return null;
    }

    /**
     * How long a request of this kind can run at most, in seconds, as the API limits it
     * (create 40 m, delete 30 m, a name's add 20 m, a name's removal 15 m, a terminal's
     * open 30 m, an extend 10 m, a pause 10 m and a suspend or a resume 35 m, a snapshot's take 40 m and its delete
     * 30 m, a fork 45 m, a resize 20 m, a change of egress rules 15 m, a lifecycle change 25 m, a change of secrets 55 m,
     * a change of SSH keys 170 m (a removal of every key's, which shares the kind; an add or a removal of one ends by 55
     * m), a template build's start 12 m, a template's delete 10 m). Waiting longer cannot help: the workflow has ended by
     * then.
     */
    public function limitSeconds(): float
    {
        return match ($this) {
            self::Create => 40 * 60.0,
            self::Delete => 30 * 60.0,
            self::AddPublicName => 20 * 60.0,
            self::RemovePublicName => 15 * 60.0,
            self::Terminal => 30 * 60.0,
            self::Extend => 10 * 60.0,
            self::StateChange => 35 * 60.0,
            self::Snapshot => 40 * 60.0,
            self::DeleteSnapshot => 30 * 60.0,
            self::Fork => 45 * 60.0,
            self::Resize => 20 * 60.0,
            self::ChangeEgress => 15 * 60.0,
            self::Lifecycle => 25 * 60.0,
            self::Secrets => 55 * 60.0,
            self::SshKeys => 170 * 60.0,
            self::TemplateBuild => 12 * 60.0,
            self::DeleteTemplate => 10 * 60.0,
        };
    }
}
