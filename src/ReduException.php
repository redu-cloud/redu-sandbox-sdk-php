<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * Every refusal or failure of a redu call. Branch on $errorCode: it is redu's stable code (sandbox_not_found,
 * quota_exceeded, ...) or one of the client's own (the constants below). getMessage() and $hint are redu's own
 * sentences, unchanged, for a person or an agent to read. getCode() is the HTTP status, 0 when no answer came
 * back.
 *
 * redu answers every /v1 error as {"error": {"code", "message", "hint"?}}. A few answers come from in front of
 * that envelope and are not JSON (a refused session token is a plain-text 403 "Access denied" from the auth
 * layer, a proxy's 502 or 504 is an HTML page): those get a code from their status (codeForStatus()).
 *
 * Input this client refuses before sending anything is an \InvalidArgumentException instead.
 */
class ReduException extends \RuntimeException
{
    /** No HTTP answer at all: the connection failed, or the request timeout cut it. Status 0. */
    public const NETWORK_ERROR = 'network_error';
    /**
     * A create, a delete, a public name's change, a terminal's open or close, an extend, a state change, a fork,
     * or a snapshot's take or delete was still running when the client stopped waiting for it, or a command was
     * still running when a follow's timeout ended. $workflowId says where to read a request later. A fork or a
     * take that is still running may still make its copy or its snapshot.
     */
    public const WAIT_TIMEOUT = 'wait_timeout';
    /**
     * A read (templates, list, get) kept answering "pending" after every retry, a command had no result after every
     * attempt, or a session through the platform (openSsh(), a terminal over the websocket) was not ready after every
     * open: its $workflowId is the last 202's, which /v1/sandboxes/requests does not read, so open it again.
     */
    public const STILL_PENDING = 'still_pending';
    /** redu answered with a body this client does not recognise. */
    public const UNEXPECTED_ANSWER = 'unexpected_answer';

    // redu's codes for snapshots and forks, to compare with
    // $errorCode. Every other code of redu's is a plain string there.

    /** 503: the snapshot was not taken and nothing was kept. Taking it again is safe. */
    public const SNAPSHOT_NOT_TAKEN = 'snapshot_not_taken';
    /**
     * 503: the take's answer was lost and could not be confirmed, so the snapshot MAY have been taken; then it
     * counts against the account's limit without being listed (redu kept no record of it, so listSnapshots() never
     * shows it). Never SNAPSHOT_NOT_TAKEN: wait a few minutes before taking another, and if snapshot_limit_reached
     * answers while fewer snapshots are listed, write to support@redu.cloud (redu's hint says so).
     */
    public const SNAPSHOT_OUTCOME_UNKNOWN = 'snapshot_outcome_unknown';
    /** 404: no such snapshot in the account. */
    public const SNAPSHOT_NOT_FOUND = 'snapshot_not_found';
    /** 409: the account holds the most snapshots it can: delete one first. */
    public const SNAPSHOT_LIMIT_REACHED = 'snapshot_limit_reached';
    /** 409: a snapshot of this sandbox is already being taken; $workflowId is that take. */
    public const SNAPSHOT_IN_PROGRESS = 'snapshot_in_progress';
    /** 409: a command or a file transfer runs in the sandbox: take it between them. */
    public const SNAPSHOT_SANDBOX_BUSY = 'sandbox_busy_for_snapshot';
    /** 409: the sandbox is not running or paused, or its template takes no snapshots. */
    public const SNAPSHOT_NOT_POSSIBLE = 'snapshot_not_possible';
    /** 409: a create from a snapshot that is still being taken, being deleted, or failed. */
    public const SNAPSHOT_UNAVAILABLE = 'snapshot_unavailable';
    /** 503: the server that keeps the snapshot cannot start a sandbox from it now. Nothing was made. */
    public const SNAPSHOT_SERVER_UNAVAILABLE = 'snapshot_server_unavailable';
    /** 409: the snapshot is being taken or deleted right now: try again in a minute. */
    public const SNAPSHOT_DELETING = 'snapshot_deleting';
    /** 409: a command or a file transfer runs in the sandbox: fork it between them. */
    public const FORK_NOT_NOW = 'fork_not_now';
    /** 409: the sandbox cannot be copied (its template takes no copies). */
    public const FORK_UNSUPPORTED = 'fork_unsupported';
    /** 503: no room for a copy on the sandbox's server right now. Nothing was made. */
    public const FORK_NO_ROOM = 'fork_no_room';

    // redu's codes for a create's size and network, a resize and the event logs

    /** 400: the template cannot be made at that size. Nothing was made. */
    public const SIZE_UNSUPPORTED = 'size_unsupported';
    /** 404: the create's network_id is not one of your private networks. Nothing was made. */
    public const NETWORK_NOT_FOUND = 'network_not_found';
    /** 409: that private network has no IPv4 subnet. Nothing was made. */
    public const NETWORK_UNUSABLE = 'network_unusable';
    /**
     * 409: the sandbox's template cannot be resized (or resizing is switched off), and nothing changed. Its size was
     * set at its create: create a new sandbox at the size you need.
     */
    public const RESIZE_NOT_AVAILABLE = 'resize_not_available';
    /** 400: outside the range the sandbox's template allows. Nothing changed. */
    public const RESIZE_OUT_OF_RANGE = 'resize_out_of_range';
    /** 409: not possible right now (no room, or created a moment ago). Nothing changed: try again in a minute. */
    public const RESIZE_REFUSED = 'resize_refused';
    /** 409: another resize of the sandbox runs; $workflowId is that resize. */
    public const RESIZE_BUSY = 'resize_busy';
    /** 429: the sandbox has changed size the most times one sandbox can. */
    public const RESIZE_LIMIT_REACHED = 'resize_limit_reached';
    /** 502: the sandbox did not take the new size, and nothing changed. Resizing again is safe. */
    public const RESIZE_FAILED = 'resize_failed';
    /** 502: resized in part: get() shows the size it has, which is what it is billed at. */
    public const RESIZE_INCOMPLETE = 'resize_incomplete';
    /** 502: the resize's answer was lost: get() shows its size; the same size again is safe. */
    public const RESIZE_OUTCOME_UNKNOWN = 'resize_outcome_unknown';
    /** 502: the sandbox's log cannot be read past this since: asking again gets the same answer. */
    public const EVENT_LOG_UNREADABLE = 'event_log_unreadable';
    /** 429: too many of your account's logs are being read at once (at most 2); $retryAfter says when to ask again. */
    public const TOO_MANY_LOG_READS = 'too_many_log_reads';

    // redu's codes for a change of a running sandbox's egress rules: nothing changed in any of them but
    // EGRESS_CHANGE_OUTCOME_UNKNOWN

    /**
     * 409: this platform cannot change a running sandbox's egress rules yet, and nothing changed. The sandbox keeps the
     * rules it was created with: create a sandbox with the rules you need.
     */
    public const EGRESS_CHANGE_UNAVAILABLE = 'egress_change_unavailable';
    /** 409: the sandbox started before its egress rules could be changed while it runs: it keeps them until it ends. */
    public const EGRESS_CHANGE_UNSUPPORTED = 'egress_change_unsupported';
    /** 409: another change of the sandbox's egress rules runs; $workflowId is that change. */
    public const EGRESS_CHANGE_BUSY = 'egress_change_busy';
    /** 502: the change's answer was lost and it may have been made: send the same rules again (get() shows the last confirmed). */
    public const EGRESS_CHANGE_OUTCOME_UNKNOWN = 'egress_change_outcome_unknown';
    /** 409: the sandbox's outbound connections are not filtered, so egress rules would never apply to it. */
    public const EGRESS_NOT_FILTERED = 'egress_not_filtered';
    /** 400: the egress rules were refused as written. */
    public const EGRESS_RULES_REFUSED = 'egress_rules_refused';
    /** 409: another change of the sandbox (a resize, a suspend or a resume) runs: try again in a moment. */
    public const SANDBOX_CHANGING = 'sandbox_changing';

    // redu's codes for volumes at create

    /** 404: a volume of the create is not one of yours. Nothing was made. */
    public const VOLUME_NOT_FOUND = 'volume_not_found';
    /** 409: a volume of the create is attached to something else. Nothing was made. */
    public const VOLUME_IN_USE = 'volume_in_use';
    /** 409: a volume of the create is not ready. Nothing was made. */
    public const VOLUME_NOT_AVAILABLE = 'volume_not_available';
    /** 400: a volume of the create cannot be attached to a sandbox (encrypted, or attachable to several machines). */
    public const VOLUME_UNSUPPORTED = 'volume_unsupported';
    /** 400: the template takes fewer volumes. Nothing was made. */
    public const TOO_MANY_VOLUMES = 'too_many_volumes';
    /** 409: volumes cannot be attached to sandboxes on this platform yet. Nothing was made. */
    public const VOLUMES_UNAVAILABLE = 'volumes_unavailable';
    /** 502: the volumes could not be attached, so no sandbox was made; they stay available. */
    public const VOLUME_ATTACH_FAILED = 'volume_attach_failed';
    /** 409: a sandbox with volumes is not snapshotted, forked or suspended: pause it instead. */
    public const SANDBOX_HAS_VOLUMES = 'sandbox_has_volumes';

    // redu's codes for a sandbox's lifecycle and its spend. A lifecycle change that failed after its idle pause or its
    // cap was changed says so in $details['applied'] (['idle_pause_s' => ['from' => ..., 'to' => ...], 'max_spend' =>
    // [...]]).

    /** 409: another change of the sandbox's lifecycle runs; $workflowId is that change. */
    public const LIFECYCLE_BUSY = 'lifecycle_busy';
    /** 409: a sandbox's idle pause cannot be changed on this platform yet. Nothing changed: leave idlePauseS out. */
    public const IDLE_PAUSE_NOT_CHANGEABLE = 'idle_pause_not_changeable';
    /** 409: the sandbox started before its idle pause could be changed while it lives. Nothing changed: fork it with one. */
    public const IDLE_PAUSE_CHANGE_UNSUPPORTED = 'idle_pause_change_unsupported';
    /** 502: the idle pause may have been changed, but the answer was lost. Sending the same change again is safe. */
    public const IDLE_PAUSE_OUTCOME_UNKNOWN = 'idle_pause_outcome_unknown';
    /** 409: that max_spend is not above what the sandbox has cost so far. Nothing changed. */
    public const MAX_SPEND_BELOW_SPEND = 'max_spend_below_spend';
    /** 503: the sandbox's usage was not reported recently enough to change its max_spend safely. Try again in minutes. */
    public const USAGE_NOT_CURRENT = 'usage_not_current';
    /** 402: the sandbox has reached its own spend cap. */
    public const MAX_SPEND_REACHED = 'max_spend_reached';
    /** 402: the API key's monthly sandbox spend cap has been reached. */
    public const SPEND_CAP_REACHED = 'spend_cap_reached';

    // redu's codes for templates built from container images

    /** 409: another template build of the account runs: one at a time. Nothing was built. */
    public const TEMPLATE_BUILD_IN_PROGRESS = 'template_build_in_progress';
    /** 404: no such template build in the account. */
    public const TEMPLATE_BUILD_NOT_FOUND = 'template_build_not_found';
    /**
     * 429: the account has started as many template builds in the last 24 hours as it can. Not a rate limit of redu's
     * front (rate_limited): the client never sends it again. Try again later.
     */
    public const TEMPLATE_BUILD_RATE_LIMITED = 'template_build_rate_limited';
    /** 400: the build was refused as written (its image, its registry or its size). Nothing was built. */
    public const TEMPLATE_BUILD_REFUSED = 'template_build_refused';
    /** 409: templates cannot be built from container images on this platform yet. Nothing was built. */
    public const TEMPLATE_BUILDS_UNAVAILABLE = 'template_builds_unavailable';
    /** 409: snapshots need the template; $details['snapshots'] names them ([['id' => ..., 'name' => ...]]). Nothing was deleted. */
    public const TEMPLATE_IN_USE = 'template_in_use';
    /** 409: the account holds the most built templates it can, or the most of their size. Nothing was built. */
    public const TEMPLATE_LIMIT_REACHED = 'template_limit_reached';
    /** 409: the account already has a template with that name. Nothing was built. */
    public const TEMPLATE_NAME_TAKEN = 'template_name_taken';

    // redu's codes for secrets bound to hosts:
    // nothing was set in any of them but SECRETS_OUTCOME_UNKNOWN

    /** 409: another change of the sandbox's secrets runs; $workflowId is that change. */
    public const SECRETS_CHANGE_BUSY = 'secrets_change_busy';
    /** 409: secrets bound to hosts are not available on this platform yet. */
    public const SECRETS_UNAVAILABLE = 'secrets_unavailable';
    /** 409: the sandbox started before it could have secrets bound to hosts: create a new one with them. */
    public const SECRETS_UNSUPPORTED = 'secrets_unsupported';
    /** 400: the secrets were refused as written. */
    public const SECRETS_REFUSED = 'secrets_refused';
    /** 409: the sandbox's outbound connections do not pass the platform's egress filter, so secrets could never apply. */
    public const SECRETS_NEED_EGRESS_FILTERING = 'secrets_need_egress_filtering';
    /** 502: the sandbox could not take its secrets. Nothing was set: try again in a moment. */
    public const SECRETS_FAILED = 'secrets_failed';
    /** 502: the secrets may have been changed, but the answer was lost: send the same list again (one change). */
    public const SECRETS_OUTCOME_UNKNOWN = 'secrets_outcome_unknown';

    // redu's codes for SSH and the sessions through the platform

    /** 409: another change of the sandbox's SSH keys runs; $workflowId is that change. */
    public const SSH_KEYS_BUSY = 'ssh_keys_busy';
    /** 409: SSH into sandboxes is not available on this platform yet. Nothing changed. */
    public const SSH_UNAVAILABLE = 'ssh_unavailable';
    /** 409: the sandbox cannot take SSH keys (its template has no SSH server). Nothing changed. */
    public const SSH_UNSUPPORTED = 'ssh_unsupported';
    /** 409: every key was removed while this one was being added, so it was not kept: add it again. */
    public const SSH_KEYS_REVOKED = 'ssh_keys_revoked';
    /** 400: the key was refused: not a plain public key, or the sandbox would hold more than 32. Nothing changed. */
    public const SSH_KEY_REFUSED = 'ssh_key_refused';
    /** 502: the sandbox could not set its SSH server up: try again in a moment. */
    public const SSH_FAILED = 'ssh_failed';
    /** 502: the change of keys may have been made, but its answer was lost: getSsh() shows its keys. */
    public const SSH_OUTCOME_UNKNOWN = 'ssh_outcome_unknown';
    /** 403: the sandbox's own rules refused a terminal or SSH, as they decide commands. Nothing changed. */
    public const DENIED_BY_SANDBOX_RULES = 'denied_by_sandbox_rules';
    /** 409: a terminal for this sandbox is not available on this platform yet (a public sandbox can have the web one). */
    public const TERMINAL_UNAVAILABLE = 'terminal_unavailable';
    /** 409: the sandbox's sessions through the platform cannot be ended on demand yet: they end by themselves. */
    public const SESSIONS_NOT_CLOSABLE = 'sessions_not_closable';
    /** 502: the signal may have been sent to the background command, but its answer was lost: getCommand() shows it. */
    public const COMMAND_STOP_UNCONFIRMED = 'command_stop_unconfirmed';

    // redu's codes for a sandbox with no end (timeout_s 0 at a create or an extend) and for the
    // account's free sandbox, from the API version of 1 Dec 2026

    /** 403: a sandbox with no end (timeout_s 0) needs a card on the account. Nothing was made or changed. */
    public const NO_END_NEEDS_CARD = 'no_end_needs_card';
    /**
     * 503: a sandbox with no end cannot be made or kept right now. No sandbox was kept, and an existing one keeps the end
     * it had: try again in a few minutes, or give timeout_s in seconds and extend it later.
     */
    public const NO_END_UNAVAILABLE = 'no_end_unavailable';
    /**
     * 403: the free sandbox does not take what was asked: a snapshot, another size, diskGb, public, networkId, volumes,
     * maxSpend, or no end (timeout_s 0, at its create or an extend of it). Nothing was made or changed.
     */
    public const FREE_SANDBOX_OPTIONS = 'free_sandbox_options';
    /** 403: the free sandbox is created through the redu MCP only. */
    public const FREE_SANDBOX_MCP_ONLY = 'free_sandbox_mcp_only';
    /** 403: the account has its free sandbox already, and has one at a time: use it, or delete it to make another. */
    public const FREE_SANDBOX_EXISTS = 'free_sandbox_exists';
    /** 409: the account's free sandbox is being created. */
    public const FREE_SANDBOX_CREATING = 'free_sandbox_creating';
    /** 402: the free sandbox's hours for this month are used: a new one can be made from the 1st of the next month (UTC). */
    public const FREE_SANDBOX_HOURS_USED = 'free_sandbox_hours_used';
    /** 403: the free sandbox keeps its size (1 vCPU and 1 GB of memory): it is not resized. */
    public const FREE_SANDBOX_SIZE = 'free_sandbox_size';
    /** 403: the account cannot have a free sandbox now (its setup is not complete). */
    public const FREE_SANDBOX_UNAVAILABLE = 'free_sandbox_unavailable';

    /** What redu's error envelope calls a bare status (its STATUS_CODE_NAMES). */
    public const STATUS_CODE_NAMES = [
        400 => 'bad_request',
        401 => 'unauthorized',
        402 => 'payment_required',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        413 => 'payload_too_large',
        422 => 'validation_error',
        429 => 'rate_limited',
        500 => 'internal_error',
        502 => 'bad_gateway',
        503 => 'service_unavailable',
        504 => 'gateway_timeout',
    ];

    /**
     * @param int $status the HTTP status, or 0 when no answer came back
     * @param string $errorCode redu's stable code, or one of the client's own
     * @param string $message redu's sentence, unchanged
     * @param array<mixed>|null $details the rest of redu's error object: a validation error's issues, a scope
     *                                   error's required_scope and granted_scopes, a lifecycle change's applied, a
     *                                   template's snapshots
     * @param float|null $retryAfter the answer's Retry-After, in seconds
     * @param string|null $workflowId set when the error is how a request that answered 202 ended, or a wait for it,
     *                                and on SNAPSHOT_IN_PROGRESS, RESIZE_BUSY, EGRESS_CHANGE_BUSY, LIFECYCLE_BUSY,
     *                                SECRETS_CHANGE_BUSY and SSH_KEYS_BUSY: the one under way
     * @param Ran|null $ran on errors of exec() and startCommand(): whether running it again is safe
     * @param string|null $idempotencyKey on errors of exec() and startCommand(): the key it was tried under
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $hint = null,
        public readonly ?array $details = null,
        public readonly ?float $retryAfter = null,
        public readonly ?string $workflowId = null,
        public readonly ?Ran $ran = null,
        public readonly ?string $idempotencyKey = null,
        public readonly string $method = '',
        public readonly string $path = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    /** The code of an answer with this status and no envelope: STATUS_CODE_NAMES, else "error". */
    public static function codeForStatus(int $status): string
    {
        return self::STATUS_CODE_NAMES[$status] ?? 'error';
    }

    /** The message with its code and status, as one line: "redu: <message> (<code>, HTTP <status>)". */
    public function summary(): string
    {
        if ($this->status === 0) {
            return sprintf('redu: %s (%s)', $this->getMessage(), $this->errorCode);
        }
        return sprintf('redu: %s (%s, HTTP %d)', $this->getMessage(), $this->errorCode, $this->status);
    }

    /**
     * A copy with some fields changed.
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        $f = [
            'status' => $this->status, 'errorCode' => $this->errorCode, 'message' => $this->getMessage(),
            'hint' => $this->hint, 'details' => $this->details, 'retryAfter' => $this->retryAfter,
            'workflowId' => $this->workflowId, 'ran' => $this->ran, 'idempotencyKey' => $this->idempotencyKey,
            'method' => $this->method, 'path' => $this->path, 'previous' => $this->getPrevious(),
        ];
        foreach ($changes as $k => $v) {
            if (!\array_key_exists($k, $f)) {
                throw new \InvalidArgumentException("redu: no field $k");
            }
            $f[$k] = $v;
        }
        return new self(
            $f['status'], $f['errorCode'], $f['message'], $f['hint'], $f['details'], $f['retryAfter'],
            $f['workflowId'], $f['ran'], $f['idempotencyKey'], $f['method'], $f['path'], $f['previous'],
        );
    }
}
