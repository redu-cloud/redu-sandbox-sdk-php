<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Http\Response;
use Redu\Sandbox\Internal\Errors;
use Redu\Sandbox\Internal\Json;
use Redu\Sandbox\Internal\Transport;

/**
 * Every /v1/sandboxes route, answered as the redu API answers it. Reach it as $client->sandboxes.
 *
 * An account that sandboxes are not open to gets 403 sandboxes_not_available on every route (Client::sandboxesEnabled()
 * tells whether they are open to it).
 * Extend, pause, suspend, resume, files and background commands need the redu API version that adds them; an
 * API from before answers them 404 not_found. So do snapshots, forks and the egress log (the version after
 * that), and an API from before refuses a create's snapshot and egress (400 validation_error). So do the resize
 * and the audit log (the version after that), and an API from before refuses a create's size, network and volumes.
 * So does a change of egress rules (21 Nov 2026). A sandbox's lifecycle, the limits, ended sandboxes, templates built
 * from container images, secrets, SSH and the terminal over the platform's websocket need the API version of
 * 27 Nov 2026: an API from before answers their routes 404 not_found, and refuses a
 * create's idle_pause_s or secrets (400 validation_error). A sandbox with no end (timeout_s 0), the free sandbox
 * (create(free: ...)) and the limits' maxLifetimeS, noEnd and freeSandbox need the API version of 1 Dec 2026: an API from
 * before refuses timeout_s 0 and free (400 validation_error), and those three read null.
 *
 * Every refusal or failure is a ReduException. Input this client refuses before sending anything is an
 * \InvalidArgumentException.
 */
final class Sandboxes
{
    /** How many requests one exec() or startCommand() sends at most, unless told otherwise. */
    public const DEFAULT_EXEC_ATTEMPTS = 4;
    /** The most one file read answers with: 8 MiB. A longer file is read in ranges. */
    public const FILE_READ_MAX_BYTES = 8 * 1024 * 1024;
    /** The largest file writeFile() sends: 12 MiB less 64 KiB (12517376 bytes), as the API takes it. */
    public const FILE_WRITE_MAX_BYTES = 12 * 1024 * 1024 - 64 * 1024;
    /** The longest wait getCommand() takes: 20 s. */
    public const COMMAND_WAIT_MAX_MS = 20000;
    /** The signals stopCommand() sends. TERM is the default. */
    public const SIGNALS = ['TERM', 'KILL', 'INT', 'HUP', 'QUIT', 'USR1', 'USR2'];
    /** The memory sizes a create or a template build may ask, in MB: 1024 is the smallest. */
    public const MEMORY_MB = [1024, 2048, 4096, 8192];
    /** The most ended sandboxes one page answers; 50 when no limit is asked. */
    public const ENDED_PAGE_MAX_LIMIT = 100;
    /**
     * How many requests one open of a session through the platform (openSsh(), a terminal over the websocket) sends at
     * most when redu answers 202: its token is good for a minute and opens one session, so redu keeps none for later and
     * says to open it again.
     */
    public const SESSION_OPEN_ATTEMPTS = 3;

    /**
     * The codes the sandbox routes answer a failure of their own with (with the bind layer's refusals of a name, and
     * the terminal's refusals). A 5xx with one of
     * these is redu's answer about the request; a 5xx without one (a proxy's page, a gateway timeout) says
     * nothing about it.
     */
    public const SANDBOX_ANSWER_CODES = [
        'sandboxes_not_available', 'sandbox_not_found', 'template_not_found', 'template_unavailable',
        'sandbox_not_running', 'sandbox_deleting', 'quota_exceeded', 'sandbox_busy', 'invalid_request',
        'sandboxes_unavailable', 'exec_outcome_unknown', 'exec_not_started', 'exec_result_lost',
        'sandbox_not_public', 'address_quota_exceeded', 'sandbox_ending', 'name_in_use', 'sandbox_request_failed',
        'DOMAIN_TAKEN', 'DOMAIN_UNVERIFIED', 'TARGET_NOT_ALLOWED', 'domain_check_failed', 'terminal_busy',
        'terminal_download_failed', 'terminal_checksum_mismatch', 'terminal_port_in_use', 'terminal_unsupported',
        'terminal_not_started',
        // pause, suspend, resume, extend, files and background commands
        'sandbox_suspended', 'sandbox_cannot_suspend', 'sandbox_resume_unavailable', 'sandbox_state_busy',
        'max_spend_reached', 'file_not_found', 'file_too_large', 'range_not_satisfiable', 'command_not_found',
        // snapshots, a create from a snapshot, and forks: a 503 snapshot_not_taken, snapshot_outcome_unknown,
        // snapshot_server_unavailable or fork_no_room is how the request ended, never an answer that did not come
        'snapshot_not_found', 'snapshot_limit_reached', 'sandbox_busy_for_snapshot', 'snapshot_not_possible',
        'snapshot_not_taken', 'snapshot_outcome_unknown', 'snapshot_unavailable', 'snapshot_server_unavailable',
        'snapshot_deleting', 'snapshot_in_progress', 'fork_not_now', 'fork_unsupported', 'fork_no_room',
        // a create's size and network, a resize, the event logs (connections and audit), and the refusals redu has
        // for volumes and for groups: a 502 resize_failed, resize_incomplete, resize_outcome_unknown or
        // event_log_unreadable is how the request ended, never an answer that did not come
        'size_unsupported', 'network_not_found', 'network_unusable', 'resize_not_available', 'resize_out_of_range',
        'resize_refused', 'resize_failed', 'resize_incomplete', 'resize_outcome_unknown', 'resize_limit_reached',
        'resize_busy', 'event_log_unreadable', 'too_many_log_reads', 'volume_not_found', 'volume_in_use',
        'volume_not_available', 'volume_unsupported', 'too_many_volumes', 'volumes_unavailable', 'sandbox_has_volumes',
        'security_group_quota_exceeded', 'command_stop_unconfirmed', 'volume_attach_failed',
        // a change of a running sandbox's egress rules: a 502 egress_change_outcome_unknown is how it ended
        'egress_change_unavailable', 'egress_change_unsupported', 'egress_change_busy', 'egress_change_outcome_unknown',
        'egress_not_filtered', 'egress_rules_refused', 'sandbox_changing',
        // a sandbox's lifecycle and its spend: a 502 idle_pause_outcome_unknown and a 503 usage_not_current are how the
        // request ended, never an answer that did not come
        'lifecycle_busy', 'idle_pause_not_changeable', 'idle_pause_change_unsupported', 'idle_pause_outcome_unknown',
        'max_spend_below_spend', 'usage_not_current', 'spend_cap_reached',
        // templates built from container images
        'template_build_in_progress', 'template_build_not_found', 'template_build_rate_limited', 'template_build_refused',
        'template_builds_unavailable', 'template_in_use', 'template_limit_reached', 'template_name_taken',
        // secrets bound to hosts: a 502 secrets_failed or secrets_outcome_unknown is how the change ended
        'secrets_change_busy', 'secrets_unavailable', 'secrets_unsupported', 'secrets_refused', 'secrets_need_egress_filtering',
        'secrets_failed', 'secrets_outcome_unknown',
        // SSH and the sessions through the platform: a 502 ssh_failed or ssh_outcome_unknown is how the change ended
        'ssh_keys_busy', 'ssh_unavailable', 'ssh_unsupported', 'ssh_keys_revoked', 'ssh_key_refused', 'ssh_failed',
        'ssh_outcome_unknown', 'denied_by_sandbox_rules', 'terminal_unavailable', 'sessions_not_closable',
        // a sandbox with no end (timeout_s 0 at a create or an extend): a 503 no_end_unavailable
        // is how the request ended (nothing was made or changed), never an answer that did not come
        'no_end_needs_card', 'no_end_unavailable',
        // the account's free sandbox
        'free_sandbox_options', 'free_sandbox_mcp_only', 'free_sandbox_exists', 'free_sandbox_creating',
        'free_sandbox_hours_used', 'free_sandbox_size', 'free_sandbox_unavailable',
    ];

    /** The most volumes a create attaches. redu checks it. */
    public const VOLUMES_MAX = 2;

    /**
     * The least time one read of GET /v1/sandboxes/requests/{workflow_id} may take, in seconds, whatever the request
     * timeout (unless that is 0, no limit): redu holds that read open while the request runs, up to 10 s
     * (SANDBOX_REQUEST_WAIT_MS, never more than the 40 s of a route's own wait), so a shorter timeout would cut
     * every read of a slow request.
     */
    public const REQUEST_READ_TIMEOUT_MIN = 60.0;

    /** The codes of a command's run that say it ran nothing and stay its key's answer. */
    private const RAN_NOTHING_KEY_BOUND = ['exec_not_started', 'sandbox_busy'];
    /** Codes that only a command's own run answers with, never the route before it. */
    private const RUN_OUTCOME_RAN_NOTHING = ['exec_not_started', 'sandbox_busy', 'sandbox_not_running'];

    /** @internal Made by Client. */
    public function __construct(private readonly Transport $t)
    {
    }

    // -- reads ---------------------------------------------------------------------------------------------

    /**
     * GET /v1/sandboxes/templates: the templates a sandbox can be made from, each with the size its sandboxes get.
     *
     * @return list<Template>
     */
    public function templates(): array
    {
        $path = '/v1/sandboxes/templates';
        $res = $this->read($path, 'the templates');
        $m = Json::object($res->body);
        $list = $res->status === 200 && $m !== null ? ($m['templates'] ?? null) : null;
        $out = \is_array($list) && array_is_list($list)
            ? self::decode(static fn () => array_map(static fn ($t) => new Template(self::obj($t)), $list))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the templates');
    }

    /**
     * GET /v1/sandboxes: the caller's live sandboxes.
     *
     * @return list<Sandbox>
     */
    public function list(): array
    {
        $path = '/v1/sandboxes';
        $res = $this->read($path, 'the list of sandboxes');
        $m = Json::object($res->body);
        $list = $res->status === 200 && $m !== null ? ($m['sandboxes'] ?? null) : null;
        $out = \is_array($list) && array_is_list($list)
            ? self::decode(static fn () => array_map(static fn ($s) => new Sandbox(self::obj($s)), $list))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the list');
    }

    /** GET /v1/sandboxes/{id}: one sandbox. 404 sandbox_not_found once it is deleted or has ended. */
    public function get(string $id): Sandbox
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id');
        $res = $this->read($path, 'the sandbox');
        return self::sandboxOf($res, 200) ?? throw Errors::unexpected($res, 'GET', $path, 'the sandbox');
    }

    // -- create and delete ---------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes: returns the sandbox once it is running (201). When redu answers 202 (still being made
     * after about 40 s), the request is waited on through GET /v1/sandboxes/requests/{workflow_id} for at most
     * $waitTimeout seconds (null: the longest a create can run). startCreate() does not wait.
     *
     * A create whose answer was lost is never sent again by this client: it may still be running, and a second
     * one makes a second sandbox (list() shows the first once it is ready). With $idempotencyKey, redu stores
     * the first 2xx answer (201, or its 202) under the key and the credential for 24 hours, so repeating the
     * call with the same key AFTER it answered gets that answer again instead of a second sandbox. A repeat
     * while the first is still waiting for its answer is not covered.
     *
     * @param string|null $template a template's name or id from templates(). Give exactly one of $template and
     *                              $snapshot.
     * @param string|null $name 1 to 255 printable characters
     * @param int|null $timeoutS how long it lives before it is deleted by itself: 60 seconds up to the account's longest
     *                           life (limits()->maxLifetimeS: 2592000, 30 days, for an account with no card; up to
     *                           31536000, 365 days), 3600 when left out; extend() keeps it longer. Or 0 for a sandbox with
     *                           NO END, where limits()->noEnd is true (an account with a card), never with volumes and
     *                           never for the free sandbox: its $expiresAt and $maxExpiresAt are then null, and it runs
     *                           until it is deleted, or until its spend cap, its API key's monthly cap or a suspended
     *                           account ends it; it is billed by use as any sandbox. 403 no_end_needs_card (no card), 503
     *                           no_end_unavailable (not right now: no sandbox was kept), and a 400 validation_error on
     *                           timeout_s that says why otherwise (not offered, volumes attached, above the account's
     *                           longest life). Sent as given: redu decides both the longest life and who may have no end.
     * @param array<string, string>|null $env up to 64 variables, 32 KiB in all
     * @param bool $public put it on the account's own network, so that it can have public names and a web terminal
     * @param float|null $maxSpend a spend cap in GBP (0.10 to 1000): when what it has cost reaches it, the sandbox
     *                             is deleted, and nothing is charged above it. Needs the redu API version that
     *                             adds spend caps: an API without it refuses the field.
     * @param string|null $snapshot the id of an available snapshot of yours (listSnapshots()) instead of a
     *                              template: the sandbox starts with its files, memory and running programs, at
     *                              its size, on the server that keeps it. 404 snapshot_not_found, 409
     *                              snapshot_unavailable (still being taken, being deleted, or failed), 503
     *                              snapshot_server_unavailable (that server cannot start it now: nothing was made).
     * @param EgressPolicy|null $egress what it may connect out to; null: everything is allowed. Every read shows it
     *                                  (Sandbox::$egress).
     * @param int|null $vcpus 1 to 4; null: the template's own. With $memoryMb and $diskGb, from a template only (a
     *                        sandbox made from a snapshot has the snapshot's size). 400 size_unsupported when the
     *                        template cannot be made at that size. Every read shows the sandbox's size.
     * @param int|null $memoryMb one of MEMORY_MB (1024, 2048, 4096 and 8192); null: the template's own
     * @param int|null $diskGb 1 to 10, at least that much disk (a template with more keeps its own); null: the
     *                         template's own
     * @param string|null $networkId one of your private networks (GET /v1/private_networks): the sandbox reaches your
     *                               machines there (their own security groups decide what it may reach), all its
     *                               traffic leaves through that network, and it is not public (not with $public).
     *                               404 network_not_found, 409 network_unusable (no IPv4 subnet).
     * @param list<VolumeMount|string>|null $volumes up to VOLUMES_MAX (2) volumes of yours to attach and mount, from a
     *                               template only: each a VolumeMount, or a volume's id (mounted at /mnt/volumes/<id>,
     *                               formatted when blank). When the sandbox is deleted or ends they are unmounted and
     *                               detached and keep their data. An API key needs volume:attach (or volume:*) beside
     *                               its sandbox scope. 404 volume_not_found, 409 volume_in_use, volume_not_available,
     *                               volumes_unavailable, 400 volume_unsupported, too_many_volumes, 502
     *                               volume_attach_failed (no sandbox was made). Every read shows them
     *                               (Sandbox::$volumes); a sandbox with volumes is not snapshotted, forked or suspended
     *                               (409 sandbox_has_volumes).
     * @param int|null $idlePauseS seconds without activity (no command, file transfer or connection) before the sandbox is
     *                             paused by itself, 0 to 86400; 0 never pauses it. A paused sandbox is billed for its
     *                             memory only, and resumes on its next command. setLifecycle() changes it later.
     * @param list<SecretInput|array<string, mixed>>|null $secrets up to 16 secrets bound to hosts (SecretInput, or
     *                               ['name' => ..., 'value' => ..., 'hosts' => [...]]): the sandbox sees a placeholder
     *                               in each env variable, and the platform puts the real value into requests to those
     *                               hosts only, so code in the sandbox never reads it. A name may not also be in $env.
     *                               A value is never shown back: every read shows their names and hosts only
     *                               (Sandbox::$secrets). It lives in the sandbox's own memory; to keep the sandbox through
     *                               the platform's maintenance (an update or a planned restart), it is written into the
     *                               sandbox's saved state on the server it runs on, readable by the platform only, and
     *                               removed when the sandbox is brought back. 409 secrets_unavailable,
     *                               secrets_need_egress_filtering.
     * @param bool|null $free true asks for the account's free sandbox: 1 vCPU and 1 GB of memory from a template, never
     *                        charged, one at a time, with 50 hours a calendar month (UTC) of running and paused time
     *                        (suspended time does not count). When the month's hours are used it is deleted, and a new one
     *                        can be made from the 1st of the next month (limits()->freeSandbox shows its hours). It never
     *                        has no end, and it lives at most 30 days after its create, extends included. false asks for a
     *                        paid sandbox. Sent only when given; left out, an account with no card asks for its free
     *                        sandbox and any other for a paid one. The free sandbox is created through the redu MCP only,
     *                        so from this client a create that asks for it is refused (403 free_sandbox_mcp_only); once
     *                        made it is used as any sandbox. It takes no snapshot, size other than its own, diskGb, public,
     *                        networkId, volumes, maxSpend or timeout_s 0 (403 free_sandbox_options). 403
     *                        free_sandbox_exists (delete it to make another), 409 free_sandbox_creating, 402
     *                        free_sandbox_hours_used, 403 free_sandbox_unavailable (the account cannot have one now).
     */
    public function create(
        ?string $template = null,
        ?string $name = null,
        ?int $timeoutS = null,
        #[\SensitiveParameter] ?array $env = null,
        bool $public = false,
        ?float $maxSpend = null,
        ?string $idempotencyKey = null,
        ?float $waitTimeout = null,
        ?string $snapshot = null,
        ?EgressPolicy $egress = null,
        ?int $vcpus = null,
        ?int $memoryMb = null,
        ?int $diskGb = null,
        ?string $networkId = null,
        ?array $volumes = null,
        ?int $idlePauseS = null,
        #[\SensitiveParameter] ?array $secrets = null,
        ?bool $free = null,
    ): Sandbox {
        $r = $this->startCreate($template, $name, $timeoutS, $env, $public, $maxSpend, $idempotencyKey, snapshot: $snapshot, egress: $egress,
            vcpus: $vcpus, memoryMb: $memoryMb, diskGb: $diskGb, networkId: $networkId, volumes: $volumes, idlePauseS: $idlePauseS,
            secrets: $secrets, free: $free);
        if ($r instanceof Sandbox) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->sandbox ?? throw self::endedWithout($r, 201, 'redu ended the create without a sandbox.');
    }

    /**
     * POST /v1/sandboxes without waiting: the running sandbox (201), or the 202's PendingRequest, whose
     * $workflowId is read with getRequest() or waitForRequest(). The parameters are create()'s.
     *
     * @param array<string, string>|null $env
     * @param list<VolumeMount|string>|null $volumes
     * @param list<SecretInput|array<string, mixed>>|null $secrets
     */
    public function startCreate(
        ?string $template = null,
        ?string $name = null,
        ?int $timeoutS = null,
        #[\SensitiveParameter] ?array $env = null,
        bool $public = false,
        ?float $maxSpend = null,
        ?string $idempotencyKey = null,
        ?string $snapshot = null,
        ?EgressPolicy $egress = null,
        ?int $vcpus = null,
        ?int $memoryMb = null,
        ?int $diskGb = null,
        ?string $networkId = null,
        ?array $volumes = null,
        ?int $idlePauseS = null,
        #[\SensitiveParameter] ?array $secrets = null,
        ?bool $free = null,
    ): Sandbox|PendingRequest {
        if (($template === null) === ($snapshot === null)) {
            throw new \InvalidArgumentException('redu: create needs exactly one of a template (templates()) and a snapshot (listSnapshots())');
        }
        $size = array_filter(['vcpus' => $vcpus, 'memory_mb' => $memoryMb, 'disk_gb' => $diskGb], static fn (?int $v): bool => $v !== null);
        if ($snapshot !== null && $size !== []) {
            throw new \InvalidArgumentException("redu: a sandbox made from a snapshot has the snapshot's size: leave out vcpus, memoryMb and diskGb");
        }
        if ($networkId === '') {
            throw new \InvalidArgumentException('redu: networkId is a private network\'s id (GET /v1/private_networks)');
        }
        if ($public && $networkId !== null) {
            throw new \InvalidArgumentException('redu: give public or networkId, not both');
        }
        if ($template === '' || $snapshot === '') {
            throw new \InvalidArgumentException($template === '' ? 'redu: create needs a template' : 'redu: create needs a snapshot id');
        }
        if ($snapshot !== null && $volumes !== null) {
            throw new \InvalidArgumentException('redu: a sandbox made from a snapshot cannot be given volumes at its create: create it from a template');
        }
        $vols = $volumes === null ? null : self::volumesBody($volumes);
        $secretsBody = $secrets === null ? null : self::secretsBody($secrets);
        $body = $template !== null ? ['template' => $template] : ['snapshot' => $snapshot];
        if ($name !== null) {
            $body['name'] = $name;
        }
        if ($timeoutS !== null) {
            $body['timeout_s'] = $timeoutS;
        }
        if ($env !== null) {
            $body['env'] = (object) $env;
        }
        if ($public) {
            $body['public'] = true;
        }
        if ($maxSpend !== null) {
            $body['max_spend'] = $maxSpend;
        }
        if ($egress !== null) {
            $body['egress'] = $egress->toArray();
        }
        $body += $size;
        if ($networkId !== null) {
            $body['network_id'] = $networkId;
        }
        if ($vols !== null) {
            $body['volumes'] = $vols;
        }
        if ($idlePauseS !== null) {
            $body['idle_pause_s'] = $idlePauseS;
        }
        if ($secretsBody !== null) {
            $body['secrets'] = $secretsBody;
        }
        // sent only when given: left out, redu decides by the account (with no card, the create is its free sandbox)
        if ($free !== null) {
            $body['free'] = $free;
        }
        $path = '/v1/sandboxes';
        $res = $this->t->request('POST', $path, $body, self::keyHeader($idempotencyKey));
        return self::sandboxOf($res, 201) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, 'the create');
    }

    /**
     * DELETE /v1/sandboxes/{id}: returns once the sandbox is gone (204). A 202 is waited on through
     * GET /v1/sandboxes/requests/{workflow_id}. startDelete() does not wait.
     */
    public function delete(string $id, ?float $waitTimeout = null): void
    {
        $p = $this->startDelete($id);
        if ($p !== null) {
            $this->waitForRequest($p->workflowId, $waitTimeout);
        }
    }

    /** DELETE /v1/sandboxes/{id} without waiting: null once the sandbox is gone (204), or the 202's PendingRequest. */
    public function startDelete(string $id): ?PendingRequest
    {
        // No body: the API refuses any field.
        return $this->noContent('DELETE', '/v1/sandboxes/' . self::seg($id, 'id'), 'the delete');
    }

    // -- snapshots -----------------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/snapshots: a snapshot of a running or paused sandbox (its files, memory and running
     * programs), returned once it is taken (201). The sandbox pauses for about a second while it is written, then
     * goes on. The snapshot is kept until deleteSnapshot(), also after the sandbox is gone, on the server the
     * sandbox ran on (not a backup); create(snapshot: ...) starts sandboxes from it. A 202 is waited on;
     * startTakeSnapshot() does not wait.
     *
     * One take at a time per sandbox: 409 snapshot_in_progress while one runs (its $workflowId is that take:
     * waitForRequest() waits for it). 409 sandbox_busy_for_snapshot (a command or a file transfer runs in it),
     * snapshot_not_possible (not running or paused), snapshot_limit_reached (delete one first). 503
     * snapshot_not_taken (ReduException::SNAPSHOT_NOT_TAKEN): nothing was kept, taking it again is safe. 503
     * snapshot_outcome_unknown (ReduException::SNAPSHOT_OUTCOME_UNKNOWN): it MAY have been taken, and then it counts
     * against the snapshot limit without being listed (redu kept no record of it, so listSnapshots() cannot show it):
     * wait a few minutes before taking another. A lost answer (network_error) or a wait that ended (wait_timeout): it
     * MAY have been taken too, and listSnapshots() shows it once it is.
     *
     * A take is never sent again by this client. With $idempotencyKey, redu keeps its first 2xx answer for the
     * key for 24 hours, as for a create.
     *
     * @param string|null $name 1 to 255 printable characters
     */
    public function takeSnapshot(string $id, ?string $name = null, ?string $idempotencyKey = null, ?float $waitTimeout = null): Snapshot
    {
        $r = $this->startTakeSnapshot($id, $name, $idempotencyKey);
        if ($r instanceof Snapshot) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->snapshot ?? throw self::endedWithout($r, 201, "redu ended the snapshot's take without a snapshot.");
    }

    /**
     * POST /v1/sandboxes/{id}/snapshots without waiting: the snapshot (201), or the 202's PendingRequest (its
     * $workflowId is "sandbox-snapshot-<id>", one per sandbox).
     */
    public function startTakeSnapshot(string $id, ?string $name = null, ?string $idempotencyKey = null): Snapshot|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/snapshots';
        $body = [];
        if ($name !== null) {
            $body['name'] = $name;
        }
        try {
            $res = $this->t->request('POST', $path, $body, self::keyHeader($idempotencyKey));
        } catch (ReduException $e) {
            // Its hint names the take under way: one workflow id per sandbox.
            if ($e->errorCode === ReduException::SNAPSHOT_IN_PROGRESS) {
                throw $e->with(['workflowId' => 'sandbox-snapshot-' . $id]);
            }
            throw $e;
        }
        return self::snapshotOf($res, 201) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, "the snapshot's take");
    }

    /**
     * GET /v1/sandboxes/snapshots: the caller's snapshots, oldest first, each with its $status (Snapshot::CREATING,
     * AVAILABLE, DELETING or ERROR).
     *
     * @return list<Snapshot>
     */
    public function listSnapshots(): array
    {
        $path = '/v1/sandboxes/snapshots';
        $res = $this->read($path, 'the list of snapshots');
        $m = Json::object($res->body);
        $list = $res->status === 200 && $m !== null ? ($m['snapshots'] ?? null) : null;
        $out = \is_array($list) && array_is_list($list)
            ? self::decode(static fn () => array_map(static fn ($s) => new Snapshot(self::obj($s)), $list))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the snapshots');
    }

    /** GET /v1/sandboxes/snapshots/{snapshot_id}: one of the caller's snapshots. 404 snapshot_not_found. */
    public function getSnapshot(string $snapshotId): Snapshot
    {
        $path = '/v1/sandboxes/snapshots/' . self::seg($snapshotId, 'snapshotId');
        $res = $this->read($path, 'the snapshot');
        return self::snapshotOf($res, 200) ?? throw Errors::unexpected($res, 'GET', $path, 'the snapshot');
    }

    /**
     * DELETE /v1/sandboxes/snapshots/{snapshot_id}: returns once the snapshot is gone (204). Sandboxes made from it
     * keep running. A 202 is waited on; startDeleteSnapshot() does not wait. 409 snapshot_deleting while it is
     * still being taken or another delete holds it: try again in a minute.
     */
    public function deleteSnapshot(string $snapshotId, ?float $waitTimeout = null): void
    {
        $p = $this->startDeleteSnapshot($snapshotId);
        if ($p !== null) {
            $this->waitForRequest($p->workflowId, $waitTimeout);
        }
    }

    /** DELETE /v1/sandboxes/snapshots/{snapshot_id} without waiting: null once it is gone (204), or the 202's PendingRequest. */
    public function startDeleteSnapshot(string $snapshotId): ?PendingRequest
    {
        // No body: the route takes none.
        return $this->noContent('DELETE', '/v1/sandboxes/snapshots/' . self::seg($snapshotId, 'snapshotId'), "the snapshot's delete");
    }

    // -- fork ----------------------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/fork: a NEW sandbox that is a running copy of a running or paused one as it is now
     * (its files, memory and running programs), at its template and size, returned once it runs (201). The
     * original goes on, pausing a moment while its memory is copied. The copy has its own id ($forkedFrom names
     * the original), its own lifetime and spend cap, the original's egress rules, and only the $env given here;
     * it is public when the original is, with no public names yet. Programs run on in the copy, so what they do
     * outside happens twice. A 202 is waited on; startFork() does not wait.
     *
     * 409 fork_not_now while a command or a file transfer runs in it (fork between commands), fork_unsupported,
     * sandbox_not_running; 503 fork_no_room (the original's server is full: try again in a few minutes). A fork
     * whose answer was lost is never sent again by this client: it may still make its copy (list() shows it, with
     * $forkedFrom), and a second fork makes a second one. $idempotencyKey works as for a create.
     *
     * @param string|null $name 1 to 255 printable characters
     * @param int|null $timeoutS the copy's own lifetime: 60 seconds up to limits()->maxLifetimeS, 3600 when left out.
     *                           Never 0: extend($copy->id, 0) takes the copy's end away.
     * @param array<string, string>|null $env the only environment the copy's commands get
     * @param float|null $maxSpend the copy's own spend cap in GBP (0.10 to 1000): the original's is not copied
     * @param int|null $idlePauseS the copy's own idle pause, 0 to 86400 seconds (0 never pauses it); null: the
     *                             original's
     */
    public function fork(
        string $id,
        ?string $name = null,
        ?int $timeoutS = null,
        #[\SensitiveParameter] ?array $env = null,
        ?float $maxSpend = null,
        ?string $idempotencyKey = null,
        ?float $waitTimeout = null,
        ?int $idlePauseS = null,
    ): Sandbox {
        $r = $this->startFork($id, $name, $timeoutS, $env, $maxSpend, $idempotencyKey, $idlePauseS);
        if ($r instanceof Sandbox) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->sandbox ?? throw self::endedWithout($r, 201, 'redu ended the fork without a sandbox.');
    }

    /**
     * POST /v1/sandboxes/{id}/fork without waiting: the copy (201), or the 202's PendingRequest. The parameters are
     * fork()'s.
     *
     * @param array<string, string>|null $env
     */
    public function startFork(
        string $id,
        ?string $name = null,
        ?int $timeoutS = null,
        #[\SensitiveParameter] ?array $env = null,
        ?float $maxSpend = null,
        ?string $idempotencyKey = null,
        ?int $idlePauseS = null,
    ): Sandbox|PendingRequest {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/fork';
        // a fork's body is strict: only the fields given, and {} for none
        $body = [];
        if ($name !== null) {
            $body['name'] = $name;
        }
        if ($timeoutS !== null) {
            $body['timeout_s'] = $timeoutS;
        }
        if ($env !== null) {
            $body['env'] = (object) $env;
        }
        if ($maxSpend !== null) {
            $body['max_spend'] = $maxSpend;
        }
        if ($idlePauseS !== null) {
            $body['idle_pause_s'] = $idlePauseS;
        }
        $res = $this->t->request('POST', $path, $body, self::keyHeader($idempotencyKey));
        return self::sandboxOf($res, 201) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, 'the fork');
    }

    // -- egress log ----------------------------------------------------------------------------------------

    /**
     * GET /v1/sandboxes/{id}/egress/log once: the sandbox's outbound connections after $since (0, or a page's
     * $nextSince), at most $limit of them (1 to 500; 0: redu's default, 200), oldest first. Read on from the page's
     * $nextSince while $more is true, or use egressEvents(). A read that gets no answer, or 202 (the read still
     * runs), is read again, up to three times in all (a read changes nothing).
     */
    public function egressLog(string $id, int $since = 0, int $limit = 0): EgressLogPage
    {
        $path = $this->egressLogPath($id, $since, $limit);
        $res = $this->read($path, 'the egress log');
        $m = Json::object($res->body);
        if ($res->status === 200 && $m !== null && \is_array($m['events'] ?? null) && array_is_list($m['events']) && \is_int($m['next_since'] ?? null)) {
            $page = self::decode(static fn () => new EgressLogPage($m));
            if ($page !== null) {
                return $page;
            }
        }
        throw Errors::unexpected($res, 'GET', $path, 'the egress log');
    }

    /**
     * Every connection event of the sandbox's log after $since, page after page (egressLog(), $limit each), as a
     * generator:
     *
     *     $events = $client->sandboxes->egressEvents($id);
     *     foreach ($events as $e) { ... }
     *     $since = $events->getReturn(); // where to read on from later
     *
     * It follows $nextSince while redu says $more: a page can come back empty with $more true when the records it
     * scanned held no connection, and the connections after them are still read. It ends at a page with $more
     * false, and returns that page's $nextSince. It never loops: a page whose $nextSince is not past the $since it
     * was read from, with events or with $more, is redu misbehaving, and is thrown as unexpected_answer (before its
     * events are handed on) rather than read again.
     *
     * @return \Generator<int, EgressEvent, mixed, int>
     */
    public function egressEvents(string $id, int $since = 0, int $limit = 0): \Generator
    {
        // checked now, not at the first iteration
        $this->egressLogPath($id, $since, $limit);
        return $this->egressPages($id, $since, $limit);
    }

    /** @return \Generator<int, EgressEvent, mixed, int> */
    private function egressPages(string $id, int $since, int $limit): \Generator
    {
        while (true) {
            $page = $this->egressLog($id, $since, $limit);
            if ($page->nextSince <= $since) {
                if ($page->events === [] && !$page->more) {
                    return $since;
                }
                throw new ReduException(
                    200, ReduException::UNEXPECTED_ANSWER,
                    sprintf('redu answered next_since %d to a read after %d: the log did not move on.', $page->nextSince, $since),
                    sprintf('Read it again later from since %d.', $since),
                    method: 'GET', path: $this->egressLogPath($id, $since, $limit),
                );
            }
            foreach ($page->events as $e) {
                yield $e;
            }
            $since = $page->nextSince;
            if (!$page->more) {
                return $since;
            }
        }
    }

    private function egressLogPath(string $id, int $since, int $limit): string
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/egress/log';
        if ($since < 0 || $limit < 0) {
            throw new \InvalidArgumentException('redu: since and limit cannot be negative');
        }
        $q = [];
        if ($since > 0) {
            $q['since'] = $since;
        }
        if ($limit > 0) {
            $q['limit'] = $limit;
        }
        return $q === [] ? $path : $path . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    // -- audit log -----------------------------------------------------------------------------------------

    /**
     * GET /v1/sandboxes/{id}/audit once: the sandbox's own event log after $since (0, or a page's $nextSince), at most
     * $limit events (1 to 500; 0: redu's default, 200), oldest first. $kind: an event kind or a family of kinds
     * ("exec", "exec.request", "file", "file.write", "egress", "proc", "rule", "vm"), or a list of up to 10; null:
     * every kind.
     *
     * The log holds each command sent through the API, each file read or write through the API, the sandbox's
     * outbound connections, the programs started and ended inside it as it reports them, the rule decisions that
     * refuse something, and the machine's own life; never a command's env, its output or a file's content. Each
     * event is passed on as redu answered it (AuditEvent: the record, its text, its prev and h), so that AuditChain
     * can check the chain: read without $kind for that, since a page read with $kind leaves the other kinds out. Read
     * only while the sandbox exists.
     *
     * A read changes nothing: one that gets no answer, or 202 (the read still runs), is read again, and so is 429
     * too_many_log_reads (at most 2 reads of your account's logs run at once), after its Retry-After, up to three
     * times in all. 502 event_log_unreadable: the log cannot be read past this since.
     *
     * @param string|list<string>|null $kind
     */
    public function auditLog(string $id, int $since = 0, int $limit = 0, string|array|null $kind = null): AuditLogPage
    {
        $path = $this->auditLogPath($id, $since, $limit, $kind);
        $res = $this->read($path, 'the audit log', true);
        $page = $res->status === 200 ? AuditLogPage::parse($res->body) : null;
        return $page ?? throw Errors::unexpected($res, 'GET', $path, 'the audit log');
    }

    /**
     * Every event of the sandbox's audit log after $since, page after page (auditLog(), $limit and $kind each), as
     * a generator, as egressEvents() reads the connection log: on while redu says $more, to a page with $more false,
     * whose $nextSince it returns, and never looping (a page whose $nextSince does not move past its $since is thrown
     * as unexpected_answer before its events are handed on).
     *
     *     $chain = new AuditChain();
     *     $events = $client->sandboxes->auditEvents($id);
     *     foreach ($events as $e) {
     *         $chain->add($e);
     *     }
     *     $since = $events->getReturn(); // where to read on from later
     *
     * @param string|list<string>|null $kind
     *
     * @return \Generator<int, AuditEvent, mixed, int>
     */
    public function auditEvents(string $id, int $since = 0, int $limit = 0, string|array|null $kind = null): \Generator
    {
        // checked now, not at the first iteration
        $this->auditLogPath($id, $since, $limit, $kind);
        return $this->auditPages($id, $since, $limit, $kind);
    }

    /**
     * @param string|list<string>|null $kind
     *
     * @return \Generator<int, AuditEvent, mixed, int>
     */
    private function auditPages(string $id, int $since, int $limit, string|array|null $kind): \Generator
    {
        while (true) {
            $page = $this->auditLog($id, $since, $limit, $kind);
            if ($page->nextSince <= $since) {
                if ($page->events === [] && !$page->more) {
                    return $since;
                }
                throw new ReduException(
                    200, ReduException::UNEXPECTED_ANSWER,
                    sprintf('redu answered next_since %d to a read after %d: the log did not move on.', $page->nextSince, $since),
                    sprintf('Read it again later from since %d.', $since),
                    method: 'GET', path: $this->auditLogPath($id, $since, $limit, $kind),
                );
            }
            foreach ($page->events as $e) {
                yield $e;
            }
            $since = $page->nextSince;
            if (!$page->more) {
                return $since;
            }
        }
    }

    /** @param string|list<string>|null $kind */
    private function auditLogPath(string $id, int $since, int $limit, string|array|null $kind): string
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/audit';
        if ($since < 0 || $limit < 0) {
            throw new \InvalidArgumentException('redu: since and limit cannot be negative');
        }
        $q = [];
        if ($since > 0) {
            $q['since'] = $since;
        }
        if ($limit > 0) {
            $q['limit'] = $limit;
        }
        if (\is_array($kind)) {
            foreach ($kind as $k) {
                if (!\is_string($k)) {
                    throw new \InvalidArgumentException('redu: kind is a string, or a list of strings');
                }
            }
            $kind = $kind === [] ? null : implode(',', $kind);
        }
        if ($kind !== null) {
            $q['kind'] = $kind;
        }
        return $q === [] ? $path : $path . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    // -- exec ----------------------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/exec: one command, answered with its exit code and output once it has ended (at most
     * 30 s: start longer work with startCommand()).
     *
     * A command is not safe to run twice, so every call carries an Idempotency-Key (yours, or a new random one),
     * and the answers decide what happens next:
     *  - 202 (no result after about 40 s), a lost connection, a proxy's error page, or a 2xx whose body is not
     *    JSON: sent again with the SAME key, which never runs the command twice and answers from its first run;
     *  - 502 exec_outcome_unknown: sent once more with the same key; a second one is how the run ended (Ran::Unknown);
     *  - 502 exec_result_lost: thrown, Ran::Yes: check its effects before running it again;
     *  - 503 exec_not_started and 429 sandbox_busy: nothing ran, and the key keeps that answer for about a day,
     *    so the client tries once more under a NEW key when the key is its own, and otherwise throws (Ran::No);
     *  - 409 idempotency_key_reused, and any other refusal: thrown, Ran::No, or Ran::Unknown when an earlier
     *    request of this call may have started it.
     *
     * Every ReduException of exec() carries $ran and $idempotencyKey: whether running it again is safe, and under
     * which key it was tried. To repeat a command yourself after Ran::Unknown, call exec() again with the same
     * input and idempotencyKey: $e->idempotencyKey.
     *
     * @param string|list<string> $command a command line, run by /bin/sh -c (up to 16384 characters), or a
     *                                     program and its arguments, passed unchanged (1 to 64 items)
     * @param array<string, string>|null $env
     * @param string|null $stdin at most 64 KiB; null or "" sends none
     * @param int|null $timeoutMs 1000 to 30000, 30000 when left out
     * @param string|null $idempotencyKey null: a new random key per call. redu binds the key to the first command
     *                                    started with it in the account for about a day. With a key of your own,
     *                                    a failure that ran nothing (exec_not_started, sandbox_busy) is thrown to
     *                                    you, since that key keeps that answer for about a day.
     * @param int $maxAttempts how many requests one call may send in all, repeats after a lost answer included
     */
    public function exec(
        string $id,
        string|array $command,
        #[\SensitiveParameter] ?array $env = null,
        ?string $cwd = null,
        #[\SensitiveParameter] ?string $stdin = null,
        ?int $timeoutMs = null,
        ?string $idempotencyKey = null,
        int $maxAttempts = self::DEFAULT_EXEC_ATTEMPTS,
    ): ExecResult {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/exec';
        $body = self::commandBody($command, $env, $cwd, $stdin, $timeoutMs);
        $accept = static function (Response $res): ?array {
            if ($res->status !== 200) {
                return null;
            }
            $m = Json::object($res->body);
            if ($m === null || !\array_key_exists('exit_code', $m)) {
                return null;
            }
            return self::decode(static fn () => new ExecResult($m, '', 0)) === null ? null : $m;
        };
        [$key, $attempts, $m] = $this->keyed($path, $body, $idempotencyKey, $maxAttempts, 'exec', 'the command', $accept);
        return new ExecResult($m, $key, $attempts);
    }

    // -- public names --------------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/dns: a public https name for one port of a sandbox made with public (201 with its
     * id, domain, port and url, once it serves). The program must listen on 0.0.0.0:<port>. A 202 is waited on.
     * 409 sandbox_not_public for a sandbox made without public, 409 port_already_named for a port that has one or
     * is getting one.
     *
     * @param int $port 1 to 65535: the port in the sandbox the name forwards plain HTTP (and WebSockets) to
     * @param string|null $domain a domain you verified for your account; null: a name is generated under redu.cloud
     * @param string|null $idempotencyKey as create()'s
     */
    public function addPublicName(string $id, int $port, ?string $domain = null, ?string $idempotencyKey = null, ?float $waitTimeout = null): PublicName
    {
        $r = $this->startAddPublicName($id, $port, $domain, $idempotencyKey);
        if ($r instanceof PublicName) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->name ?? throw self::endedWithout($r, 201, "redu ended the public name's add without a name.");
    }

    /** POST /v1/sandboxes/{id}/dns without waiting: the name (201), or the 202's PendingRequest. */
    public function startAddPublicName(string $id, int $port, ?string $domain = null, ?string $idempotencyKey = null): PublicName|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/dns';
        $body = ['port' => $port];
        if ($domain !== null && $domain !== '') {
            $body['domain'] = $domain;
        }
        $res = $this->t->request('POST', $path, $body, self::keyHeader($idempotencyKey));
        return self::nameOf($res, 201) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, 'the public name');
    }

    /**
     * DELETE /v1/sandboxes/{id}/dns/{dns_id} ($dnsId is a PublicName's id): returns once the name no longer
     * serves. A 202 is waited on. It also works on a deleted sandbox that kept a name.
     */
    public function removePublicName(string $id, string $dnsId, ?float $waitTimeout = null): void
    {
        $p = $this->startRemovePublicName($id, $dnsId);
        if ($p !== null) {
            $this->waitForRequest($p->workflowId, $waitTimeout);
        }
    }

    /** DELETE /v1/sandboxes/{id}/dns/{dns_id} without waiting: null once the name is gone (204), or the 202's PendingRequest. */
    public function startRemovePublicName(string $id, string $dnsId): ?PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/dns/' . self::seg($dnsId, 'dnsId');
        return $this->noContent('DELETE', $path, 'the removal');
    }

    // -- terminal ------------------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/terminal: a root shell in the sandbox, of one of two kinds.
     *
     * Where the platform offers terminals over its websocket, any live sandbox gets one, private ones included: a
     * TerminalSession ($kind "websocket") with its $url and a one-time token(), good for 60 seconds and one session.
     * Connect with a websocket client of your own, offering subprotocols() (or with the token as a bearer token). When
     * redu answers 202 (a suspended sandbox is woken first), it keeps no token for later and says to open it again, so
     * the client does, after the poll interval, up to SESSION_OPEN_ATTEMPTS requests in all, then throws still_pending
     * (its $workflowId is not read at /requests: open it again in a moment).
     *
     * Elsewhere, a sandbox made with public gets the web terminal: a Terminal ($kind "web") with its url, username and
     * password() once it serves (201), a root shell in the browser at a public name of port 7681. When redu answers 202,
     * the request is waited on and the password from the 202 is kept in the Terminal returned. Opened again, the web
     * terminal restarts with a new password and keeps its url. 409 sandbox_not_public for a sandbox made without
     * public, 409 terminal_busy while its terminal is being opened or closed.
     *
     * If the web terminal's wait fails (wait_timeout), the password the 202 carried is lost with it, and the terminal may
     * still open with it: use startOpenTerminal() to keep the password across a long wait, or open it again. A lost
     * answer is never sent again by this client, and no Idempotency-Key is sent (redu never stores this route's answer).
     * Neither the password nor the token is ever put in an error by this client.
     *
     * @param int|null $cols 1 to 1000 (80 when left out); the web terminal ignores it
     * @param int|null $rows 1 to 1000 (24 when left out); the web terminal ignores it
     * @param int|null $idleTimeoutS 60 to 3600 seconds with no byte either way before a session closes
     */
    public function openTerminal(string $id, ?float $waitTimeout = null, ?int $cols = null, ?int $rows = null, ?int $idleTimeoutS = null): Terminal|TerminalSession
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/terminal';
        $body = self::terminalBody($cols, $rows, $idleTimeoutS);
        $last = null;
        for ($attempt = 1; $attempt <= self::SESSION_OPEN_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                $this->t->sleep($this->t->pollInterval);
            }
            $r = $this->openTerminalOnce($path, $body);
            if (!$r instanceof PendingRequest) {
                return $r;
            }
            if ($r->password() !== null) {
                // the web terminal: its password now, its url at the request's end
                $st = $this->waitForRequest($r->workflowId, $waitTimeout);
                if ($st->terminal === null) {
                    throw self::endedWithout($r, 200, "redu ended the terminal's open without a terminal.");
                }
                return new Terminal($st->terminal->__serialize(), $r);
            }
            // a terminal over the websocket that was not ready within redu's wait: its token is not kept, open it again
            $last = $r;
        }
        throw self::sessionStillPending($path, $last, 'terminal', 'Open the terminal again in a moment');
    }

    /**
     * POST /v1/sandboxes/{id}/terminal once, without waiting or opening again: the TerminalSession or the web Terminal
     * (201), or the 202's PendingRequest. The web terminal's 202 carries $kind "web", the username and the password()
     * (answered only there) while the url is read with getRequest() or waitForRequest(); a session's 202 carries no
     * token: open it again. The parameters are openTerminal()'s.
     */
    public function startOpenTerminal(string $id, ?int $cols = null, ?int $rows = null, ?int $idleTimeoutS = null): Terminal|TerminalSession|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/terminal';
        return $this->openTerminalOnce($path, self::terminalBody($cols, $rows, $idleTimeoutS));
    }

    /** @param array<string, int>|null $body */
    private function openTerminalOnce(string $path, ?array $body): Terminal|TerminalSession|PendingRequest
    {
        // No Idempotency-Key: redu never stores this route's answer. No body when no option is given.
        $res = $this->t->request('POST', $path, $body);
        if ($res->status === 201) {
            $s = self::sessionOf($res, false);
            if ($s instanceof TerminalSession) {
                return $s;
            }
            $t = self::terminalOf($res);
            if ($t !== null) {
                return $t;
            }
        }
        // Never Errors::unexpected(): this route's 201 and 202 carry the terminal's password or token.
        return self::pendingOf($res) ?? throw Errors::noSecret($res, 'POST', $path, "the terminal's open");
    }

    /** @return array<string, int>|null the options given, or null for no body */
    private static function terminalBody(?int $cols, ?int $rows, ?int $idleTimeoutS): ?array
    {
        $body = array_filter(['cols' => $cols, 'rows' => $rows, 'idle_timeout_s' => $idleTimeoutS], static fn (?int $v): bool => $v !== null);
        return $body === [] ? null : $body;
    }

    /**
     * DELETE /v1/sandboxes/{id}/terminal: the web terminal stopped and its public name removed, answered with what
     * the stop found ($terminal is TerminalClosed::STOPPED, NONE or NOT_STOPPED), and the terminals opened through
     * the platform's websocket ended where the platform can ($platformTerminals is TerminalClosed::PLATFORM_ENDED or
     * PLATFORM_NOT_CLOSED). A 202 is waited on. A sandbox with no terminal is closed all the same.
     */
    public function closeTerminal(string $id, ?float $waitTimeout = null): TerminalClosed
    {
        $r = $this->startCloseTerminal($id);
        if ($r instanceof TerminalClosed) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->terminalClosed ?? throw self::endedWithout($r, 200, "redu ended the terminal's close without saying what it found.");
    }

    /** DELETE /v1/sandboxes/{id}/terminal without waiting: what the close found (200), or the 202's PendingRequest. */
    public function startCloseTerminal(string $id): TerminalClosed|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/terminal';
        $res = $this->t->request('DELETE', $path);
        if ($res->status === 200) {
            $c = self::closedOf($res);
            if ($c !== null) {
                return $c;
            }
        }
        return self::pendingOf($res) ?? throw Errors::noSecret($res, 'DELETE', $path, "the terminal's close");
    }

    // -- lifetime and state --------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/extend: the sandbox then lives $timeoutS seconds from now (60 up to
     * limits()->maxLifetimeS), never less than it already would, and at most the account's longest life after its
     * create, while it has one ($capped says that cut the ask). Returns the sandbox with its new $expiresAt,
     * $previousExpiresAt and $extended (false when it already lived longer). A 202 is waited on; startExtend() does not
     * wait.
     *
     * $timeoutS 0 takes its end away, where limits()->noEnd is true, for a sandbox with no volumes: its $expiresAt and
     * $maxExpiresAt are then null (no end), and an extend of a sandbox with no end changes nothing. 403 no_end_needs_card
     * (no card), 503 no_end_unavailable (it keeps the end it had), and a 400 validation_error on timeout_s that says why
     * otherwise. The account's free sandbox never has no end (403 free_sandbox_options) and lives at most 30 days after
     * its create (limits()->freeSandbox->maxLifetimeS; a 400 validation_error on timeout_s past that). Sent as given:
     * redu decides the rest.
     *
     * Safe to call again, so it works as a keep-alive: send no $idempotencyKey then (redu replays the first
     * answer to a repeated key for 24 hours, so an extend repeated under one key extends nothing). It is not
     * sent again by the client on a lost answer: call it again. 409 sandbox_deleting; 402 max_spend_reached or
     * spend_cap_reached; 404 sandbox_not_found once it has ended.
     */
    public function extend(string $id, int $timeoutS, ?string $idempotencyKey = null, ?float $waitTimeout = null): ExtendedSandbox
    {
        $r = $this->startExtend($id, $timeoutS, $idempotencyKey);
        if ($r instanceof ExtendedSandbox) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->extended ?? throw self::endedWithout($r, 200, 'redu ended the extend without the sandbox.');
    }

    /** POST /v1/sandboxes/{id}/extend without waiting: the extended sandbox (200), or the 202's PendingRequest. */
    public function startExtend(string $id, int $timeoutS, ?string $idempotencyKey = null): ExtendedSandbox|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/extend';
        $res = $this->t->request('POST', $path, ['timeout_s' => $timeoutS], self::keyHeader($idempotencyKey));
        if ($res->status === 200) {
            $x = self::extendedOf($res);
            if ($x !== null) {
                return $x;
            }
        }
        return self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, 'the extend');
    }

    /**
     * POST /v1/sandboxes/{id}/pause: its CPUs stop and it keeps its memory. While paused it runs no commands (409
     * sandbox_not_running) and its public names do not answer; it is billed for its memory as while it runs,
     * never for CPU, and is still deleted at its expiresAt. $already is true when it was paused. 409
     * sandbox_suspended (a suspended sandbox cannot be paused), 409 sandbox_state_busy while another pause,
     * suspend or resume of it runs. A 202 is waited on.
     *
     * No Idempotency-Key is ever sent with a state change: redu keys its replay cache on the credential and the
     * key whatever the route, so a reused key would replay a pause's answer for a resume. A lost answer is not
     * sent again by the client: calling again is safe.
     */
    public function pause(string $id, ?float $waitTimeout = null): SandboxState
    {
        return $this->changeState($id, 'pause', $waitTimeout);
    }

    /**
     * POST /v1/sandboxes/{id}/resume: a paused or suspended sandbox runs again as it was ($from "disk" after a
     * suspend), billed for its memory again and for CPU while busy. $already is true when it was running. 409
     * sandbox_resume_unavailable: no room right now, it stays suspended with its memory and files (try again in
     * a few minutes). Needs an account that can pay, as a create does (402 otherwise).
     */
    public function resume(string $id, ?float $waitTimeout = null): SandboxState
    {
        return $this->changeState($id, 'resume', $waitTimeout);
    }

    /**
     * POST /v1/sandboxes/{id}/suspend: its memory and disk are saved and its memory freed, so it is not billed for
     * memory while suspended. Its programs stop until resume(), or its next command (which resumes it first). It
     * still counts against the account's limits and is still deleted at its expiresAt. 409
     * sandbox_cannot_suspend while a command or file transfer runs in it, or a moment after its create (try
     * again in a minute, or pause it).
     */
    public function suspend(string $id, ?float $waitTimeout = null): SandboxState
    {
        return $this->changeState($id, 'suspend', $waitTimeout);
    }

    /**
     * POST /v1/sandboxes/{id}/pause without waiting: the state (200), or the 202's PendingRequest (its workflowId
     * is "sandbox-state-<id>", one per sandbox).
     */
    public function startPause(string $id): SandboxState|PendingRequest
    {
        return $this->startState($id, 'pause');
    }

    /** POST /v1/sandboxes/{id}/resume without waiting: see startPause(). */
    public function startResume(string $id): SandboxState|PendingRequest
    {
        return $this->startState($id, 'resume');
    }

    /** POST /v1/sandboxes/{id}/suspend without waiting: see startPause(). */
    public function startSuspend(string $id): SandboxState|PendingRequest
    {
        return $this->startState($id, 'suspend');
    }

    private function changeState(string $id, string $action, ?float $waitTimeout): SandboxState
    {
        $r = $this->startState($id, $action);
        if ($r instanceof SandboxState) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->state ?? throw self::endedWithout($r, 200, "redu ended the $action without the sandbox's state.");
    }

    // -- resize --------------------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/resize: a running sandbox's vCPUs and memory, changed live (nothing restarts; its files
     * and programs stay). Returns the sandbox at its new size, with its size before and after and its price at that
     * size, which it is billed at from then on. A 202 is waited on through GET /v1/sandboxes/requests/sandbox-resize-
     * <id>; startResize() does not wait.
     *
     * The size is a target, not a step, so asking again for the same size is safe. 409 resize_not_available
     * (ReduException::RESIZE_NOT_AVAILABLE): its template cannot be resized, and nothing changed: create a sandbox at
     * the size you need. 400 resize_out_of_range; 409 resize_refused (try again in a minute), resize_busy (another
     * resize of it runs: $workflowId is that resize's), sandbox_not_running (resume it first), quota_exceeded; 429
     * resize_limit_reached; 502 resize_failed (nothing changed), resize_incomplete and resize_outcome_unknown (get()
     * shows the size it has, which is what it is billed at).
     *
     * @param int|null $vcpus 1 to 4
     * @param int|null $memoryMb 1024 to 8192, within the range its template allows (memory moves in 2 MB steps, and a
     *                           shrink stops at what the sandbox can free). Give $vcpus, $memoryMb or both.
     */
    public function resize(string $id, ?int $vcpus = null, ?int $memoryMb = null, ?float $waitTimeout = null): ResizedSandbox
    {
        $r = $this->startResize($id, $vcpus, $memoryMb);
        if ($r instanceof ResizedSandbox) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->resized ?? throw self::endedWithout($r, 200, 'redu ended the resize without the sandbox.');
    }

    /** POST /v1/sandboxes/{id}/resize without waiting: the sandbox at its new size (200), or the 202's PendingRequest. */
    public function startResize(string $id, ?int $vcpus = null, ?int $memoryMb = null): ResizedSandbox|PendingRequest
    {
        if ($vcpus === null && $memoryMb === null) {
            throw new \InvalidArgumentException('redu: resize needs vcpus, memoryMb or both');
        }
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/resize';
        $body = array_filter(['vcpus' => $vcpus, 'memory_mb' => $memoryMb], static fn (?int $v): bool => $v !== null);
        try {
            $res = $this->t->request('POST', $path, $body);
        } catch (ReduException $e) {
            // one resize at a time per sandbox, under one workflow id
            if ($e->errorCode === ReduException::RESIZE_BUSY) {
                throw $e->with(['workflowId' => 'sandbox-resize-' . $id]);
            }
            throw $e;
        }
        return self::resizedOf($res) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, 'the resize');
    }

    // -- egress rules --------------------------------------------------------------------------------------

    /**
     * PUT /v1/sandboxes/{id}/egress: a running or paused sandbox's egress rules replaced, live (nothing restarts; the
     * open connections the new rules refuse are closed). $egress is what a create takes, with the same rules and
     * limits; EgressPolicy::allowAll() removes every rule. Returns the rules now (every read shows them from then on)
     * and how many connections they closed. A 202 is waited on through GET /v1/sandboxes/requests/sandbox-egress-rules-
     * <id>; startChangeEgress() does not wait. Sending the same rules again is safe: the same rules twice are one
     * change. The client never sends a change twice by itself.
     *
     * 409 egress_change_unavailable (ReduException::EGRESS_CHANGE_UNAVAILABLE): this platform cannot change a running
     * sandbox's rules yet, and nothing changed: it keeps the rules it was created with, so create a sandbox with the
     * rules you need. 409 egress_change_busy (another change of its rules runs: $workflowId is that change's),
     * egress_change_unsupported (it started before its rules could be changed while it runs), egress_not_filtered,
     * sandbox_suspended (resume it first), sandbox_changing (a resize, a suspend or a resume of it runs: try again in a
     * moment), sandbox_ending, sandbox_not_running; 400 egress_rules_refused; 502 egress_change_outcome_unknown (it may
     * have been made: send the same rules again; until then get() shows the rules last confirmed).
     */
    public function changeEgress(string $id, EgressPolicy $egress, ?float $waitTimeout = null): EgressChange
    {
        $r = $this->startChangeEgress($id, $egress);
        if ($r instanceof EgressChange) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->egress ?? throw self::endedWithout($r, 200, 'redu ended the change of egress rules without the rules.');
    }

    /** PUT /v1/sandboxes/{id}/egress without waiting: the rules now (200), or the 202's PendingRequest. */
    public function startChangeEgress(string $id, EgressPolicy $egress): EgressChange|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/egress';
        try {
            $res = $this->t->request('PUT', $path, $egress->toArray());
        } catch (ReduException $e) {
            // one change of a sandbox's rules at a time, under one workflow id
            if ($e->errorCode === ReduException::EGRESS_CHANGE_BUSY) {
                throw $e->with(['workflowId' => 'sandbox-egress-rules-' . $id]);
            }
            throw $e;
        }
        return self::egressChangeOf($res) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'PUT', $path, 'the change of egress rules');
    }

    private function startState(string $id, string $action): SandboxState|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/' . $action;
        // No body: the route takes none.
        $res = $this->t->request('POST', $path);
        if ($res->status === 200) {
            $s = self::stateOf($res);
            if ($s !== null) {
                return $s;
            }
        }
        return self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, "the $action");
    }

    // -- files ---------------------------------------------------------------------------------------------

    /**
     * GET /v1/sandboxes/{id}/files?path=: a whole file of at most 8 MiB, as bytes. A longer one is 413
     * file_too_large (its message says the size): read it with readLargeFile(), readFileRanges() or
     * readFileRange(). 404 file_not_found when the sandbox has no such file. Not sent again on a lost answer.
     *
     * @param string $path an absolute path in the sandbox, at most 4096 characters
     */
    public function readFile(string $id, string $path): string
    {
        $route = $this->fileRoute($id, $path);
        $res = $this->t->send('GET', $route, null, null, true);
        if ($res->status === 200 || $res->status === 206) {
            return $res->body;
        }
        throw self::fileReadUnexpected($res, $route);
    }

    /**
     * GET /v1/sandboxes/{id}/files?path= with a Range: $length bytes from $offset (to the end when $length is 0),
     * at most 8 MiB per answer: a longer range is answered with its first 8 MiB, so read $next to see where the
     * part ended. 416 range_not_satisfiable when $offset is at or past the end of the file.
     */
    public function readFileRange(string $id, string $path, int $offset, int $length = 0): FileRange
    {
        $route = $this->fileRoute($id, $path);
        if ($offset < 0 || $length < 0) {
            throw new \InvalidArgumentException('redu: offset and length cannot be negative');
        }
        $range = 'bytes=' . $offset . '-' . ($length > 0 ? (string) ($offset + $length - 1) : '');
        $res = $this->t->send('GET', $route, null, null, true, ['Range' => $range]);
        if ($res->status === 200) {
            $n = \strlen($res->body);
            return new FileRange($res->body, 0, $n, $n);
        }
        if ($res->status === 206) {
            $first = $offset;
            $size = -1;
            if (preg_match('/^bytes\s+(\d+)-(\d+)\/(\d+|\*)$/i', trim((string) $res->header('Content-Range')), $m) === 1) {
                $first = (int) $m[1];
                if ($m[3] !== '*') {
                    $size = (int) $m[3];
                }
            }
            return new FileRange($res->body, $first, $first + \strlen($res->body), $size);
        }
        throw self::fileReadUnexpected($res, $route);
    }

    /**
     * A file of any size, read part by part (at most $chunkBytes, 8 MiB, per request) from $offset: each part is
     * yielded as it comes, so a large file never has to be held whole. It ends at the end of the file (its size,
     * an empty part, or a 416 past the end). An empty file yields nothing.
     *
     *     foreach ($client->sandboxes->readFileRanges($id, '/var/log/big.log') as $part) { ... }
     *
     * @param int $chunkBytes 0, or more than FILE_READ_MAX_BYTES: FILE_READ_MAX_BYTES
     *
     * @return \Generator<int, FileRange, mixed, void>
     */
    public function readFileRanges(string $id, string $path, int $offset = 0, int $chunkBytes = 0): \Generator
    {
        $this->fileRoute($id, $path);
        if ($offset < 0 || $chunkBytes < 0) {
            throw new \InvalidArgumentException('redu: offset and chunkBytes cannot be negative');
        }
        if ($chunkBytes === 0 || $chunkBytes > self::FILE_READ_MAX_BYTES) {
            $chunkBytes = self::FILE_READ_MAX_BYTES;
        }
        return $this->ranges($id, $path, $offset, $chunkBytes);
    }

    /** @return \Generator<int, FileRange, mixed, void> */
    private function ranges(string $id, string $path, int $offset, int $chunkBytes): \Generator
    {
        while (true) {
            try {
                $part = $this->readFileRange($id, $path, $offset, $chunkBytes);
            } catch (ReduException $e) {
                // The range starts at or after the end of the file: it has been read to its end.
                if ($e->status === 416) {
                    return;
                }
                throw $e;
            }
            if ($part->data === '') {
                return;
            }
            yield $part;
            if ($part->next <= $offset || ($part->size >= 0 && $part->next >= $part->size)) {
                return;
            }
            $offset = $part->next;
        }
    }

    /**
     * A file of any size read in ranges (readFileRanges()) and handed to $sink part by part: a stream resource
     * (written with fwrite) or a callable that takes each part's bytes. Returns how many bytes it handed over.
     *
     * @param resource|callable(string): mixed $sink
     */
    public function readLargeFile(string $id, string $path, mixed $sink, int $offset = 0, int $chunkBytes = 0): int
    {
        if (!\is_resource($sink) && !\is_callable($sink)) {
            throw new \InvalidArgumentException('redu: the sink is a stream resource or a callable');
        }
        $n = 0;
        foreach ($this->readFileRanges($id, $path, $offset, $chunkBytes) as $part) {
            if (\is_resource($sink)) {
                $left = $part->data;
                while ($left !== '') {
                    $k = fwrite($sink, $left);
                    if ($k === false || $k === 0) {
                        throw new \RuntimeException('redu: the sink refused the file\'s bytes');
                    }
                    $n += $k;
                    $left = (string) substr($left, $k);
                }
            } else {
                $sink($part->data);
                $n += \strlen($part->data);
            }
        }
        return $n;
    }

    /**
     * PUT /v1/sandboxes/{id}/files?path=: $data written to $path, replacing a file that is there and creating
     * missing parent folders. At most FILE_WRITE_MAX_BYTES (12517376): a larger file is refused before anything
     * is sent. Not sent again by the client on a lost answer (writing the same bytes again is safe).
     *
     * @param string|null $mode its permission bits, 3 or 4 octal digits ("644", "0755"); null: the sandbox's own
     */
    public function writeFile(string $id, string $path, string $data, ?string $mode = null): WrittenFile
    {
        $route = $this->fileRoute($id, $path);
        if (\strlen($data) > self::FILE_WRITE_MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('redu: a file written to a sandbox is at most %d bytes; this one is %d', self::FILE_WRITE_MAX_BYTES, \strlen($data)));
        }
        if ($mode !== null && $mode !== '') {
            if (preg_match('/^[0-7]{3,4}$/D', $mode) !== 1) {
                throw new \InvalidArgumentException('redu: mode must be 3 or 4 octal digits, such as "644" or "0755"');
            }
            $route .= '&mode=' . $mode;
        }
        $res = $this->t->send('PUT', $route, $data, 'application/octet-stream', false);
        if ($res->status === 200) {
            $m = Json::object($res->body);
            if ($m !== null && isset($m['bytes'])) {
                $w = self::decode(static fn () => new WrittenFile($m));
                if ($w !== null) {
                    return $w;
                }
            }
        }
        throw Errors::unexpected($res, 'PUT', $route, "the file's write");
    }

    // -- background commands -------------------------------------------------------------------------------

    /**
     * POST /v1/sandboxes/{id}/commands: a command started in the background (at most an hour, $timeoutMs),
     * returned at once with its state. Read its output with getCommand(), followCommand() or waitForCommand();
     * end it with stopCommand(). At most 16 run at once per sandbox (429 sandbox_busy).
     *
     * It is sent within 30 s of its request or never, as with exec(), and follows exec()'s rules for a lost
     * answer and its Idempotency-Key: the same key never starts it twice. Every ReduException carries $ran and
     * $idempotencyKey.
     *
     * @param string|list<string> $command a command line (run by /bin/sh -c), or a program and its arguments
     * @param array<string, string>|null $env
     * @param string|null $stdin sent to its standard input, at most 64 KiB; null or "" sends none
     * @param int|null $timeoutMs stops it after this long: at most 3600000 (an hour), the default
     */
    public function startCommand(
        string $id,
        string|array $command,
        #[\SensitiveParameter] ?array $env = null,
        ?string $cwd = null,
        #[\SensitiveParameter] ?string $stdin = null,
        ?int $timeoutMs = null,
        ?string $idempotencyKey = null,
        int $maxAttempts = self::DEFAULT_EXEC_ATTEMPTS,
    ): StartedCommand {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/commands';
        $body = self::commandBody($command, $env, $cwd, $stdin, $timeoutMs);
        $accept = static function (Response $res): ?array {
            if ($res->status < 200 || $res->status >= 300) {
                return null;
            }
            $c = self::commandField($res);
            return $c === null ? null : $c[1];
        };
        [$key, $attempts, $m] = $this->keyed($path, $body, $idempotencyKey, $maxAttempts, 'startCommand', "the command's start", $accept);
        return new StartedCommand($m, $key, $attempts);
    }

    /**
     * GET /v1/sandboxes/{id}/commands: the running background commands and the last 32 that ended.
     *
     * @return list<Command>
     */
    public function listCommands(string $id): array
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/commands';
        $res = $this->read($path, 'the commands');
        $m = Json::object($res->body);
        $list = $res->status === 200 && $m !== null ? ($m['commands'] ?? null) : null;
        $out = \is_array($list) && array_is_list($list)
            ? self::decode(static fn () => array_map(static fn ($c) => new Command(self::obj($c)), $list))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the commands');
    }

    /**
     * GET /v1/sandboxes/{id}/commands/{command_id}: the command and its output past the offsets. With $waitMs
     * (up to 20000) redu waits for output past the offsets, or the command's end. Ask again from $stdoutNext and
     * $stderrNext. 404 command_not_found once it is forgotten (the last 32 ended ones are kept). A read that gets
     * no answer, or is refused 429 sandbox_busy, is read again, up to three times in all (a read changes nothing).
     */
    public function getCommand(string $id, string $commandId, int $stdoutOffset = 0, int $stderrOffset = 0, int $waitMs = 0): CommandOutput
    {
        $base = $this->commandPath($id, $commandId);
        if ($stdoutOffset < 0 || $stderrOffset < 0 || $waitMs < 0) {
            throw new \InvalidArgumentException('redu: offsets and waitMs cannot be negative');
        }
        $q = [];
        if ($stdoutOffset > 0) {
            $q['stdout_offset'] = $stdoutOffset;
        }
        if ($stderrOffset > 0) {
            $q['stderr_offset'] = $stderrOffset;
        }
        if ($waitMs > 0) {
            $q['wait_ms'] = $waitMs;
        }
        $path = $q === [] ? $base : $base . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $res = $this->read($path, 'the command');
        if ($res->status === 200 && self::commandField($res) !== null) {
            $m = Json::object($res->body) ?? [];
            $out = self::decode(static fn () => new CommandOutput($m));
            if ($out !== null) {
                return $out;
            }
        }
        throw Errors::unexpected($res, 'GET', $path, 'the command');
    }

    /**
     * DELETE /v1/sandboxes/{id}/commands/{command_id}: $signal sent to the command and what it started, answered
     * with its state. Its end then shows in getCommand(). A command that has ended is answered as it is.
     *
     * @param string $signal one of SIGNALS
     */
    public function stopCommand(string $id, string $commandId, string $signal = 'TERM'): Command
    {
        $base = $this->commandPath($id, $commandId);
        if (!\in_array($signal, self::SIGNALS, true)) {
            throw new \InvalidArgumentException(sprintf('redu: signal must be one of %s, got "%s"', implode(', ', self::SIGNALS), $signal));
        }
        $path = $base . '?signal=' . $signal;
        $res = $this->t->request('DELETE', $path);
        if ($res->status >= 200 && $res->status < 300) {
            $c = self::commandField($res);
            if ($c !== null) {
                return $c[0];
            }
        }
        throw Errors::unexpected($res, 'DELETE', $path, "the command's stop");
    }

    /**
     * A background command's output as it comes: getCommand() again and again from where the last answer ended,
     * each waiting up to $waitMs for more, until the command has ended and all its output is read. Each answer
     * that carries output, and the last one, is handed to $onOutput; an exception it throws stops the follow.
     * Returns the command as it ended. $timeout (seconds) stops following with wait_timeout (its $details hold
     * the offsets to follow on from) while the command runs on; no read waits longer than the time left of it.
     *
     * @param callable(CommandOutput): mixed $onOutput
     * @param int $waitMs 1 to 20000: how long each read waits for output; 0 or more than 20000: 20000
     * @param float|null $timeout null: until the command ends
     */
    public function followCommand(
        string $id,
        string $commandId,
        callable $onOutput,
        int $stdoutOffset = 0,
        int $stderrOffset = 0,
        int $waitMs = self::COMMAND_WAIT_MAX_MS,
        ?float $timeout = null,
    ): Command {
        $this->commandPath($id, $commandId);
        if ($stdoutOffset < 0 || $stderrOffset < 0 || $waitMs < 0 || ($timeout !== null && $timeout < 0)) {
            throw new \InvalidArgumentException('redu: the follow\'s offsets, waitMs and timeout cannot be negative');
        }
        if ($waitMs === 0 || $waitMs > self::COMMAND_WAIT_MAX_MS) {
            $waitMs = self::COMMAND_WAIT_MAX_MS;
        }
        $timed = $timeout !== null && $timeout > 0;
        // In whole nanoseconds of the monotonic clock, so the time left is never rounded up past the timeout.
        $deadline = $timed ? hrtime(true) + (int) round($timeout * 1e9) : 0;
        $so = $stdoutOffset;
        $se = $stderrOffset;
        while (true) {
            // Never wait past the follow's own end: a read waits at most the time that is left of it.
            $wait = $waitMs;
            if ($timed) {
                $left = $deadline - hrtime(true);
                if ($left <= 0) {
                    $wait = 0;
                } else {
                    $ms = intdiv($left + 999_999, 1_000_000);
                    if ($ms < $wait) {
                        $wait = $ms;
                    }
                }
            }
            $out = $this->getCommand($id, $commandId, $so, $se, $wait);
            $running = $out->command->status === Command::RUNNING;
            $ready = $out->stdoutMore || $out->stderrMore;
            if ($out->stdout !== '' || $out->stderr !== '' || $out->stdoutLost > 0 || $out->stderrLost > 0 || !$running) {
                $onOutput($out);
            }
            if ($out->stdoutNext > $so) {
                $so = $out->stdoutNext;
            }
            if ($out->stderrNext > $se) {
                $se = $out->stderrNext;
            }
            if (!$running && !$ready) {
                return $out->command;
            }
            if (!$ready && $timed && hrtime(true) >= $deadline) {
                throw new ReduException(
                    200, ReduException::WAIT_TIMEOUT,
                    sprintf('The command was still running after %s s of following it.', self::seconds((float) $timeout)),
                    sprintf('It runs on. Follow it again from stdoutOffset %d and stderrOffset %d, or stop it with stopCommand().', $so, $se),
                    ['stdout_offset' => $so, 'stderr_offset' => $se],
                    method: 'GET', path: $this->commandPath($id, $commandId),
                );
            }
        }
    }

    /**
     * Follows a command (followCommand()) to its end, with its output joined. The sandbox keeps the last 1 MiB of
     * each stream, so output written faster than it is read can be lost: $stdoutLost and $stderrLost count it.
     */
    public function waitForCommand(string $id, string $commandId, int $stdoutOffset = 0, int $stderrOffset = 0, int $waitMs = self::COMMAND_WAIT_MAX_MS, ?float $timeout = null): CommandEnd
    {
        $stdout = '';
        $stderr = '';
        $stdoutLost = 0;
        $stderrLost = 0;
        $c = $this->followCommand($id, $commandId, static function (CommandOutput $o) use (&$stdout, &$stderr, &$stdoutLost, &$stderrLost): void {
            $stdout .= $o->stdout;
            $stderr .= $o->stderr;
            $stdoutLost += $o->stdoutLost;
            $stderrLost += $o->stderrLost;
        }, $stdoutOffset, $stderrOffset, $waitMs, $timeout);
        return new CommandEnd($c, $stdout, $stderr, $stdoutLost, $stderrLost);
    }

    // -- lifecycle: idle pause, lifetime and spend cap in one place -----------------------------------------

    /**
     * GET /v1/sandboxes/{id}/lifecycle: what puts the sandbox to sleep and what ends it, in one place: its idle pause
     * ($idlePauseS, and whether it can be changed now), its end ($expiresAt, $maxExpiresAt), and its spend against its
     * cap ($spend, $maxSpend, and the API key's monthly cap). A read: a 202 or a lost answer is read again, up to three
     * times in all. 404 sandbox_not_found.
     */
    public function getLifecycle(string $id): SandboxLifecycle
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/lifecycle';
        $res = $this->read($path, "the sandbox's lifecycle");
        $m = $res->status === 200 ? self::lifecycleObject($res) : null;
        $out = $m === null ? null : self::decode(static fn () => new SandboxLifecycle($m));
        return $out ?? throw Errors::unexpected($res, 'GET', $path, "the sandbox's lifecycle");
    }

    /**
     * PUT /v1/sandboxes/{id}/lifecycle: what ends the sandbox, changed in one place, each part by its own rule; a part
     * left out (null) stays as it is. Returns the lifecycle after the change, with $changed: what it did. A 202 is waited
     * on through GET /v1/sandboxes/requests/sandbox-lifecycle-<id>; startSetLifecycle() does not wait.
     *
     * Sending the same change again is safe; the client never sends it twice by itself, and never with an
     * Idempotency-Key. One change of a sandbox's lifecycle runs at a time: 409 lifecycle_busy ($workflowId is the one
     * under way). 409 max_spend_below_spend, idle_pause_not_changeable, idle_pause_change_unsupported, sandbox_deleting;
     * 402 max_spend_reached, spend_cap_reached; 502 idle_pause_outcome_unknown (send the same change again); 503
     * usage_not_current. A change that failed after its idle pause or its cap was applied says so in the exception's
     * $details['applied']. The free sandbox costs nothing, so a maxSpend for it is refused (403 free_sandbox_options).
     *
     * @param int|null $timeoutS it then lives this many seconds from now (60 up to limits()->maxLifetimeS), as extend()
     *                           does: never less than it already would, and at most the account's longest life after it
     *                           was created, while it has one. Never 0: extend($id, 0) takes a sandbox's end away. A
     *                           sandbox with no end keeps it.
     * @param float|null $maxSpend a new spend cap in GBP (0.10 to 1000), above what it has cost so far
     * @param int|null $idlePauseS a new idle pause, 0 to 86400 seconds; 0 never pauses it, and wakes a sandbox that is
     *                             asleep for idleness
     * @param bool $removeMaxSpend true removes its spend cap (sends max_spend null); not with $maxSpend
     */
    public function setLifecycle(
        string $id,
        ?int $timeoutS = null,
        ?float $maxSpend = null,
        ?int $idlePauseS = null,
        bool $removeMaxSpend = false,
        ?float $waitTimeout = null,
    ): LifecycleChanged {
        $r = $this->startSetLifecycle($id, $timeoutS, $maxSpend, $idlePauseS, $removeMaxSpend);
        if ($r instanceof LifecycleChanged) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->lifecycle ?? throw self::endedWithout($r, 200, 'redu ended the lifecycle change without the lifecycle.');
    }

    /**
     * PUT /v1/sandboxes/{id}/lifecycle without waiting: the lifecycle after the change (200), or the 202's
     * PendingRequest (its $workflowId is "sandbox-lifecycle-<id>", one per sandbox). The parameters are setLifecycle()'s.
     */
    public function startSetLifecycle(string $id, ?int $timeoutS = null, ?float $maxSpend = null, ?int $idlePauseS = null, bool $removeMaxSpend = false): LifecycleChanged|PendingRequest
    {
        if ($removeMaxSpend && $maxSpend !== null) {
            throw new \InvalidArgumentException('redu: give maxSpend (a new cap) or removeMaxSpend (no cap), not both');
        }
        // a lifecycle change's body is strict: only the parts given, and at least one
        $body = [];
        if ($timeoutS !== null) {
            $body['timeout_s'] = $timeoutS;
        }
        if ($maxSpend !== null || $removeMaxSpend) {
            $body['max_spend'] = $maxSpend;
        }
        if ($idlePauseS !== null) {
            $body['idle_pause_s'] = $idlePauseS;
        }
        if ($body === []) {
            throw new \InvalidArgumentException('redu: setLifecycle needs timeoutS, maxSpend, removeMaxSpend or idlePauseS');
        }
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/lifecycle';
        // one change of a sandbox's lifecycle at a time, under one workflow id
        $res = $this->busyNamed('PUT', $path, $body, ReduException::LIFECYCLE_BUSY, 'sandbox-lifecycle-' . $id);
        return self::lifecycleChangedOf($res) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'PUT', $path, 'the lifecycle change');
    }

    // -- the account's limits and its ended sandboxes ------------------------------------------------------

    /**
     * GET /v1/sandboxes/limits: the account's sandbox limits (sandboxes, vCPUs, memory, disk, snapshots), what counts
     * against them now and what is left; with an API that has them, how long its sandboxes may live ($maxLifetimeS, and
     * $noEnd: whether timeout_s 0 may be asked) and its free sandbox's hours ($freeSandbox). A read: a 202 or a lost
     * answer is read again, up to three times in all.
     */
    public function limits(): SandboxLimits
    {
        $path = '/v1/sandboxes/limits';
        $res = $this->read($path, 'the sandbox limits');
        $m = Json::object($res->body);
        $out = $res->status === 200 && $m !== null && Json::isObject($m['limits'] ?? null) && Json::isObject($m['used'] ?? null)
            ? self::decode(static fn () => new SandboxLimits($m))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the sandbox limits');
    }

    /**
     * GET /v1/sandboxes?state=ended: one page of the sandboxes that ended in the last 7 days, newest end first, from
     * redu's own record: each with when and why it ended and what it cost. Read the next page with
     * listEnded(cursor: $page->nextCursor) while it is not null. A read: a 202 or a lost answer is read again.
     *
     * @param int $limit 1 to ENDED_PAGE_MAX_LIMIT (100) a page; 0: redu's default, 50. redu refuses more (400).
     * @param string|null $cursor the last page's $nextCursor; null: the first page
     */
    public function listEnded(int $limit = 0, ?string $cursor = null): EndedSandboxPage
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('redu: limit cannot be negative');
        }
        if ($cursor === '') {
            throw new \InvalidArgumentException('redu: cursor is the nextCursor of the last page');
        }
        $q = ['state' => 'ended'];
        if ($limit > 0) {
            $q['limit'] = $limit;
        }
        if ($cursor !== null) {
            $q['cursor'] = $cursor;
        }
        $path = '/v1/sandboxes?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $res = $this->read($path, 'the ended sandboxes');
        $m = Json::object($res->body);
        $list = $res->status === 200 && $m !== null ? ($m['sandboxes'] ?? null) : null;
        $next = $m['next_cursor'] ?? null;
        $out = \is_array($list) && array_is_list($list) && ($next === null || \is_string($next))
            ? self::decode(static fn () => new EndedSandboxPage(
                array_map(static fn ($e) => new EndedSandbox(self::obj($e)), $list),
                $next === '' ? null : $next,
            ))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the ended sandboxes');
    }

    /** GET /v1/sandboxes/{id}?state=ended: one sandbox that ended in the last 7 days. 404 sandbox_not_found otherwise, a live one too. */
    public function getEnded(string $id): EndedSandbox
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '?state=ended';
        $res = $this->read($path, 'the ended sandbox');
        $m = Json::object($res->body);
        $out = $res->status === 200 && $m !== null && Json::hasString($m, 'id') ? self::decode(static fn () => new EndedSandbox($m)) : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the ended sandbox');
    }

    // -- templates built from container images -------------------------------------------------------------

    /**
     * POST /v1/sandboxes/templates/builds: a private template of your account built from a container image. Returns the
     * build once redu has accepted it (TemplateBuild::QUEUED); it then goes on by itself (pulling, unpacking, building,
     * uploading, registering) to DONE, with its $templateId, or FAILED, with its $error: getTemplateBuild() reads it with
     * its log. A 202 is waited on through GET /v1/sandboxes/requests/sandbox-template-build-<uuid>; startBuildTemplate()
     * does not wait. Once it is done, create(template: $build->templateId) makes sandboxes from it.
     *
     * A built template is billed as stored data, as a snapshot is, from when its build is done until deleteTemplate()
     * deletes it; the build itself costs nothing. One build runs at a time per account (409 template_build_in_progress),
     * so a repeat never starts two, and no Idempotency-Key is sent; the client never repeats it by itself. 409
     * template_name_taken, template_limit_reached, template_builds_unavailable; 429 template_build_rate_limited (never
     * sent again: try again later); 400 template_build_refused; 402 spend_cap_reached.
     *
     * @param string $name 1 to 100 letters, digits, '.', '_' and '-', starting with a letter or a digit
     * @param string $image [registry/]repository[:tag][@sha256:digest], Docker Hub when no registry is named, such as
     *                      python:3.12 or ghcr.io/owner/app:1.0. Never credentials in it: they go in $registryAuth.
     * @param int|null $vcpus its sandboxes' default vCPUs, 1 to 4
     * @param int|null $memoryMb its sandboxes' default memory: one of MEMORY_MB (1024 when left out)
     * @param int|null $diskGb its sandboxes' default disk, 1 to 10 GB; it must hold what the image unpacks to
     * @param RegistryAuth|array<string, string>|null $registryAuth for a private image only: used for this one build, kept
     *                                                              nowhere, and never repeated by this client
     */
    public function buildTemplate(
        string $name,
        string $image,
        ?int $vcpus = null,
        ?int $memoryMb = null,
        ?int $diskGb = null,
        #[\SensitiveParameter] RegistryAuth|array|null $registryAuth = null,
        ?float $waitTimeout = null,
    ): TemplateBuild {
        $r = $this->startBuildTemplate($name, $image, $vcpus, $memoryMb, $diskGb, $registryAuth);
        if ($r instanceof TemplateBuild) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->build ?? throw self::endedWithout($r, 201, "redu ended the template build's start without the build.");
    }

    /**
     * POST /v1/sandboxes/templates/builds without waiting: the build (201), or the 202's PendingRequest. The parameters
     * are buildTemplate()'s.
     *
     * @param RegistryAuth|array<string, string>|null $registryAuth
     */
    public function startBuildTemplate(
        string $name,
        string $image,
        ?int $vcpus = null,
        ?int $memoryMb = null,
        ?int $diskGb = null,
        #[\SensitiveParameter] RegistryAuth|array|null $registryAuth = null,
    ): TemplateBuild|PendingRequest {
        $auth = $registryAuth === null ? null : RegistryAuth::of($registryAuth);
        // a template build's body is strict: only the fields given
        $body = ['name' => $name, 'image' => $image] + array_filter(['vcpus' => $vcpus, 'memory_mb' => $memoryMb, 'disk_gb' => $diskGb], static fn (?int $v): bool => $v !== null);
        if ($auth !== null) {
            $body['registry_auth'] = $auth->toArray();
        }
        $path = '/v1/sandboxes/templates/builds';
        $res = $this->t->request('POST', $path, $body);
        return self::buildOf($res, 201) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, 'POST', $path, 'the template build');
    }

    /**
     * GET /v1/sandboxes/templates/builds: your template builds, newest first, as redu last recorded them (without their
     * logs).
     *
     * @return list<TemplateBuild>
     */
    public function listTemplateBuilds(): array
    {
        $path = '/v1/sandboxes/templates/builds';
        $res = $this->read($path, 'the template builds');
        $m = Json::object($res->body);
        $list = $res->status === 200 && $m !== null ? ($m['builds'] ?? null) : null;
        $out = \is_array($list) && array_is_list($list)
            ? self::decode(static fn () => array_map(static fn ($b) => new TemplateBuild(self::obj($b)), $list))
            : null;
        return $out ?? throw Errors::unexpected($res, 'GET', $path, 'the template builds');
    }

    /** GET /v1/sandboxes/templates/builds/{build_id}: one build as it is now, with its log. 404 template_build_not_found. */
    public function getTemplateBuild(string $buildId): TemplateBuild
    {
        $path = '/v1/sandboxes/templates/builds/' . self::seg($buildId, 'buildId');
        $res = $this->read($path, 'the template build');
        return self::buildOf($res, 200) ?? throw Errors::unexpected($res, 'GET', $path, 'the template build');
    }

    /**
     * DELETE /v1/sandboxes/templates/builds/{build_id}: a build still running is cancelled (TemplateBuildCancel::
     * CANCELLING: it stops at its next step, cleans up and then reads failed; cancel it again to forget it), one that is
     * registering its template can no longer be stopped (FINISHING), and one that ended is forgotten (FORGOTTEN: no
     * longer listed; the template it made stays, billed until deleteTemplate() deletes it). PENDING: redu had no answer
     * within its wait, and its $workflowId is not read at /requests: cancel it again in a moment (listTemplateBuilds()
     * shows the build until it is forgotten). 404 template_build_not_found.
     */
    public function cancelTemplateBuild(string $buildId): TemplateBuildCancel
    {
        $path = '/v1/sandboxes/templates/builds/' . self::seg($buildId, 'buildId');
        $res = $this->t->request('DELETE', $path);
        if ($res->status === 204) {
            return new TemplateBuildCancel($buildId, TemplateBuildCancel::FORGOTTEN);
        }
        $p = self::pendingOf($res);
        if ($p !== null) {
            return new TemplateBuildCancel($buildId, TemplateBuildCancel::PENDING, $p->message, workflowId: $p->workflowId);
        }
        $m = Json::object($res->body);
        $status = $m['status'] ?? null;
        if ($res->status === 202 && $m !== null && \in_array($status, [TemplateBuildCancel::CANCELLING, TemplateBuildCancel::FINISHING], true)) {
            $text = static fn (string $k): ?string => \is_string($m[$k] ?? null) ? $m[$k] : null;
            return new TemplateBuildCancel(Json::hasString($m, 'id') ? $m['id'] : $buildId, $status, $text('message'), $text('hint'));
        }
        throw Errors::unexpected($res, 'DELETE', $path, "the template build's cancel");
    }

    /**
     * DELETE /v1/sandboxes/templates/{template_id}: one of your built templates deleted, and its storage charge ended.
     * Sandboxes made from it keep running. Returns once it is gone (204); a 202 is waited on through GET
     * /v1/sandboxes/requests/sandbox-template-delete-<template id>-<uuid>; startDeleteTemplate() does not wait. 404
     * template_not_found for a template your account did not build; 409 template_in_use while snapshots need it (the
     * exception's $details['snapshots'] names them: delete those first).
     */
    public function deleteTemplate(string $templateId, ?float $waitTimeout = null): void
    {
        $p = $this->startDeleteTemplate($templateId);
        if ($p !== null) {
            $this->waitForRequest($p->workflowId, $waitTimeout);
        }
    }

    /** DELETE /v1/sandboxes/templates/{template_id} without waiting: null once it is gone (204), or the 202's PendingRequest. */
    public function startDeleteTemplate(string $templateId): ?PendingRequest
    {
        // No body: the route takes none.
        return $this->noContent('DELETE', '/v1/sandboxes/templates/' . self::seg($templateId, 'templateId'), "the template's delete");
    }

    // -- secrets bound to hosts ----------------------------------------------------------------------------

    /**
     * PUT /v1/sandboxes/{id}/secrets: the sandbox's secrets bound to hosts replaced by $secrets, values included (a
     * value is never shown back, so a change sends every value again; [] removes them). Returns the secrets it has now,
     * names and hosts only. A value is never repeated by this client, in an answer, an error or a trace; where a value
     * lives: see create()'s $secrets. A 202 is waited on through GET
     * /v1/sandboxes/requests/sandbox-secrets-<id>; startSetSecrets() does not wait. One change at a time: 409
     * secrets_change_busy ($workflowId is the one under way). 409 secrets_unavailable, secrets_unsupported,
     * secrets_need_egress_filtering, sandbox_not_running; 400 secrets_refused; 502 secrets_failed (nothing was set),
     * secrets_outcome_unknown (send the same list again: the same list twice is one change).
     *
     * @param list<SecretInput|array<string, mixed>> $secrets up to 16: SecretInput, or ['name' => ..., 'value' => ...,
     *                                                        'hosts' => [...]]
     */
    public function setSecrets(string $id, #[\SensitiveParameter] array $secrets, ?float $waitTimeout = null): SandboxSecrets
    {
        return $this->secretsDone($this->startSetSecrets($id, $secrets), $waitTimeout);
    }

    /**
     * PUT /v1/sandboxes/{id}/secrets without waiting: the secrets now (200), or the 202's PendingRequest.
     *
     * @param list<SecretInput|array<string, mixed>> $secrets
     */
    public function startSetSecrets(string $id, #[\SensitiveParameter] array $secrets): SandboxSecrets|PendingRequest
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/secrets';
        return $this->changeSecrets('PUT', $path, ['secrets' => self::secretsBody($secrets)], $id);
    }

    /**
     * DELETE /v1/sandboxes/{id}/secrets: every secret of the sandbox removed. It works whatever the account's billing
     * state. Answered and waited on as setSecrets(); startRemoveSecrets() does not wait.
     */
    public function removeSecrets(string $id, ?float $waitTimeout = null): SandboxSecrets
    {
        return $this->secretsDone($this->startRemoveSecrets($id), $waitTimeout);
    }

    /** DELETE /v1/sandboxes/{id}/secrets without waiting: the secrets now (200, none), or the 202's PendingRequest. */
    public function startRemoveSecrets(string $id): SandboxSecrets|PendingRequest
    {
        // No body: the route takes none.
        return $this->changeSecrets('DELETE', '/v1/sandboxes/' . self::seg($id, 'id') . '/secrets', null, $id);
    }

    /** @param array<string, mixed>|null $body */
    private function changeSecrets(string $method, string $path, #[\SensitiveParameter] ?array $body, string $id): SandboxSecrets|PendingRequest
    {
        // one change of a sandbox's secrets at a time, under one workflow id
        $res = $this->busyNamed($method, $path, $body, ReduException::SECRETS_CHANGE_BUSY, 'sandbox-secrets-' . $id);
        return self::secretsOf($res) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, $method, $path, 'the change of secrets');
    }

    private function secretsDone(SandboxSecrets|PendingRequest $r, ?float $waitTimeout): SandboxSecrets
    {
        if ($r instanceof SandboxSecrets) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->secrets ?? throw self::endedWithout($r, 200, 'redu ended the change of secrets without the secrets.');
    }

    // -- SSH -----------------------------------------------------------------------------------------------

    /**
     * GET /v1/sandboxes/{id}/ssh: whether the sandbox's SSH server runs, its authorized keys (type, fingerprint,
     * comment), its host keys with the known_hosts lines that pin them, and how to connect ($connect: an ssh_config block
     * and the ssh command). A read: a 202 or a lost answer is read again. 409 ssh_unavailable.
     */
    public function getSsh(string $id): SandboxSsh
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/ssh';
        $res = $this->read($path, "the sandbox's SSH");
        return self::sshOf($res) ?? throw Errors::unexpected($res, 'GET', $path, "the sandbox's SSH");
    }

    /**
     * POST /v1/sandboxes/{id}/ssh/keys: one public key (one line of a .pub file) added, and the sandbox's SSH server
     * started with it (keys only, root). Returns the sandbox's SSH; a key already there is answered as it is. A 202 is
     * waited on through GET /v1/sandboxes/requests/sandbox-ssh-keys-<id>; startAddSshKey() does not wait. An API key
     * needs sandbox:ssh. 409 ssh_keys_busy ($workflowId is the change under way), ssh_unavailable, ssh_unsupported (its
     * template has no SSH server), ssh_keys_revoked; 400 ssh_key_refused; 403 denied_by_sandbox_rules; 502 ssh_failed,
     * ssh_outcome_unknown (getSsh(), then add it again).
     */
    public function addSshKey(string $id, #[\SensitiveParameter] string $key, ?float $waitTimeout = null): SandboxSsh
    {
        return $this->sshDone($this->startAddSshKey($id, $key), $waitTimeout);
    }

    /** POST /v1/sandboxes/{id}/ssh/keys without waiting: the sandbox's SSH (200), or the 202's PendingRequest. */
    public function startAddSshKey(string $id, #[\SensitiveParameter] string $key): SandboxSsh|PendingRequest
    {
        if (trim($key) === '') {
            throw new \InvalidArgumentException('redu: key is one public key: the one line of a .pub file');
        }
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/ssh/keys';
        return $this->changeSsh('POST', $path, ['key' => $key], 'sandbox-ssh-keys-' . $id);
    }

    /**
     * DELETE /v1/sandboxes/{id}/ssh/keys?fingerprint=: one key removed by its SHA256 fingerprint (SshKey::$fingerprint,
     * or as ssh-keygen -lf prints it). A key already gone is answered as it is. It works whatever the account's billing
     * state. Answered and waited on as addSshKey(); startRemoveSshKey() does not wait.
     */
    public function removeSshKey(string $id, string $fingerprint, ?float $waitTimeout = null): SandboxSsh
    {
        return $this->sshDone($this->startRemoveSshKey($id, $fingerprint), $waitTimeout);
    }

    /** DELETE /v1/sandboxes/{id}/ssh/keys?fingerprint= without waiting: the sandbox's SSH (200), or the 202's PendingRequest. */
    public function startRemoveSshKey(string $id, string $fingerprint): SandboxSsh|PendingRequest
    {
        // a fingerprint holds + and /: encoded, so they arrive as they are
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/ssh/keys?fingerprint=' . self::seg($fingerprint, 'fingerprint');
        return $this->changeSsh('DELETE', $path, null, 'sandbox-ssh-keys-' . $id);
    }

    /**
     * DELETE /v1/sandboxes/{id}/ssh/keys?all=true: every key removed and the SSH server stopped, which also ends the SSH
     * sessions open through the platform. It never waits behind another change of the keys (a second one while one runs
     * joins it). A 202 is waited on through GET /v1/sandboxes/requests/sandbox-ssh-revoke-<id>; startRemoveAllSshKeys()
     * does not wait.
     */
    public function removeAllSshKeys(string $id, ?float $waitTimeout = null): SandboxSsh
    {
        return $this->sshDone($this->startRemoveAllSshKeys($id), $waitTimeout);
    }

    /** DELETE /v1/sandboxes/{id}/ssh/keys?all=true without waiting: the sandbox's SSH (200), or the 202's PendingRequest. */
    public function startRemoveAllSshKeys(string $id): SandboxSsh|PendingRequest
    {
        return $this->changeSsh('DELETE', '/v1/sandboxes/' . self::seg($id, 'id') . '/ssh/keys?all=true', null, null);
    }

    /**
     * POST /v1/sandboxes/{id}/ssh: ONE SSH connection to the sandbox through the platform, any live sandbox of yours,
     * private ones included: an SshSession with a websocket $url and a one-time token() (60 seconds, once), the
     * $knownHosts lines to pin, and a ready ssh() command for that one connection (it needs websocat). The sandbox's SSH
     * server still asks for one of its keys (addSshKey()). When redu answers 202 (a suspended sandbox is woken first), it
     * keeps no token for later, so the client asks again after the poll interval, up to SESSION_OPEN_ATTEMPTS requests
     * in all, then throws still_pending; startOpenSsh() hands the 202 back instead. An API key needs
     * sandbox:ssh_connect. The token is never put in an error by this client. 409 ssh_unavailable, sandbox_not_running.
     *
     * @param int|null $idleTimeoutS 60 to 3600 seconds with no byte either way before it closes
     */
    public function openSsh(string $id, ?int $idleTimeoutS = null): SshSession
    {
        $path = '/v1/sandboxes/' . self::seg($id, 'id') . '/ssh';
        $last = null;
        for ($attempt = 1; $attempt <= self::SESSION_OPEN_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                $this->t->sleep($this->t->pollInterval);
            }
            $r = $this->openSshOnce($path, $idleTimeoutS);
            if ($r instanceof SshSession) {
                return $r;
            }
            $last = $r;
        }
        throw self::sessionStillPending($path, $last, 'SSH connection', 'Open it again in a moment');
    }

    /** POST /v1/sandboxes/{id}/ssh once: the SshSession (201), or the 202's PendingRequest (no token: open it again). */
    public function startOpenSsh(string $id, ?int $idleTimeoutS = null): SshSession|PendingRequest
    {
        return $this->openSshOnce('/v1/sandboxes/' . self::seg($id, 'id') . '/ssh', $idleTimeoutS);
    }

    private function openSshOnce(string $path, ?int $idleTimeoutS): SshSession|PendingRequest
    {
        // an SSH session's body is strict, and no body is fine
        $res = $this->t->request('POST', $path, $idleTimeoutS === null ? null : ['idle_timeout_s' => $idleTimeoutS]);
        if ($res->status === 201) {
            $s = self::sessionOf($res, true);
            if ($s instanceof SshSession) {
                return $s;
            }
        }
        // Never Errors::unexpected(): a 201 carries the session's token.
        return self::pendingOf($res) ?? throw Errors::noSecret($res, 'POST', $path, "the SSH connection's open");
    }

    /** @param array<string, mixed>|null $body */
    private function changeSsh(string $method, string $path, #[\SensitiveParameter] ?array $body, ?string $busyWorkflowId): SandboxSsh|PendingRequest
    {
        // one change of a sandbox's keys at a time, under one workflow id; a
        // removal of every key has its own and joins one that runs, so it is never refused busy
        $res = $busyWorkflowId === null
            ? $this->t->request($method, $path, $body)
            : $this->busyNamed($method, $path, $body, ReduException::SSH_KEYS_BUSY, $busyWorkflowId);
        return self::sshOf($res) ?? self::pendingOf($res) ?? throw Errors::unexpected($res, $method, $path, 'the change of SSH keys');
    }

    private function sshDone(SandboxSsh|PendingRequest $r, ?float $waitTimeout): SandboxSsh
    {
        if ($r instanceof SandboxSsh) {
            return $r;
        }
        $st = $this->waitForRequest($r->workflowId, $waitTimeout);
        return $st->ssh ?? throw self::endedWithout($r, 200, "redu ended the change of SSH keys without the sandbox's SSH.");
    }

    // -- requests that answered 202 ------------------------------------------------------------------------

    /**
     * GET /v1/sandboxes/requests/{workflow_id} once: still running ($done false), or how it ended. A request that
     * ended in a failure is thrown as the ReduException it ended with (redu answers it as the request itself
     * would have been answered), with $workflowId set. Only the caller's own requests are found.
     *
     * redu holds this read open for up to 10 s while the request runs, and answers as soon as it ends, so the read
     * may take at least REQUEST_READ_TIMEOUT_MIN (60 s), whatever the request timeout (a request timeout of 0, no
     * limit, stays no limit).
     */
    public function getRequest(string $workflowId): RequestState
    {
        $path = '/v1/sandboxes/requests/' . self::seg($workflowId, 'workflowId');
        $kind = RequestKind::ofWorkflowId($workflowId);
        try {
            $res = $this->t->request('GET', $path, timeout: $this->requestReadTimeout());
        } catch (ReduException $e) {
            throw $e->with(['workflowId' => $workflowId]);
        }
        $p = self::pendingOf($res);
        if ($p !== null) {
            return new RequestState(false, $kind, $workflowId, $p->message);
        }
        $done = static fn (array $v): RequestState => new RequestState(true, $kind, $workflowId, ...$v);
        switch ($kind) {
            case RequestKind::Create:
            case RequestKind::Fork:
                // a fork ends as a create does: 201 with the new sandbox
                $sb = self::sandboxOf($res, 201);
                if ($sb !== null) {
                    return $done(['sandbox' => $sb]);
                }
                break;
            case RequestKind::Snapshot:
                $snap = self::snapshotOf($res, 201);
                if ($snap !== null) {
                    return $done(['snapshot' => $snap]);
                }
                break;
            case RequestKind::AddPublicName:
                $n = self::nameOf($res, 201);
                if ($n !== null) {
                    return $done(['name' => $n]);
                }
                break;
            case RequestKind::Delete:
            case RequestKind::RemovePublicName:
            case RequestKind::DeleteSnapshot:
            case RequestKind::DeleteTemplate:
                if ($res->status === 204) {
                    return $done([]);
                }
                break;
            case RequestKind::Terminal:
                if ($res->status === 201 && ($t = self::terminalOf($res)) !== null) {
                    return $done(['terminal' => $t]);
                }
                if ($res->status === 200 && ($c = self::closedOf($res)) !== null) {
                    return $done(['terminalClosed' => $c]);
                }
                // A terminal's answers may carry its password: never copied into an error's details.
                throw Errors::noSecret($res, 'GET', $path, 'the request')->with(['workflowId' => $workflowId]);
            case RequestKind::Extend:
                if ($res->status === 200 && ($x = self::extendedOf($res)) !== null) {
                    return $done(['extended' => $x]);
                }
                break;
            case RequestKind::StateChange:
                if ($res->status === 200 && ($s = self::stateOf($res)) !== null) {
                    return $done(['state' => $s]);
                }
                break;
            case RequestKind::Resize:
                if (($x = self::resizedOf($res)) !== null) {
                    return $done(['resized' => $x]);
                }
                break;
            case RequestKind::ChangeEgress:
                if (($x = self::egressChangeOf($res)) !== null) {
                    return $done(['egress' => $x]);
                }
                break;
            // a lifecycle change, a change of secrets and a change of SSH keys end as the change itself answers: 200
            case RequestKind::Lifecycle:
                if (($x = self::lifecycleChangedOf($res)) !== null) {
                    return $done(['lifecycle' => $x]);
                }
                break;
            case RequestKind::Secrets:
                if (($x = self::secretsOf($res)) !== null) {
                    return $done(['secrets' => $x]);
                }
                break;
            case RequestKind::SshKeys:
                if (($x = self::sshOf($res)) !== null) {
                    return $done(['ssh' => $x]);
                }
                break;
            // a template build's start ends 201 with the build, as the build itself answers
            case RequestKind::TemplateBuild:
                if (($x = self::buildOf($res, 201)) !== null) {
                    return $done(['build' => $x]);
                }
                break;
            case null:
                break;
        }
        throw Errors::unexpected($res, 'GET', $path, 'the request')->with(['workflowId' => $workflowId]);
    }

    /**
     * Reads getRequest() until the request has ended, every poll interval, for at most $timeout seconds (null or
     * 0: the longest the request can run, RequestKind::limitSeconds()). A read that got no answer of redu's (a
     * lost connection, a proxy's page, a rate limit) is read again within the wait. redu's own 500
     * sandbox_request_failed cannot say whether the read failed or the request did, so it is read once more, and
     * a second one is the request's outcome. Any other error is how the request ended, or a refusal of the read
     * (404 sandbox_request_not_found: not the caller's, or no longer kept), and is thrown.
     */
    public function waitForRequest(string $workflowId, ?float $timeout = null): RequestState
    {
        $kind = RequestKind::ofWorkflowId($workflowId);
        $limit = $timeout !== null && $timeout > 0 ? $timeout : ($kind ?? RequestKind::Create)->limitSeconds();
        $deadline = hrtime(true) + (int) round($limit * 1e9);
        $poll = $this->t->pollInterval;
        $failedOnce = false;
        $last = null;
        while (true) {
            try {
                $st = $this->getRequest($workflowId);
                $failedOnce = false;
                $last = null;
                if ($st->done) {
                    return $st;
                }
            } catch (ReduException $e) {
                if ($e->errorCode === 'rate_limited' || self::isNoAnswer($e)) {
                    $last = $e;
                } elseif ($e->errorCode === 'sandbox_request_failed' && !$failedOnce) {
                    $failedOnce = true;
                    $last = $e;
                } else {
                    throw $e;
                }
            }
            if (hrtime(true) + (int) round($poll * 1e9) > $deadline) {
                $hint = 'Read it later with getRequest() or waitForRequest().' . match ($kind) {
                    RequestKind::Create => ' Do not create another sandbox meanwhile, or there will be two.',
                    RequestKind::Fork => ' Do not fork the sandbox again meanwhile, or there will be two copies.',
                    RequestKind::Snapshot => ' The snapshot may still be taken: listSnapshots() shows it once it is.',
                    RequestKind::Lifecycle => ' Do not change its lifecycle again meanwhile (409 lifecycle_busy): getLifecycle() shows it once it is changed.',
                    RequestKind::Secrets => ' Do not change its secrets again meanwhile (409 secrets_change_busy): get() lists them (names and hosts) once they are changed.',
                    RequestKind::SshKeys => ' Do not change its SSH keys again meanwhile (409 ssh_keys_busy): getSsh() shows its keys once they are changed.',
                    RequestKind::TemplateBuild => ' Do not build it again meanwhile: listTemplateBuilds() lists it once it is accepted.',
                    default => '',
                };
                throw new ReduException(
                    $last?->status ?? 202, ReduException::WAIT_TIMEOUT,
                    sprintf('The request was still running after %s s of waiting.', self::seconds($limit)),
                    $hint, workflowId: $workflowId, method: 'GET',
                    path: '/v1/sandboxes/requests/' . rawurlencode($workflowId), previous: $last,
                );
            }
            $this->t->sleep($poll);
        }
    }

    // -- internals -----------------------------------------------------------------------------------------

    /**
     * The loop every command start follows (exec(), startCommand()): each request carries an Idempotency-Key, and
     * the answers' own rules decide what happens next (see exec()). $accept reads a successful answer into its
     * JSON object, or null when it was not one.
     *
     * @param array<string, mixed> $body
     * @param callable(Response): (array<string, mixed>|null) $accept
     *
     * @return array{0: string, 1: int, 2: array<string, mixed>} the key it ran under, the requests it took, the answer
     */
    private function keyed(string $path, #[\SensitiveParameter] array $body, ?string $ownKey, int $maxAttempts, string $method, string $what, callable $accept): array
    {
        $own = $ownKey !== null && $ownKey !== '';
        $key = $own ? $ownKey : self::newKey();
        if ($maxAttempts <= 0) {
            $maxAttempts = self::DEFAULT_EXEC_ATTEMPTS;
        }
        $poll = $this->t->pollInterval;
        // An earlier request under this key may have started the command (its answer was lost, or was a 202).
        $mayHaveStarted = false;
        $outcomeUnknownSeen = false;
        $renewed = false;
        $last = null;
        $fail = static function (ReduException $e, Ran $ran) use (&$key): ReduException {
            return $e->with(['ran' => $ran, 'idempotencyKey' => $key]);
        };

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $res = $this->t->request('POST', $path, $body, ['Idempotency-Key' => $key]);
            } catch (ReduException $e) {
                // A 2xx whose body is not JSON got through, so the command may have run: the same as a lost
                // answer, never Ran::No.
                $gotThrough = $e->status >= 200 && $e->status < 300;
                if (self::isNoAnswer($e) || $gotThrough) {
                    $mayHaveStarted = true;
                    $last = $fail($e, Ran::Unknown);
                    if ($attempt < $maxAttempts) {
                        $this->t->sleep($poll);
                    }
                    continue;
                }
                if ($e->errorCode === 'exec_outcome_unknown') {
                    // A run can end this way, and the route can also lose sight of a run that goes on: one repeat
                    // with the key tells the two apart.
                    $last = $fail($e, Ran::Unknown);
                    if ($outcomeUnknownSeen) {
                        throw $last;
                    }
                    $outcomeUnknownSeen = true;
                    $mayHaveStarted = true;
                    continue;
                }
                if ($e->errorCode === 'exec_result_lost') {
                    throw $fail($e, Ran::Yes);
                }
                if (\in_array($e->errorCode, self::RAN_NOTHING_KEY_BOUND, true)) {
                    // The key's own run ran nothing, and keeps this answer about a day.
                    if (!$own && !$renewed && $attempt < $maxAttempts) {
                        $last = $fail($e, Ran::No);
                        $renewed = true;
                        $key = self::newKey();
                        $mayHaveStarted = false;
                        $outcomeUnknownSeen = false;
                        $this->t->sleep($poll);
                        continue;
                    }
                    throw $fail($e, Ran::No);
                }
                // A refusal. After a request whose answer was lost, only a run's own outcome says nothing ran; a
                // refusal from before the run (404 once the sandbox is deleted, a gate) says nothing about that run.
                if ($mayHaveStarted && !\in_array($e->errorCode, self::RUN_OUTCOME_RAN_NOTHING, true)) {
                    throw $fail($e, Ran::Unknown);
                }
                throw $fail($e, Ran::No);
            }
            $m = $accept($res);
            if ($m !== null) {
                return [$key, $attempt, $m];
            }
            $p = self::pendingOf($res);
            if ($p !== null) {
                // Sent within 30 s of its request or never, and one already sent may still start later: asking
                // again with the key answers from that run once it has a result.
                $mayHaveStarted = true;
                $last = new ReduException(
                    202, ReduException::STILL_PENDING, $p->message,
                    sprintf('Call %s() again with exactly the same command and idempotencyKey "%s": that never runs it twice. Check its effects before running it under a new key.', $method, $key),
                    workflowId: $p->workflowId, ran: Ran::Unknown, idempotencyKey: $key, method: 'POST', path: $path,
                );
                continue;
            }
            throw $fail(Errors::unexpected($res, 'POST', $path, $what), Ran::Unknown);
        }
        throw $last ?? new \LogicException('redu: no attempt was made');
    }

    /**
     * A GET of templates, the list or one sandbox, or of a background command. Its 202 has a workflow id that
     * GET /v1/sandboxes/requests does not read, and says "Ask again in a moment", so a 202 is asked again, and so
     * is an answer that never came (a read changes nothing) or a busy one (429 sandbox_busy: too many of the
     * account's commands are running or being waited on at once, and redu's hint is to retry in a moment), or one
     * of the account's logs (429 too_many_log_reads, after its Retry-After), up to three times in all. $jsonText:
     * the answer is read from its text by the caller (the audit log).
     */
    private function read(string $path, string $what, bool $jsonText = false): Response
    {
        $attempts = 3;
        $last = null;
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                $wait = $this->t->pollInterval;
                if ($last?->errorCode === ReduException::TOO_MANY_LOG_READS) {
                    if (($last->retryAfter ?? 0.0) > Transport::MAX_RETRY_AFTER) {
                        throw $last;
                    }
                    $wait = max($wait, $last->retryAfter ?? 0.0);
                }
                $this->t->sleep($wait);
            }
            try {
                $res = $jsonText ? $this->t->send('GET', $path, null, null, false, [], null, true) : $this->t->request('GET', $path);
            } catch (ReduException $e) {
                if (self::isNoAnswer($e) || ($e->status === 429 && \in_array($e->errorCode, ['sandbox_busy', ReduException::TOO_MANY_LOG_READS], true))) {
                    $last = $e;
                    continue;
                }
                throw $e;
            }
            $p = self::pendingOf($res);
            if ($p !== null) {
                $last = new ReduException(
                    202, ReduException::STILL_PENDING, sprintf('redu had no answer for %s after %d tries.', $what, $attempts),
                    'The sandbox service is slow right now. Try again in a minute.',
                    workflowId: $p->workflowId, method: 'GET', path: $path,
                );
                continue;
            }
            return $res;
        }
        throw $last;
    }

    /**
     * The timeout of one read of GET /v1/sandboxes/requests/{workflow_id}: the request timeout, but at least
     * REQUEST_READ_TIMEOUT_MIN, since redu holds that read open while the request runs. 0 (no limit) stays 0.
     */
    private function requestReadTimeout(): float
    {
        $t = $this->t->requestTimeout;
        return $t <= 0 ? 0.0 : max($t, self::REQUEST_READ_TIMEOUT_MIN);
    }

    /** A request answered 204 when done, or 202 while it runs. */
    private function noContent(string $method, string $path, string $what): ?PendingRequest
    {
        $res = $this->t->request($method, $path);
        if ($res->status === 204) {
            return null;
        }
        return self::pendingOf($res) ?? throw Errors::unexpected($res, $method, $path, $what);
    }

    /**
     * @param string|list<string> $command
     * @param array<string, string>|null $env
     *
     * @return array<string, mixed>
     */
    private static function commandBody(string|array $command, #[\SensitiveParameter] ?array $env, ?string $cwd, #[\SensitiveParameter] ?string $stdin, ?int $timeoutMs): array
    {
        if (\is_array($command)) {
            if ($command === [] || !array_is_list($command)) {
                throw new \InvalidArgumentException('redu: give a command line, or a program and its arguments as a non-empty list');
            }
            foreach ($command as $a) {
                if (!\is_string($a)) {
                    throw new \InvalidArgumentException('redu: a program and its arguments are strings');
                }
            }
            $body = ['argv' => $command];
        } else {
            if ($command === '') {
                throw new \InvalidArgumentException('redu: give a command line, or a program and its arguments as a non-empty list');
            }
            $body = ['command' => $command];
        }
        if ($env !== null) {
            $body['env'] = (object) $env;
        }
        if ($cwd !== null && $cwd !== '') {
            $body['cwd'] = $cwd;
        }
        if ($stdin !== null && $stdin !== '') {
            $body['stdin'] = $stdin;
        }
        if ($timeoutMs !== null) {
            $body['timeout_ms'] = $timeoutMs;
        }
        return $body;
    }

    private function fileRoute(string $id, string $path): string
    {
        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('redu: path must be an absolute path, starting with /');
        }
        if (\strlen($path) > 4096) {
            throw new \InvalidArgumentException('redu: path must be at most 4096 characters');
        }
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('redu: path must not contain a NUL character');
        }
        return '/v1/sandboxes/' . self::seg($id, 'id') . '/files?path=' . rawurlencode($path);
    }

    private function commandPath(string $id, string $commandId): string
    {
        return '/v1/sandboxes/' . self::seg($id, 'id') . '/commands/' . self::seg($commandId, 'commandId');
    }

    private static function fileReadUnexpected(Response $res, string $route): ReduException
    {
        return new ReduException(
            $res->status, ReduException::UNEXPECTED_ANSWER,
            sprintf("redu answered HTTP %d to the file's read, which this client does not recognise.", $res->status),
            method: 'GET', path: $route,
        );
    }

    /** One path segment, escaped. */
    private static function seg(string $v, string $what): string
    {
        if ($v === '') {
            throw new \InvalidArgumentException("redu: $what must be a non-empty string");
        }
        return rawurlencode($v);
    }

    /** @return array<string, string> */
    private static function keyHeader(?string $key): array
    {
        return $key === null || $key === '' ? [] : ['Idempotency-Key' => $key];
    }

    /** A random Idempotency-Key: "sdk-" and a version 4 UUID. */
    public static function newKey(): string
    {
        $b = random_bytes(16);
        $b[6] = \chr((\ord($b[6]) & 0x0F) | 0x40);
        $b[8] = \chr((\ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);
        return 'sdk-' . substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    /** No HTTP answer at all, or a 5xx whose body was not redu's own answer. */
    private static function isNoAnswer(ReduException $e): bool
    {
        if ($e->status === 0) {
            return true;
        }
        return $e->status >= 500 && !\in_array($e->errorCode, self::SANDBOX_ANSWER_CODES, true);
    }

    /**
     * redu's 202: no answer within its wait. A sandbox carries an id and a command's result an exit code, so
     * neither is mistaken for one.
     */
    private static function pendingOf(Response $res): ?PendingRequest
    {
        if ($res->status !== 202) {
            return null;
        }
        $m = Json::object($res->body);
        if ($m === null || \array_key_exists('id', $m) || \array_key_exists('exit_code', $m)) {
            return null;
        }
        if (($m['status'] ?? null) !== 'pending' || !Json::hasString($m, 'workflow_id')) {
            return null;
        }
        return self::decode(static fn () => new PendingRequest($m));
    }

    private static function sandboxOf(Response $res, int $status): ?Sandbox
    {
        if ($res->status !== $status) {
            return null;
        }
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'id')) {
            return null;
        }
        return self::decode(static fn () => new Sandbox($m));
    }

    private static function snapshotOf(Response $res, int $status): ?Snapshot
    {
        if ($res->status !== $status) {
            return null;
        }
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'id')) {
            return null;
        }
        return self::decode(static fn () => new Snapshot($m));
    }

    private static function nameOf(Response $res, int $status): ?PublicName
    {
        if ($res->status !== $status) {
            return null;
        }
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'domain')) {
            return null;
        }
        return self::decode(static fn () => new PublicName($m));
    }

    private static function terminalOf(Response $res): ?Terminal
    {
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'url')) {
            return null;
        }
        return self::decode(static fn () => new Terminal($m));
    }

    private static function closedOf(Response $res): ?TerminalClosed
    {
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'terminal')) {
            return null;
        }
        return self::decode(static fn () => new TerminalClosed($m));
    }

    private static function extendedOf(Response $res): ?ExtendedSandbox
    {
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'id')) {
            return null;
        }
        return self::decode(static fn () => new ExtendedSandbox($m));
    }

    private static function egressChangeOf(Response $res): ?EgressChange
    {
        if ($res->status !== 200) {
            return null;
        }
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'id')) {
            return null;
        }
        return self::decode(static fn () => new EgressChange($m));
    }

    /**
     * The volumes as POST /v1/sandboxes takes them.
     *
     * @param list<mixed> $volumes
     *
     * @return list<array<string, string|bool>>
     */
    private static function volumesBody(array $volumes): array
    {
        if (!array_is_list($volumes)) {
            throw new \InvalidArgumentException('redu: volumes are a list of VolumeMount or volume ids');
        }
        return array_map(static function (mixed $v): array {
            if ($v instanceof VolumeMount) {
                return $v->toArray();
            }
            if (\is_string($v)) {
                return (new VolumeMount($v))->toArray();
            }
            throw new \InvalidArgumentException('redu: volumes are a list of VolumeMount or volume ids');
        }, $volumes);
    }

    private static function resizedOf(Response $res): ?ResizedSandbox
    {
        if ($res->status !== 200) {
            return null;
        }
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'id')) {
            return null;
        }
        return self::decode(static fn () => new ResizedSandbox($m));
    }

    private static function stateOf(Response $res): ?SandboxState
    {
        $m = Json::object($res->body);
        if ($m === null || !Json::hasString($m, 'action') || !Json::hasString($m, 'status')) {
            return null;
        }
        return self::decode(static fn () => new SandboxState($m));
    }

    /**
     * {command: {...}} from an answer: the Command and its JSON object.
     *
     * @return array{0: Command, 1: array<string, mixed>}|null
     */
    private static function commandField(Response $res): ?array
    {
        $m = Json::object($res->body);
        $c = $m['command'] ?? null;
        if (!Json::isObject($c) || !Json::hasString($c, 'id') || !Json::hasString($c, 'status')) {
            return null;
        }
        $cmd = self::decode(static fn () => new Command($c));
        return $cmd === null ? null : [$cmd, $c];
    }

    /**
     * One change request whose refusal with $busyCode means another change of the same kind runs: that refusal carries
     * the change under way as its $workflowId.
     *
     * @param array<string, mixed>|null $body
     */
    private function busyNamed(string $method, string $path, #[\SensitiveParameter] ?array $body, string $busyCode, string $workflowId): Response
    {
        try {
            return $this->t->request($method, $path, $body);
        } catch (ReduException $e) {
            if ($e->errorCode === $busyCode) {
                throw $e->with(['workflowId' => $workflowId]);
            }
            throw $e;
        }
    }

    /**
     * The secrets as a body takes them, each a SecretInput or an array. A refusal names a secret by its place and its
     * name, never its value.
     *
     * @param array<mixed> $secrets
     *
     * @return list<array{name: string, value: string, hosts: list<string>}>
     */
    private static function secretsBody(#[\SensitiveParameter] array $secrets): array
    {
        if (!array_is_list($secrets)) {
            throw new \InvalidArgumentException('redu: secrets are a list of SecretInput, or of [\'name\' => ..., \'value\' => ..., \'hosts\' => [...]]');
        }
        $out = [];
        foreach ($secrets as $i => $s) {
            $out[] = SecretInput::of($s, $i)->toArray();
        }
        return $out;
    }

    /** A session through the platform's websocket: kind "websocket", with its url and its token. */
    private static function sessionOf(#[\SensitiveParameter] Response $res, bool $ssh): ?StreamSession
    {
        $m = Json::object($res->body);
        if ($m === null || ($m['kind'] ?? null) !== StreamSession::KIND || !Json::hasString($m, 'url') || !Json::hasString($m, 'token')) {
            return null;
        }
        return self::decode(static fn (): StreamSession => $ssh ? new SshSession($m) : new TerminalSession($m));
    }

    private static function sessionStillPending(string $path, ?PendingRequest $last, string $what, string $hint): ReduException
    {
        return new ReduException(
            202, ReduException::STILL_PENDING,
            sprintf('redu had no %s ready after %d tries.', $what, self::SESSION_OPEN_ATTEMPTS),
            $hint . ': a suspended sandbox is woken first, which can take a minute or two. A session\'s token is not kept, so this request id is not read at /v1/sandboxes/requests.',
            workflowId: $last?->workflowId, method: 'POST', path: $path,
        );
    }

    /**
     * A lifecycle answer's JSON object: its id, and its idle_pause_changeable as every lifecycle answer has it.
     *
     * @return array<string, mixed>|null
     */
    private static function lifecycleObject(Response $res): ?array
    {
        $m = Json::object($res->body);
        return $m !== null && Json::hasString($m, 'id') && \is_bool($m['idle_pause_changeable'] ?? null) ? $m : null;
    }

    private static function lifecycleChangedOf(Response $res): ?LifecycleChanged
    {
        $m = $res->status === 200 ? self::lifecycleObject($res) : null;
        return $m === null ? null : self::decode(static fn () => new LifecycleChanged($m));
    }

    private static function secretsOf(Response $res): ?SandboxSecrets
    {
        $m = $res->status === 200 ? Json::object($res->body) : null;
        if ($m === null || !Json::hasString($m, 'id') || !\is_array($m['secrets'] ?? null)) {
            return null;
        }
        return self::decode(static fn () => new SandboxSecrets($m));
    }

    private static function sshOf(Response $res): ?SandboxSsh
    {
        $m = $res->status === 200 ? Json::object($res->body) : null;
        if ($m === null || !Json::hasString($m, 'id') || !\is_array($m['keys'] ?? null)) {
            return null;
        }
        return self::decode(static fn () => new SandboxSsh($m));
    }

    private static function buildOf(Response $res, int $status): ?TemplateBuild
    {
        $m = $res->status === $status ? Json::object($res->body) : null;
        if ($m === null || !Json::hasString($m, 'id') || !\is_string($m['image'] ?? null) || !Json::hasString($m, 'status')) {
            return null;
        }
        return self::decode(static fn () => new TemplateBuild($m));
    }

    /**
     * Runs a decoder, and gives null when the answer had a field of the wrong type.
     *
     * @template T
     *
     * @param callable(): T $f
     *
     * @return T|null
     */
    private static function decode(callable $f): mixed
    {
        try {
            return $f();
        } catch (\UnexpectedValueException | \TypeError) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function obj(mixed $v): array
    {
        if (!Json::isObject($v)) {
            throw new \UnexpectedValueException('not an object');
        }
        return $v;
    }

    private static function endedWithout(PendingRequest $p, int $status, string $message): ReduException
    {
        return new ReduException($status, ReduException::UNEXPECTED_ANSWER, $message, workflowId: $p->workflowId, method: 'GET',
            path: '/v1/sandboxes/requests/' . rawurlencode($p->workflowId));
    }

    private static function seconds(float $s): string
    {
        return rtrim(rtrim(number_format($s, 3, '.', ''), '0'), '.');
    }
}
