<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests\Fake;

/**
 * A redu that answers /v1/sandboxes as the redu API does, for the tests. It is a PHP port of redu-sandbox-sdk-go
 * fake_test.go (itself a port of redu-sandbox-sdk-ts test/fake-redu.ts). Its answers follow the redu API as of
 * 1 Dec 2026: each route with its checks in their order, the shapes of its answers, its error codes, messages and
 * hints, and the requests that answer 202 and are read again until they end. Files and background commands answer as
 * the sandbox service's own API does, since redu forwards those. Memory sizes start at 1024 MB.
 *
 * It runs under PHP's built-in server (router.php), one request at a time, and keeps its whole state in one
 * JSON file between requests, so the tests can set it up and read it back (FakeServer). What it does NOT model:
 * how the platform runs a request (a request is "running" for a number of reads the test chooses), the sandbox
 * service, billing gates other than an injected answer, and the real wait of about 40 s (a 202 comes at once).
 */
final class FakeRedu
{
    public const KEY_OK = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    public const KEY_OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    public const KEY_STAR = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    public const KEY_CLOSED = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    public const KEY_NOPE = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    public const TOKEN_OK = 'session-token-of-p1';

    public const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    private const EXEC_RERUN = 'A command is sent to its sandbox within 30 seconds of its request or never, '
        . 'and one already sent may still start later: check its effects with another command before running it again.';
    private const KEYED_RAN_NOTHING_HINT = 'Nothing ran, so it is safe to run it again with a new Idempotency-Key: this key keeps this answer for about a day.';
    private const RAN_NOTHING = ['sandbox_not_found', 'sandbox_not_running', 'sandbox_busy', 'sandboxes_unavailable', 'exec_not_started', 'sandbox_request_failed'];
    private const SIGNAL_NUMBERS = ['TERM' => 15, 'KILL' => 9, 'INT' => 2, 'HUP' => 1, 'QUIT' => 3, 'USR1' => 10, 'USR2' => 12];
    /** The most a finite timeout_s asks at once (365 days). */
    private const LIFETIME_CEILING_S = 365 * 86400;
    /** The longest life for an account with no card, whatever the platform's setting. */
    private const NO_CARD_LIFETIME_S = 30 * 86400;
    /** Why no end is refused for a sandbox with volumes */
    private const NO_END_WITH_VOLUMES_TEXT = 'timeout_s 0 (a sandbox with no end) cannot be given to a sandbox with volumes attached: give timeout_s in seconds instead.';
    /** The free sandbox's size and its hours a calendar month */
    private const FREE_SIZE = ['vcpus' => 1, 'memory_mb' => 1024];
    private const FREE_HOURS = 50;
    /** The card hint of the free sandbox's refusals */
    private const CARD_HINT = 'connect a payment method on the console billing page (/category/user/payment) to create paid sandboxes';
    private const TERMINAL_NOTE = 'Open the url in a browser and sign in with username and password: a root shell in the sandbox. '
        . 'The password is shown only now and is not kept anywhere: to get a new one, open the terminal again (the old one stops working, the url stays). '
        . 'Anyone with the url and the password has the shell. DELETE /v1/sandboxes/:id/terminal closes it.';
    private const CLOSE_NOTE = [
        'stopped' => 'The terminal was running and is stopped. Its public name is removed, so its url no longer answers.',
        'none' => 'No terminal was running in the sandbox, so none was stopped. Its public name for port 7681, if it had one, is removed.',
        'not_stopped' => 'The terminal could NOT be stopped: the sandbox is paused or not running, or the stop failed. Its public name is removed, so its url no longer answers, but the terminal may run again with its old password when the sandbox runs.',
    ];
    private const CLOSE_HINT = 'Close it again once the sandbox runs (GET /v1/sandboxes/:id shows its status), or delete the sandbox: that ends the terminal for certain.';

    /** The sandbox answers and the controller's own refusals, the ones the fake answers with. */
    public const A = [
        'not_found' => [404, 'sandbox_not_found', 'No such sandbox in your account.', 'GET /v1/sandboxes lists your sandboxes. A sandbox is deleted by itself when its timeout_s runs out.'],
        'template_not_found' => [400, 'template_not_found', 'No such sandbox template.', 'GET /v1/sandboxes/templates lists the templates you can use.'],
        'not_running' => [409, 'sandbox_not_running', 'The sandbox is not running.', 'GET /v1/sandboxes/:id shows its status. Create a new sandbox if this one has ended.'],
        'quota' => [409, 'quota_exceeded', 'Your account has reached its sandbox limits (sandboxes, vCPUs, memory or disk).', 'Delete a sandbox you no longer need (DELETE /v1/sandboxes/:id), then try again.'],
        'busy' => [429, 'sandbox_busy', 'Too many commands are running in your sandboxes at once.', 'Retry in a moment, or run fewer commands at the same time.'],
        'outcome_unknown' => [502, 'exec_outcome_unknown', 'The command may have run, or may still run, but its result was lost.', self::EXEC_RERUN],
        'not_started' => [503, 'exec_not_started', 'The command was not run: it was never sent to its sandbox.', 'Nothing ran, so it is safe to run it again. If this keeps happening, try again in a few minutes.'],
        'result_lost' => [502, 'exec_result_lost', 'The command ran, but the sandbox could not return its result.', 'It ran: check its effects with another command before running it again.'],
        'not_public' => [409, 'sandbox_not_public', 'This sandbox cannot have a public name: it was created without "public": true.', 'Create a sandbox with "public": true (POST /v1/sandboxes), then give it a name with POST /v1/sandboxes/:id/dns.'],
        'ending' => [409, 'sandbox_ending', 'The sandbox is being deleted or has ended, so it cannot have a new public name.', 'Create a new public sandbox (POST /v1/sandboxes with "public": true) and name that one.'],
        'failed' => [500, 'sandbox_request_failed', 'The sandbox request failed.', 'Try again in a moment. If it keeps failing, write to support@redu.cloud.'],
        'terminal_not_started' => [502, 'terminal_not_started', 'The terminal did not start in the sandbox.', ''],
        'deleting' => [409, 'sandbox_deleting', 'The sandbox is being deleted.', 'GET /v1/sandboxes/:id shows it until it is gone.'],
        'suspended' => [409, 'sandbox_suspended', 'The sandbox is suspended to disk, so it cannot be paused.', 'It is not charged for memory while suspended. POST /v1/sandboxes/:id/resume runs it again.'],
        'cannot_suspend' => [409, 'sandbox_cannot_suspend', 'The sandbox cannot be suspended right now.', 'A command or a file transfer may be running in it, it may be changing state, or it was created a moment ago: try again in a minute. If it keeps answering this, it cannot be suspended: pause it instead (POST /v1/sandboxes/:id/pause).'],
        'resume_unavailable' => [409, 'sandbox_resume_unavailable', 'The sandbox cannot be resumed right now. It stays suspended, with its memory and files kept.', 'Try again in a few minutes.'],
        'file_not_found' => [404, 'file_not_found', 'No such file in the sandbox.', ''],
        'command_not_found' => [404, 'command_not_found', 'No such command in this sandbox.', 'GET /v1/sandboxes/:id/commands lists the running commands and the last 32 that ended.'],
        'commands_busy' => [429, 'sandbox_busy', '16 commands are running in this sandbox already.', 'Wait for one to end, or stop one (DELETE /v1/sandboxes/:id/commands/:command_id).'],
        'request_not_found' => [404, 'sandbox_request_not_found', 'No such sandbox request in your account.', 'Use the workflow_id that a create or a delete answered with 202.'],
        'key_reused' => [409, 'idempotency_key_reused', 'This Idempotency-Key was already used for a different command.', 'Send a new Idempotency-Key with each new command. A retry repeats its first request exactly: the same sandbox, command and options.'],
        'port_named' => [409, 'port_already_named', 'That port of the sandbox already has a public name, or one is being added.', 'GET /v1/sandboxes/:id lists its names (dns). Remove one with DELETE /v1/sandboxes/:id/dns/:dns_id.'],
        'name_not_found' => [404, 'sandbox_dns_not_found', 'No such public name on this sandbox.', 'GET /v1/sandboxes/:id lists its names (dns), each with its id.'],
        'max_spend' => [402, 'max_spend_reached', 'The sandbox has reached its own spend cap.', ''],
        // snapshots, a create from a snapshot, and forks
        'snapshot_not_found' => [404, 'snapshot_not_found', 'No such snapshot in your account.', 'GET /v1/sandboxes/snapshots lists your snapshots.'],
        'snapshot_limit' => [409, 'snapshot_limit_reached', 'Your account holds the most snapshots it can.', 'Delete a snapshot you no longer need (DELETE /v1/sandboxes/snapshots/:snapshot_id), then take this one again.'],
        'snapshot_busy' => [409, 'sandbox_busy_for_snapshot', 'A snapshot cannot be taken while a command runs in the sandbox.', 'Take it when its commands and file transfers have ended (GET /v1/sandboxes/:id/commands lists the ones in the background). Nothing was taken.'],
        'snapshot_not_possible' => [409, 'snapshot_not_possible', 'This sandbox cannot be snapshotted now: it is not running, or its template does not support snapshots.', 'A snapshot is taken of a running or paused sandbox: resume a suspended one first (POST /v1/sandboxes/:id/resume). GET /v1/sandboxes/:id shows its status.'],
        'snapshot_not_taken' => [503, 'snapshot_not_taken', 'The snapshot was not taken. Nothing was kept.', 'It is safe to try again.'],
        'snapshot_outcome_unknown' => [503, 'snapshot_outcome_unknown', 'The snapshot may have been taken, but its answer was lost and it could not be confirmed.', "Wait a few minutes before you take another. If it was taken, it counts against your account's snapshot limit without being listed: if snapshot_limit_reached answers while fewer snapshots are listed, write to support@redu.cloud."],
        'snapshot_unavailable' => [409, 'snapshot_unavailable', 'That snapshot cannot be used now: it is being taken, deleted, or failed.', 'GET /v1/sandboxes/snapshots shows its status: a sandbox is created from an available one.'],
        'snapshot_server_unavailable' => [503, 'snapshot_server_unavailable', 'The server that keeps this snapshot cannot start a sandbox from it right now.', 'Nothing was made. Try again in a few minutes, or create the sandbox from a template.'],
        'snapshot_deleting' => [409, 'snapshot_deleting', 'The snapshot is being taken or deleted right now.', 'Try again in a minute. GET /v1/sandboxes/snapshots shows its status.'],
        'fork_not_now' => [409, 'fork_not_now', 'The sandbox cannot be copied right now: a command or a file transfer is running in it.', 'Fork it again once that has ended: a sandbox is copied between commands.'],
        'fork_unsupported' => [409, 'fork_unsupported', 'This sandbox cannot be copied.', 'Its template does not take copies, or no longer takes new sandboxes. Create a new sandbox from GET /v1/sandboxes/templates.'],
        'fork_no_room' => [503, 'fork_no_room', 'There is no room for a copy of this sandbox right now.', 'A copy starts on the same machine as its sandbox, which is full at the moment. Try again in a few minutes, or create a new sandbox.'],
        // a create's network, a resize
        'network_not_found' => [404, 'network_not_found', 'No such private network in your account.', 'GET /v1/private_networks lists your private networks: give the id of one of them as network_id. Nothing was made.'],
        'resize_not_available' => [409, 'resize_not_available', 'This sandbox cannot be resized: its template does not allow resizing. Nothing changed.', 'Its size was set when it was created: create a new sandbox at the size you need.'],
        'resize_busy' => [409, 'resize_busy', 'This sandbox is being resized already.', 'Wait for it (GET /v1/sandboxes/requests/sandbox-resize-<id>), then try again.'],
        'resize_out_of_range' => [400, 'resize_out_of_range', 'That size is outside what this sandbox can be resized to. Nothing changed.', 'Its template sets the range: vCPUs from 1 up to a maximum, memory from a floor up to a maximum in 2 MB steps.'],
        // a change of egress rules
        'egress_change_unavailable' => [409, 'egress_change_unavailable', "A sandbox's egress rules cannot be changed while it runs on this platform yet: that needs a platform update. Nothing changed.", 'The sandbox keeps the rules it was created with. To use other rules now, create a sandbox with them (POST /v1/sandboxes with "egress").'],
        'egress_change_busy' => [409, 'egress_change_busy', "A change of this sandbox's egress rules is already under way.", 'Wait for it, then send yours again.'],
        'egress_ending' => [409, 'sandbox_ending', 'The sandbox is being deleted or has ended, so its egress rules cannot be changed.', 'Create a new sandbox with the egress rules you need (POST /v1/sandboxes with "egress").'],
        'egress_suspended' => [409, 'sandbox_suspended', 'The sandbox is suspended to disk, so its egress rules cannot be changed now. Nothing changed.', 'Resume it (POST /v1/sandboxes/:id/resume), then change them.'],
        // volumes at create
        'volume_not_found' => [404, 'volume_not_found', 'No such volume in your account.', 'GET /v1/volumes/list lists your volumes. Nothing was made.'],
        'volume_in_use' => [409, 'volume_in_use', 'That volume is attached to something else.', 'Detach it first, or give another volume. Nothing was made.'],
        'volumes_unavailable' => [409, 'volumes_unavailable', 'Volumes cannot be attached to sandboxes yet.', 'Create the sandbox without volumes, and copy files in with PUT /v1/sandboxes/:id/files. Nothing was made.'],
        // a lifecycle, ended sandboxes, template builds, secrets, SSH
        'idle_pause_not_changeable' => [409, 'idle_pause_not_changeable', "A sandbox's idle pause cannot be changed while it lives on this platform yet: that needs a platform update. Nothing changed.", 'Leave idle_pause_s out to change the rest. For another idle pause now, create a sandbox with it (POST /v1/sandboxes with "idle_pause_s"), or fork this one with it (POST /v1/sandboxes/:id/fork with "idle_pause_s").'],
        'idle_pause_outcome_unknown' => [502, 'idle_pause_outcome_unknown', 'The idle pause may have been changed, but the answer was lost.', 'Send the same change again: it is safe. GET /v1/sandboxes/:id/lifecycle shows the idle pause the sandbox has.'],
        'max_spend_below_spend' => [409, 'max_spend_below_spend', 'That max_spend is not above what the sandbox has cost so far, with a small margin for the usage not yet reported, so it would be deleted at once. Nothing changed.', 'GET /v1/sandboxes/:id/lifecycle shows its spend: give a max_spend comfortably above it, or null for no cap. To stop the sandbox now, delete it (DELETE /v1/sandboxes/:id).'],
        'ended_not_found' => [404, 'sandbox_not_found', 'No sandbox of your account by this id ended in the last 7 days.', 'GET /v1/sandboxes?state=ended lists the sandboxes that ended in the last 7 days; GET /v1/sandboxes lists the live ones.'],
        'template_build_in_progress' => [409, 'template_build_in_progress', 'Another template build of your account is still running: one runs at a time. Nothing was built.', 'GET /v1/sandboxes/templates/builds shows it: wait for it to finish, or cancel it (DELETE /v1/sandboxes/templates/builds/:build_id), then build again.'],
        'template_name_taken' => [409, 'template_name_taken', 'Your account already has a template with that name. Nothing was built.', 'Pick another name, or delete that template first (DELETE /v1/sandboxes/templates/:template_id).'],
        'template_build_rate_limited' => [429, 'template_build_rate_limited', 'Your account has started as many template builds in the last 24 hours as it can. Nothing was started.', 'Try again later: builds started in the last 24 hours count, finished, failed or cancelled.'],
        'template_build_not_found' => [404, 'template_build_not_found', 'No such template build in your account.', 'GET /v1/sandboxes/templates/builds lists your builds.'],
        'private_template_not_found' => [404, 'template_not_found', 'No such template of yours: only a template your account built can be deleted.', 'GET /v1/sandboxes/templates/builds lists your builds, each with the template_id of the template it made.'],
        'template_in_use' => [409, 'template_in_use', 'Snapshots of your account were made from sandboxes of this template, and need it. Nothing was deleted.', 'Delete those snapshots first (DELETE /v1/sandboxes/snapshots/:snapshot_id; snapshots names them), then delete the template.'],
        'secrets_unsupported' => [409, 'secrets_unsupported', 'This sandbox started before it could have secrets bound to hosts. Nothing was set.', 'Create a new sandbox with its secrets (POST /v1/sandboxes with "secrets").'],
        'secrets_outcome_unknown' => [502, 'secrets_outcome_unknown', "The sandbox's secrets may have been changed, but the answer was lost.", 'Send the same secrets again: the same list twice is one change. GET /v1/sandboxes/:id lists the names it has.'],
        'ssh_unavailable' => [409, 'ssh_unavailable', 'SSH into sandboxes is not available on this platform yet. Nothing changed.', 'Run commands with POST /v1/sandboxes/:id/exec, or open a terminal with POST /v1/sandboxes/:id/terminal.'],
        'ssh_unsupported' => [409, 'ssh_unsupported', 'This sandbox cannot take SSH keys: its template has no SSH server, or the machine it runs on cannot set keys yet. Nothing changed.', 'Open a terminal instead (POST /v1/sandboxes/:id/terminal), or create a sandbox from a template with an SSH server (openssh-server).'],
        'ssh_outcome_unknown' => [502, 'ssh_outcome_unknown', "The change of the sandbox's SSH keys may have been made, but the answer was lost.", 'GET /v1/sandboxes/:id/ssh shows its keys: make the change again if it is not there.'],
        // 1 Dec 2026: a sandbox with no end and the account's free sandbox
        'no_end_needs_card' => [403, 'no_end_needs_card', 'A sandbox with no end (timeout_s 0) needs a card on the account. Nothing was made or changed.', 'Add a payment method on the console billing page (/category/user/payment), or give timeout_s in seconds: a sandbox of an account with no card lives at most 30 days.'],
        'no_end_unavailable' => [503, 'no_end_unavailable', 'A sandbox with no end cannot be made or kept right now. No sandbox was kept, and an existing one keeps the end it had.', 'Try again in a few minutes, or give timeout_s in seconds instead (GET /v1/sandboxes/limits says how long) and extend it later.'],
        'free_no_end' => [403, 'free_sandbox_options', 'The free sandbox takes no end (timeout_s 0): it lives at most 30 days after its create, and its hours are limited each month. Nothing was changed.', 'Give timeout_s in seconds, 60 to 2592000; a paid sandbox can have no end where the platform offers it.'],
        'free_sandbox_options' => [403, 'free_sandbox_options', "The free sandbox is 1 vCPU and 1 GB of memory, made from a template with its template's disk: it takes no snapshot, other vcpus or memory_mb, disk_gb, public, network_id, volumes or max_spend, and no end (timeout_s 0).", 'Leave those out (or ask vcpus 1 and memory_mb 1024); or ' . self::CARD_HINT . ', of any size.'],
        'free_no_max_spend' => [403, 'free_sandbox_options', 'The free sandbox costs nothing, so it takes no max_spend.', 'Leave max_spend out; its hours are limited instead (GET /v1/sandboxes/limits free_sandbox).'],
        'free_sandbox_mcp_only' => [403, 'free_sandbox_mcp_only', 'The free sandbox is created through the redu MCP only.', 'Ask your agent to create it with the redu MCP (create_sandbox), or ' . self::CARD_HINT . '.'],
        'free_sandbox_size' => [403, 'free_sandbox_size', 'The free sandbox stays at 1 vCPU and 1 GB of memory.', 'Create a paid sandbox of the size you need (it needs a payment method on the account), or fork this one into a paid copy.'],
        'free_sandbox_unavailable' => [403, 'free_sandbox_unavailable', 'This account has no free sandbox: its setup is not complete.', "Complete the account's setup, then try again."],
    ];

    /**
     * Volumes of p1's for a create's volumes: every other well-formed id is one of its available volumes, this one is
     * not in its account, and this one is attached to something else.
     */
    public const MISSING_VOLUME = '44444444-4444-4444-8444-444444444444';
    public const BUSY_VOLUME = '55555555-5555-4555-8555-555555555555';

    /** A private network of p1's (GET /v1/private_networks), for a create's network_id. */
    public const NETWORK_ID = '22222222-2222-4222-8222-222222222222';

    /** The most snapshots a project holds (the sandbox service's max_snapshots_per_project). */
    public const SNAPSHOT_LIMIT = 10;

    /** @var array<string, mixed> */
    public array $s;

    /** @var array{0: int, 1: string, 2: string, 3: array<string, string>}|null status, content type, body, headers */
    private ?array $resp = null;
    private ?string $who = null;
    private string $idemKey = '';
    /** @var array<string, mixed>|list<mixed>|null */
    private mixed $body = null;
    private string $raw = '';
    /** @var array<string, string> */
    private array $query = [];
    /** @var array<string, string> */
    private array $headers = [];

    /** @param array<string, mixed> $state */
    public function __construct(array $state)
    {
        $this->s = $state;
    }

    /** @return array<string, mixed> */
    public static function initialState(): array
    {
        $p1 = ['project' => 'p1', 'scopes' => ['sandbox:*'], 'allowed' => true];
        return [
            'accounts' => [
                self::KEY_OK => $p1,
                self::KEY_OTHER => ['project' => 'p2', 'scopes' => ['sandbox:*'], 'allowed' => true],
                self::KEY_STAR => ['project' => 'p1', 'scopes' => ['*'], 'allowed' => true],
                self::KEY_CLOSED => ['project' => 'p3', 'scopes' => ['sandbox:*'], 'allowed' => false],
            ],
            'tokens' => [self::TOKEN_OK => $p1],
            'templates' => [
                ['id' => '7d1b2a40-0000-4000-8000-000000000001', 'name' => 'ubuntu-node', 'vcpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 10],
                ['id' => '7d1b2a40-0000-4000-8000-000000000002', 'name' => 'python', 'vcpus' => 2, 'memory_mb' => 2048, 'disk_gb' => 20],
            ],
            'spendCaps' => true,
            'rows' => [],
            'workflows' => [],
            'runs' => [],
            'runsStarted' => 0,
            'execPlans' => [],
            'startRuns' => [],
            'startPlans' => [],
            'commands' => [],
            'commandOrder' => [],
            'commandScripts' => [],
            'commandsStarted' => 0,
            'maxOutputBytes' => 65536,
            'keepBytes' => 1048576,
            'files' => [],
            'fileReadMax' => 8 * 1024 * 1024,
            'unknownSize' => false,
            'pending' => ['create' => 0, 'delete' => 0, 'dnsAdd' => 0, 'dnsRemove' => 0, 'templates' => 0, 'list' => 0, 'get' => 0, 'termOpen' => 0, 'termClose' => 0, 'extend' => 0, 'state' => 0,
                'snapshot' => 0, 'snapshotDelete' => 0, 'fork' => 0, 'snapshots' => 0, 'snapshotGet' => 0, 'egressLog' => 0,
                'resize' => 0, 'auditLog' => 0, 'egress' => 0,
                // the API of 27 Nov 2026: how many reads the next change of each kind stays running for, and the reads
                // that answer 202 first; sessions: how many 202s the next session opens answer before one is ready
                'lifecycle' => 0, 'lifecycleRead' => 0, 'limits' => 0, 'secrets' => 0, 'ssh' => 0, 'sshRead' => 0,
                'build' => 0, 'templateDelete' => 0, 'sessions' => 0],
            // the API of 27 Nov 2026: how the next change of each kind ends (at once, or at its request's end), an
            // answer of A with its extra fields at [4]; else it succeeds
            'nextChangeFailure' => ['lifecycle' => null, 'secrets' => null, 'ssh' => null, 'build' => null],
            'idlePauseChangeable' => true,
            // the account's limits as the identity service has them
            'limitsOf' => ['sandboxes' => 10, 'vcpus' => 16, 'memory_mb' => 32768, 'disk_gb' => 100],
            // sandboxes that ended, by id: {sb: as redu's record keeps it, project}
            'ended' => [],
            // template builds, by id: {build, project, log}; and the templates they made, by id: {project, name, snapshots}
            'builds' => [],
            'privateTemplates' => [],
            // a read of a running build finishes it (done), for the README's loop
            'buildFinishesOnRead' => false,
            // whether the platform offers sessions through its websocket (SANDBOX_WSPROXY_URL): terminals for any sandbox, SSH
            'streams' => false,
            // the one-time tokens handed out, in order, and the sessions still open (a close of the terminal ends them)
            'sessionTokens' => [],
            'openSessions' => [],
            'resizeOffered' => true,
            'egressChangeOffered' => true,
            'volumesOffered' => true,
            'connectionsClosed' => 0,
            // each sandbox's audit log: {seq, kind, text} (a record's own text, answered as it is) or {seq, kind,
            // withheld} (a record answered withheld); a read scans at most auditScanMax records after its since
            'auditRecords' => [],
            'auditScanMax' => 3000,
            // the audit log every sandbox a create makes starts with (records' texts, or withheld records)
            'auditSeed' => [],
            // snapshots by id: {snap: the snapshot as the API answers it, project, deleted}
            'snapshots' => [],
            'snapshotsTaken' => 0,
            'forksMade' => 0,
            'nextSnapshotFailure' => null,
            'nextForkFailure' => null,
            'snapshotServerDown' => false,
            // each sandbox's event log: records {seq, event} (a connection event as the API answers it) or {seq,
            // event: null} (a record of another kind, a command's, which the log route skips); a read scans at most
            // egressScanMax records after its since (the activity reads at most 3 pages of 1000)
            'egressRecords' => [],
            'egressScanMax' => 3000,
            // 1 Dec 2026: the projects whose account has a card (billing tier carded); the platform's longest life in days
            // (30 unless raised, 365 at most), or 0: no cap, and a sandbox with
            // no end (timeout_s 0) offered to an account with a card; and whether the next ask for no end answers 503
            // no_end_unavailable
            'cards' => ['p1'],
            'maxLifetimeDays' => 30,
            'noEndDown' => false,
            // the free sandbox: whether a create carries the redu MCP's signature (this client's never
            // does), why the account cannot have its free sandbox now (an answer of A, or null), the hours its account has
            // used this month, and whether another free create of the account is under way
            'mcpSigned' => false,
            'freeRefusal' => null,
            'freeHoursUsed' => 0,
            'freeCreating' => false,
            // whether GET /v1/sandboxes/limits carries max_lifetime_s and no_end, and free_sandbox (an API from before has
            // neither)
            'limitsLifetime' => true,
            'limitsFree' => true,
            'nextCreateFailure' => null,
            'nextTerminalFailure' => null,
            'cannotSuspend' => false,
            'resumeUnavailable' => false,
            'idem' => [],
            'injections' => [],
            'seen' => [],
            'nextNameId' => 1,
            'passwords' => [],
        ];
    }

    public static function uuid(): string
    {
        $h = bin2hex(random_bytes(16));
        $h[12] = '4';
        $h[16] = 'a';
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    public static function now(int $plus = 0): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() + $plus);
    }

    /**
     * Answers one request. Returns [status, content type, body, headers], and how long to wait before answering.
     *
     * @param array<string, string> $headers lower-case names
     *
     * @return array{0: int, 1: string, 2: string, 3: array<string, string>, 4: int}
     */
    public function handle(string $method, string $uri, array $headers, string $raw): array
    {
        $parts = parse_url($uri);
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $q);
        $this->query = array_map('strval', array_filter($q, 'is_string'));
        $this->headers = $headers;
        $this->raw = $raw;
        $this->s['seen'][] = [
            'method' => $method, 'path' => $path, 'query' => $parts['query'] ?? '',
            'headers' => array_intersect_key($headers, array_flip(['idempotency-key', 'authorization', 'range', 'content-type', 'accept', 'user-agent', 'content-length'])),
            // a long body, or one that is not UTF-8 (a file's bytes), is kept as its hash, which JSON can hold
            'body' => \strlen($raw) <= 4096 && preg_match('//u', $raw) === 1 ? $raw : 'sha256:' . hash('sha256', $raw),
            'length' => \strlen($raw),
        ];

        $inj = null;
        foreach ($this->s['injections'] as $i => $x) {
            if ($x['times'] > 0 && (($x['method'] ?? null) === null || $x['method'] === $method) && (($x['path'] ?? null) === null || preg_match($x['path'], $path) === 1)) {
                $inj = $x;
                $this->s['injections'][$i]['times']--;
                break;
            }
        }
        $delay = (int) ($inj['delayMs'] ?? 0);
        if ($inj !== null && isset($inj['respond']) && !($inj['after'] ?? false)) {
            return [...$this->injected($inj['respond']), $delay];
        }

        $this->route($method, $path);
        $out = $this->resp ?? [500, 'text/plain', 'the fake answered nothing', []];
        if ($inj !== null && isset($inj['respond']) && ($inj['after'] ?? false)) {
            // the route ran (its effects happened), and a proxy garbled its answer
            return [...$this->injected($inj['respond']), $delay];
        }
        return [...$out, $delay];
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array{0: int, 1: string, 2: string, 3: array<string, string>}
     */
    private function injected(array $r): array
    {
        $body = $r['body'] ?? '';
        $type = $r['contentType'] ?? 'application/json';
        if (!\is_string($body)) {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        return [(int) $r['status'], $type, $body, $r['headers'] ?? []];
    }

    // -- answers -------------------------------------------------------------------------------------------

    private function send(int $status, mixed $v, array $headers = []): void
    {
        if ($status === 204) {
            $this->resp = [204, '', '', $headers];
            return;
        }
        $this->resp = [$status, 'application/json; charset=utf-8', json_encode($v, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), $headers];
    }

    private function bytes(int $status, string $data, array $headers = []): void
    {
        $this->resp = [$status, 'application/octet-stream', $data, $headers];
    }

    /**
     * An answer of A; [4], when there, holds the error's fields beyond code, message and hint (a template delete's
     * snapshots, a lifecycle change's applied).
     *
     * @param array{0: int, 1: string, 2: string, 3: string, 4?: array<string, mixed>} $a
     */
    private function answer(array $a, ?string $hint = null): void
    {
        $e = ['code' => $a[1], 'message' => $a[2]];
        $h = $hint ?? $a[3];
        if ($h !== '') {
            $e['hint'] = $h;
        }
        $this->send($a[0], ['error' => $e + ($a[4] ?? [])]);
    }

    private function validationError(string $message, string|int ...$path): void
    {
        // 400 validation_error with the zod issues
        $this->send(400, ['error' => ['code' => 'validation_error', 'message' => 'Invalid request body', 'hint' => 'Fix the listed fields and retry.',
            'details' => [['path' => $path, 'message' => $message]]]]);
    }

    private static function pending(string $wf, string $shows): array
    {
        return ['status' => 'pending', 'workflow_id' => $wf, 'message' => 'Still running. ' . $shows];
    }

    private static function requestPath(string $wf): string
    {
        return '/v1/sandboxes/requests/' . $wf;
    }

    // -- routing -------------------------------------------------------------------------------------------

    private function route(string $method, string $path): void
    {
        $octet = str_starts_with(strtolower($this->headers['content-type'] ?? ''), 'application/octet-stream');
        $this->body = null;
        if ($this->raw !== '' && !$octet) {
            $this->body = json_decode($this->raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->send(400, ['error' => ['code' => 'bad_json', 'message' => 'The request body is not valid JSON.']]);
                return;
            }
        }
        // auth, as the API checks it: the API key (x-api-key, else "Authorization: Bearer <64 hex>") or token, the
        // key's scopes, then each route's own check
        $auth = $this->headers['authorization'] ?? '';
        $bearer = str_starts_with(strtolower($auth), 'bearer ') ? trim(substr($auth, 7)) : '';
        $key = $this->headers['x-api-key'] ?? '';
        if ($key === '' && preg_match('/^[0-9a-f]{64}$/i', $bearer) === 1) {
            $key = $bearer;
        }
        if ($path === '/v1/capabilities' && $method === 'GET') {
            $who = $this->s['accounts'][$key] ?? $this->s['tokens'][$bearer] ?? null;
            $sb = ['enabled' => false];
            if ($who !== null && $who['allowed']) {
                $sb = ['enabled' => true, 'routes' => ['GET /v1/sandboxes']];
            }
            $this->send(200, ['service' => 'redu.cloud', 'base_url' => '/v1', 'sandboxes' => $sb]);
            return;
        }
        if ($key !== '') {
            $who = $this->s['accounts'][$key] ?? null;
            if ($who === null) {
                // res.status(401).json({ error: "Invalid API Key" }): a bare string
                $this->send(401, ['error' => 'Invalid API Key']);
                return;
            }
            if (!\in_array('sandbox:*', $who['scopes'], true)) {
                $this->send(403, ['error' => [
                    'code' => 'insufficient_scope', 'message' => "This API key lacks the 'sandbox:list' scope required for this request.",
                    'required_scope' => 'sandbox:list', 'granted_scopes' => $who['scopes'],
                    'hint' => "Sandboxes are a preview open to some accounts only, and need a key granted 'sandbox:list' or 'sandbox:*': a full-access '*' key does not include them.",
                ]]);
                return;
            }
        } else {
            $who = $this->s['tokens'][$bearer] ?? null;
            if ($who === null) {
                // a refused session token: a plain-text 403 from the auth layer
                $this->resp = [403, 'text/plain', 'Access denied', []];
                return;
            }
        }
        if (!str_starts_with($path, '/v1/sandboxes')) {
            $this->send(404, ['error' => ['code' => 'not_found', 'message' => 'Not found']]);
            return;
        }
        if (!$who['allowed']) {
            $this->send(403, ['error' => ['code' => 'sandboxes_not_available', 'message' => 'Sandboxes are not available for this account yet.']]);
            return;
        }
        $this->who = $who['project'];
        $this->idemKey = $this->headers['idempotency-key'] ?? '';
        $rest = trim(substr($path, \strlen('/v1/sandboxes')), '/');
        $p = $rest === '' ? [] : array_map('rawurldecode', explode('/', $rest));
        $n = \count($p);

        // the first 2xx answer of a keyed POST is kept for the key and the credential
        // (exec and commands keep their own runs, as the controller does)
        $replayable = $method === 'POST' && $this->idemKey !== '' && !($n === 2 && \in_array($p[1], ['exec', 'commands'], true));
        $slot = $this->who . '|' . $this->idemKey;
        if ($replayable && isset($this->s['idem'][$slot])) {
            $this->resp = $this->s['idem'][$slot];
            return;
        }

        match (true) {
            // /limits, /templates/builds and /templates/:template_id before /:id
            $method === 'GET' && $n === 1 && $p[0] === 'limits' => $this->getLimits(),
            $method === 'POST' && $n === 2 && $p[0] === 'templates' && $p[1] === 'builds' => $this->postBuild(),
            $method === 'GET' && $n === 2 && $p[0] === 'templates' && $p[1] === 'builds' => $this->getBuilds(),
            $method === 'GET' && $n === 3 && $p[0] === 'templates' && $p[1] === 'builds' => $this->getBuild($p[2]),
            $method === 'DELETE' && $n === 3 && $p[0] === 'templates' && $p[1] === 'builds' => $this->deleteBuild($p[2]),
            $method === 'DELETE' && $n === 2 && $p[0] === 'templates' => $this->deletePrivateTemplate($p[1]),
            $method === 'GET' && $n === 2 && $p[1] === 'lifecycle' => $this->getLifecycle($p[0]),
            $method === 'PUT' && $n === 2 && $p[1] === 'lifecycle' => $this->putLifecycle($p[0]),
            ($method === 'PUT' || $method === 'DELETE') && $n === 2 && $p[1] === 'secrets' => $this->changeSecrets($p[0], $method),
            $method === 'GET' && $n === 2 && $p[1] === 'ssh' => $this->getSsh($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'ssh' => $this->postSsh($p[0]),
            ($method === 'POST' || $method === 'DELETE') && $n === 3 && $p[1] === 'ssh' && $p[2] === 'keys' => $this->changeSshKeys($p[0], $method),
            $method === 'GET' && $n === 1 && $p[0] === 'templates' => $this->getTemplates(),
            // /snapshots before /:id, as the API registers them
            $method === 'GET' && $n === 1 && $p[0] === 'snapshots' => $this->getSnapshots(),
            $method === 'GET' && $n === 2 && $p[0] === 'snapshots' => $this->getSnapshot($p[1]),
            $method === 'DELETE' && $n === 2 && $p[0] === 'snapshots' => $this->deleteSnapshot($p[1]),
            $method === 'GET' && $n === 2 && $p[0] === 'requests' => $this->getRequest($p[1]),
            $method === 'GET' && $n === 0 => $this->getList(),
            $method === 'POST' && $n === 0 => $this->postCreate(),
            $method === 'GET' && $n === 1 => $this->getOne($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'snapshots' => $this->postSnapshot($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'fork' => $this->postFork($p[0]),
            $method === 'GET' && $n === 3 && $p[1] === 'egress' && $p[2] === 'log' => $this->getEgressLog($p[0]),
            $method === 'GET' && $n === 2 && $p[1] === 'audit' => $this->getAuditLog($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'resize' => $this->postResize($p[0]),
            $method === 'PUT' && $n === 2 && $p[1] === 'egress' => $this->putEgress($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'exec' => $this->postExec($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'dns' => $this->postDns($p[0]),
            $method === 'DELETE' && $n === 3 && $p[1] === 'dns' => $this->deleteDns($p[0], $p[2]),
            $method === 'POST' && $n === 2 && $p[1] === 'terminal' => $this->postTerminal($p[0]),
            $method === 'DELETE' && $n === 2 && $p[1] === 'terminal' => $this->deleteTerminal($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'extend' => $this->postExtend($p[0]),
            $method === 'POST' && $n === 2 && \in_array($p[1], ['pause', 'resume', 'suspend'], true) => $this->postState($p[0], $p[1]),
            $method === 'GET' && $n === 2 && $p[1] === 'files' => $this->getFile($p[0]),
            $method === 'PUT' && $n === 2 && $p[1] === 'files' => $this->putFile($p[0]),
            $method === 'POST' && $n === 2 && $p[1] === 'commands' => $this->postCommand($p[0]),
            $method === 'GET' && $n === 2 && $p[1] === 'commands' => $this->listCommands($p[0]),
            $method === 'GET' && $n === 3 && $p[1] === 'commands' => $this->getCommand($p[0], $p[2]),
            $method === 'DELETE' && $n === 3 && $p[1] === 'commands' => $this->deleteCommand($p[0], $p[2]),
            $method === 'DELETE' && $n === 1 => $this->deleteOne($p[0]),
            default => $this->send(404, ['error' => ['code' => 'not_found', 'message' => 'Not found']]),
        };

        if ($replayable && $this->resp !== null && $this->resp[0] >= 200 && $this->resp[0] < 300) {
            $this->s['idem'][$slot] = $this->resp;
        }
    }

    // -- sandboxes -----------------------------------------------------------------------------------------

    private function isUuid(string $id): bool
    {
        if (preg_match('/^' . self::UUID . '$/i', $id) === 1) {
            return true;
        }
        $this->validationError('A sandbox id is a UUID (see GET /v1/sandboxes)', 'id');
        return false;
    }

    /** The project's row, not deleted. */
    private function live(string $id): ?array
    {
        $r = $this->s['rows'][$id] ?? null;
        return $r !== null && $r['project'] === $this->who && !$r['deleted'] ? $r : null;
    }

    /** The sandbox as the API answers it: with spend fields only once the API has spend caps. */
    private function shown(string $id): array
    {
        $sb = $this->s['rows'][$id]['sb'];
        if (($sb['dns'] ?? []) === []) {
            unset($sb['dns']);
        }
        // every read shows the egress rules: allow-all, updated_at null, for a sandbox created without
        $sb['egress'] ??= ['default_action' => 'allow', 'rules' => [], 'updated_at' => null];
        // and its latest end (a sandbox's view max_expires_at): null for a sandbox with no end
        if (!\array_key_exists('max_expires_at', $sb)) {
            $sb['max_expires_at'] = $this->maxExpiresAt($sb);
        }
        if (!$this->s['spendCaps']) {
            unset($sb['spend'], $sb['max_spend']);
            return $sb;
        }
        $sb += ['spend' => 0, 'max_spend' => null, 'spend_updated_at' => null];
        return $sb;
    }

    /** @param array<string, mixed> $sb */
    public function addSandbox(string $project, array $sb = []): string
    {
        $id = self::uuid();
        $this->s['rows'][$id] = [
            'sb' => $sb + ['id' => $id, 'name' => null, 'template' => 'ubuntu-node', 'status' => 'running',
                'created_at' => self::now(), 'expires_at' => self::now(3600)],
            'project' => $project, 'deleted' => false, 'deleting' => false, 'terminal' => false,
        ];
        $this->s['rows'][$id]['sb']['id'] = $id;
        return $id;
    }

    private function getTemplates(): void
    {
        if ($this->s['pending']['templates'] > 0) {
            $this->s['pending']['templates']--;
            $this->send(202, self::pending('sandbox-templates-' . $this->who . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $out = [];
        foreach ($this->s['templates'] as $t) {
            if ($this->s['spendCaps']) {
                // GBP 0.038 per busy vCPU-hour, GBP 0.012 per GB-hour of memory
                $mem = $t['memory_mb'] / 1024 * 0.012;
                // and storage (GBP 0.07 per GB-month) for its memory while paused or suspended
                $stored = round($t['memory_mb'] / 1024 * 0.07, 6);
                $t['price'] = ['currency' => 'GBP', 'cpu_per_vcpu_hour_busy' => 0.038, 'memory_per_gb_hour' => 0.012,
                    'included_disk_gb' => 10, 'idle_per_hour' => $mem, 'busy_per_hour' => $mem + 0.038 * $t['vcpus'],
                    'storage_per_gb_month' => 0.07, 'paused_or_suspended_per_hour' => round($stored / 730, 6),
                    'paused_or_suspended_per_month' => $stored];
            }
            $out[] = $t;
        }
        $this->send(200, ['templates' => $out]);
    }

    private function getList(): void
    {
        // state live (the default) or ended; limit and cursor with state=ended only
        $state = $this->query['state'] ?? 'live';
        if ($state !== 'live' && $state !== 'ended') {
            $this->validationError('state is live (the default) or ended', 'state');
            return;
        }
        if ($state !== 'ended' && (isset($this->query['limit']) || isset($this->query['cursor']))) {
            $this->validationError('limit and cursor page through ended sandboxes: send them with state=ended', 'state');
            return;
        }
        if ($state === 'ended') {
            $this->listEnded();
            return;
        }
        if ($this->s['pending']['list'] > 0) {
            $this->s['pending']['list']--;
            $this->send(202, self::pending('sandbox-list-' . $this->who . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $out = [];
        foreach ($this->s['rows'] as $id => $r) {
            if ($r['project'] === $this->who && !$r['deleted']) {
                $out[] = $this->shown($id);
            }
        }
        $this->send(200, ['sandboxes' => $out]);
    }

    private function getOne(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $state = $this->query['state'] ?? 'live';
        if ($state !== 'live' && $state !== 'ended') {
            $this->validationError('state is live (the default) or ended', 'state');
            return;
        }
        if ($state === 'ended') {
            $this->getEndedOne($id);
            return;
        }
        if ($this->s['pending']['get'] > 0) {
            $this->s['pending']['get']--;
            $this->send(202, self::pending('sandbox-get-' . $id . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        $this->send(200, $this->shown($id));
    }

    private function postCreate(): void
    {
        // a create's body (strict: a template or a snapshot, exactly one; egress), plus max_spend once the
        // API has spend caps
        $b = $this->body;
        if (!\is_array($b) || array_is_list($b) && $b !== []) {
            $this->validationError('Expected object, received undefined');
            return;
        }
        $known = ['template', 'snapshot', 'name', 'timeout_s', 'env', 'public', 'egress', 'vcpus', 'memory_mb', 'disk_gb', 'network_id', 'volumes', 'idle_pause_s', 'secrets', 'free'];
        if ($this->s['spendCaps']) {
            $known[] = 'max_spend';
        }
        $unknown = array_diff(array_keys($b), $known);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        $fromSnapshot = \array_key_exists('snapshot', $b);
        if (\array_key_exists('template', $b) === $fromSnapshot) {
            $this->validationError('Give exactly one of template (see GET /v1/sandboxes/templates) or snapshot (see GET /v1/sandboxes/snapshots)');
            return;
        }
        $tmpl = \is_string($b['template'] ?? null) ? $b['template'] : '';
        if (!$fromSnapshot && trim($tmpl) === '') {
            $this->validationError('Required', 'template');
            return;
        }
        if ($fromSnapshot && (!\is_string($b['snapshot']) || preg_match('/^' . self::UUID . '$/i', $b['snapshot']) !== 1)) {
            $this->validationError('snapshot is a snapshot id (see GET /v1/sandboxes/snapshots)', 'snapshot');
            return;
        }
        // 60 up to the platform's longest life, or 0 (no end) where the platform offers it
        $timeout = $b['timeout_s'] ?? 3600;
        if (\array_key_exists('timeout_s', $b) && !$this->timeoutOk($b['timeout_s'], false)) {
            return;
        }
        if (\array_key_exists('free', $b) && !\is_bool($b['free'])) {
            $this->validationError('Expected boolean, received ' . get_debug_type($b['free']), 'free');
            return;
        }
        if (\array_key_exists('max_spend', $b) && !$this->spendCapOk($b['max_spend'])) {
            return;
        }
        // a create's size and network (bounds)
        if (\array_key_exists('vcpus', $b) && (!\is_int($b['vcpus']) || $b['vcpus'] < 1 || $b['vcpus'] > 4)) {
            $this->validationError('vcpus is 1 to 4', 'vcpus');
            return;
        }
        if (\array_key_exists('memory_mb', $b) && !\in_array($b['memory_mb'], [1024, 2048, 4096, 8192], true)) {
            $this->validationError('memory_mb is one of 1024, 2048, 4096, 8192', 'memory_mb');
            return;
        }
        // the API of 27 Nov 2026 idle_pause_s and the secrets list (1 to 16 at a create, each name once, not in env)
        if (\array_key_exists('idle_pause_s', $b) && !self::idlePauseOk($b['idle_pause_s'])) {
            $this->validationError(self::IDLE_PAUSE_TEXT, 'idle_pause_s');
            return;
        }
        $secrets = null;
        if (\array_key_exists('secrets', $b)) {
            [$ok, $v, $at] = self::checkSecrets($b['secrets'], false);
            if (!$ok) {
                $this->validationError($v, 'secrets', ...$at);
                return;
            }
            foreach ($v as $i => $x) {
                if (\is_array($b['env'] ?? null) && \array_key_exists($x['name'], $b['env'])) {
                    $this->validationError("A secret's name is its own env variable: leave it out of env", 'secrets', $i, 'name');
                    return;
                }
            }
            // the names and hosts only: the values go to the sandbox, never into a read
            $secrets = array_map(static fn (array $x): array => ['name' => $x['name'], 'hosts' => $x['hosts']], $v);
        }
        if (\array_key_exists('disk_gb', $b) && (!\is_int($b['disk_gb']) || $b['disk_gb'] < 1 || $b['disk_gb'] > 10)) {
            $this->validationError('disk_gb is 1 to 10', 'disk_gb');
            return;
        }
        if (\array_key_exists('network_id', $b) && (!\is_string($b['network_id']) || preg_match('/^' . self::UUID . '$/i', $b['network_id']) !== 1)) {
            $this->validationError('network_id is the id of one of your private networks (see GET /v1/private_networks)', 'network_id');
            return;
        }
        if ($fromSnapshot && array_intersect(['vcpus', 'memory_mb', 'disk_gb'], array_keys($b)) !== []) {
            $this->validationError("A sandbox made from a snapshot has the snapshot's size: leave out vcpus, memory_mb and disk_gb", 'snapshot');
            return;
        }
        if (($b['public'] ?? null) === true && \array_key_exists('network_id', $b)) {
            $this->validationError('Give public or network_id, not both: public puts the sandbox on your default network, where your machines are', 'network_id');
            return;
        }
        $vols = null;
        if (\array_key_exists('volumes', $b)) {
            $vols = $this->volumeRequests($b);
            if ($vols === null) {
                return;
            }
        }
        $egress = null;
        if (\array_key_exists('egress', $b)) {
            $egress = $this->egressPolicy($b['egress']);
            if ($egress === null) {
                return;
            }
        }
        // a create's checks: no end is never given to a sandbox with volumes
        if ($timeout === 0 && $vols !== null) {
            $this->timeoutIssue(self::NO_END_WITH_VOLUMES_TEXT);
            return;
        }
        // the free sandbox's gate, in place of the billing gates
        [$free, $go] = $this->freeGate($b);
        if (!$go) {
            return;
        }
        // its lifetime: the free sandbox's own (30 days, never no end: its
        // gate refused timeout_s 0 already), or the caller's account's
        if (!$this->lifetimeOk($this->lifetimePolicy($this->who, $free), $timeout, $vols !== null)) {
            return;
        }
        $template = null;
        $snap = null;
        $failure = null;
        if ($fromSnapshot) {
            // the route's own checks, before any workflow: 404, then 409 unless available
            $snap = $this->liveSnapshot($b['snapshot']);
            if ($snap === null) {
                $this->answer(self::A['snapshot_not_found']);
                return;
            }
            if ($snap['snap']['status'] !== 'available') {
                $this->answer(self::A['snapshot_unavailable']);
                return;
            }
            if ($this->s['snapshotServerDown']) {
                $this->s['snapshotServerDown'] = false;
                $failure = self::A['snapshot_server_unavailable'];
            }
        } else {
            foreach ($this->s['templates'] as $t) {
                if ($t['name'] === $tmpl || $t['id'] === $tmpl) {
                    $template = $t;
                }
            }
            if ($template === null) {
                $failure = self::A['template_not_found'];
            } elseif (\array_key_exists('network_id', $b) && !($this->who === 'p1' && strtolower($b['network_id']) === self::NETWORK_ID)) {
                // checked with the caller's token in the create's workflow: one answer for another account's network
                $failure = self::A['network_not_found'];
            } elseif ($vols !== null && !$this->s['volumesOffered']) {
                $failure = self::A['volumes_unavailable'];
            } elseif ($vols !== null && ($this->who !== 'p1' || \in_array(self::MISSING_VOLUME, array_column($vols, 'id'), true))) {
                $failure = self::A['volume_not_found'];
            } elseif ($vols !== null && \in_array(self::BUSY_VOLUME, array_column($vols, 'id'), true)) {
                $failure = self::A['volume_in_use'];
            }
        }
        // the sandbox service gives no sandbox no end right now: no sandbox is kept
        $failure = $this->takeNoEndDown($timeout) ?? $failure;
        $wf = 'sandbox-create-' . self::uuid();
        // a create from a snapshot is recorded with the snapshot's template
        $args = ['body' => $b, 'template' => $snap['snap']['template'] ?? $template['name'] ?? $tmpl, 'project' => $this->who,
            'fromSnapshot' => $snap['snap']['id'] ?? null, 'egress' => $egress, 'size' => $snap['snap'] ?? $template ?? [],
            'volumes' => $vols, 'secrets' => $secrets, 'free' => $free];
        if ($this->s['pending']['create'] > 0) {
            $failure = $this->s['nextCreateFailure'] ?? $failure;
            $this->s['nextCreateFailure'] = null;
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['create'], 'typ' => 'create',
                'failure' => $failure, 'do' => $failure === null ? ['create', $args] : null, 'value' => null];
            $this->s['pending']['create'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 201 with the sandbox once it is running, or why the create failed. The sandbox also shows up in GET /v1/sandboxes when it is ready.'));
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(201, $this->doCreate($args));
    }

    /** A number from 0.10 to 1000; false after answering 400. */
    private function spendCapOk(mixed $ms): bool
    {
        if (!\is_int($ms) && !\is_float($ms)) {
            $this->validationError('Expected number', 'max_spend');
            return false;
        }
        if ($ms < 0.1) {
            $this->validationError('A spend cap is at least GBP 0.10', 'max_spend');
            return false;
        }
        if ($ms > 1000) {
            $this->validationError('A spend cap is at most GBP 1000', 'max_spend');
            return false;
        }
        return true;
    }

    /**
     * In short: its shape and its strict keys (the names, networks and ports themselves are
     * not checked here). The policy as every read shows it (without updated_at), or null after answering 400.
     *
     * @return array<string, mixed>|null
     */
    private function egressPolicy(mixed $e, bool $wholeBody = false): ?array
    {
        $at = $wholeBody ? [] : ['egress'];
        if (!\is_array($e) || (array_is_list($e) && $e !== [])) {
            $this->validationError('Expected object, received array', ...$at);
            return null;
        }
        $bad = array_diff(array_keys($e), ['default_action', 'rules']);
        if ($bad !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $bad), ...$at);
            return null;
        }
        if (!\in_array($e['default_action'] ?? null, ['allow', 'deny'], true)) {
            $this->validationError('default_action is "allow" or "deny": what happens to a connection no rule matches', ...[...$at, 'default_action']);
            return null;
        }
        $rules = $e['rules'] ?? [];
        if (!\is_array($rules) || !array_is_list($rules)) {
            $this->validationError('Expected array, received object', ...[...$at, 'rules']);
            return null;
        }
        foreach ($rules as $i => $r) {
            if (!\is_array($r) || (array_is_list($r) && $r !== [])) {
                $this->validationError('Expected object, received array', ...[...$at, 'rules', $i]);
                return null;
            }
            $bad = array_diff(array_keys($r), ['action', 'hosts', 'cidrs', 'ports']);
            if ($bad !== []) {
                $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $bad), ...[...$at, 'rules', $i]);
                return null;
            }
            if (!\in_array($r['action'] ?? null, ['allow', 'deny'], true)) {
                $this->validationError('A rule\'s action is "allow" or "deny"', ...[...$at, 'rules', $i, 'action']);
                return null;
            }
            if (!isset($r['hosts']) && !isset($r['cidrs']) && !isset($r['ports'])) {
                $this->validationError('A rule matches something: give hosts, cidrs or ports', ...[...$at, 'rules', $i]);
                return null;
            }
            if (isset($r['hosts'], $r['cidrs'])) {
                $this->validationError('A rule gives hosts or cidrs, not both: write two rules', ...[...$at, 'rules', $i]);
                return null;
            }
        }
        return ['default_action' => $e['default_action'], 'rules' => $rules];
    }

    /**
     * A create's volumes, in short: 1 to 2, each {id, mount_path?, format?}
     * strict, an id once, no snapshot. The volumes with their mount paths (default /mnt/volumes/<id>), or null after
     * answering 400.
     *
     * @param array<string, mixed> $b
     *
     * @return list<array{id: string, mount_path: string}>|null
     */
    private function volumeRequests(array $b): ?array
    {
        $v = $b['volumes'];
        if (!\is_array($v) || !array_is_list($v)) {
            $this->validationError('Expected array, received object', 'volumes');
            return null;
        }
        if ($v === []) {
            $this->validationError('volumes lists at least one volume, or is left out', 'volumes');
            return null;
        }
        if (\count($v) > 2) {
            $this->validationError('At most 2 volumes', 'volumes');
            return null;
        }
        if (\array_key_exists('snapshot', $b)) {
            $this->validationError('A sandbox made from a snapshot cannot be given volumes at its create: create it from a template', 'volumes');
            return null;
        }
        $out = [];
        foreach ($v as $i => $x) {
            if (!\is_array($x) || (array_is_list($x) && $x !== [])) {
                $this->validationError('Expected object, received array', 'volumes', $i);
                return null;
            }
            $bad = array_diff(array_keys($x), ['id', 'mount_path', 'format']);
            if ($bad !== []) {
                $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $bad), 'volumes', $i);
                return null;
            }
            if (!\is_string($x['id'] ?? null) || preg_match('/^' . self::UUID . '$/i', $x['id']) !== 1) {
                $this->validationError('Volume ID must be a valid UUID', 'volumes', $i, 'id');
                return null;
            }
            if (\array_key_exists('mount_path', $x) && (!\is_string($x['mount_path']) || !str_starts_with($x['mount_path'], '/'))) {
                $this->validationError('mount_path is an absolute path', 'volumes', $i, 'mount_path');
                return null;
            }
            if (\array_key_exists('format', $x) && !\is_bool($x['format'])) {
                $this->validationError('Expected boolean', 'volumes', $i, 'format');
                return null;
            }
            $id = strtolower($x['id']);
            if (\in_array($id, array_column($out, 'id'), true)) {
                $this->validationError('Each volume may be given once', 'volumes', $i, 'id');
                return null;
            }
            $out[] = ['id' => $id, 'mount_path' => $x['mount_path'] ?? '/mnt/volumes/' . $id];
        }
        return $out;
    }

    private function doCreate(array $a): array
    {
        $b = $a['body'];
        $sb = ['template' => $a['template']];
        if (\is_string($b['name'] ?? null)) {
            $sb['name'] = $b['name'];
        }
        if (($b['public'] ?? false) === true) {
            $sb['public'] = true;
        }
        if (isset($b['max_spend'])) {
            $sb['max_spend'] = (float) $b['max_spend'];
            $sb['spend'] = 0.0;
        }
        if (($a['fromSnapshot'] ?? null) !== null) {
            $sb['from_snapshot'] = $a['fromSnapshot'];
        }
        $size = $a['size'] ?? [];
        foreach (['vcpus', 'memory_mb'] as $k) {
            if (isset($b[$k]) || isset($size[$k])) {
                $sb[$k] = $b[$k] ?? $size[$k];
            }
        }
        if (isset($b['disk_gb']) || isset($size['disk_gb'])) {
            $sb['disk_gb'] = max($b['disk_gb'] ?? 0, $size['disk_gb'] ?? 0);
        }
        if (($a['free'] ?? false) === true) {
            // the free sandbox: its own size, whatever the template's, and every read says so
            $sb['free'] = true;
            $sb['vcpus'] = self::FREE_SIZE['vcpus'];
            $sb['memory_mb'] = self::FREE_SIZE['memory_mb'];
        }
        if (\is_string($b['network_id'] ?? null)) {
            $sb['network_id'] = strtolower($b['network_id']);
        }
        if (($a['volumes'] ?? null) !== null) {
            $sb['volumes'] = array_map(static fn (array $v): array => ['volume_id' => $v['id'], 'mount_path' => $v['mount_path'], 'status' => 'attached'], $a['volumes']);
        }
        if (\is_int($b['idle_pause_s'] ?? null)) {
            $sb['idle_pause_s'] = $b['idle_pause_s'];
        }
        if (($a['secrets'] ?? null) !== null) {
            $sb['secrets'] = $a['secrets'];
        }
        if (($a['fromSnapshot'] ?? null) === null) {
            // the sandbox service's own resize range, set by the size it was made at
            $sb['resize_range'] = ['min_vcpus' => 1, 'max_vcpus' => 4, 'min_memory_mb' => 1024,
                'max_memory_mb' => min(($sb['memory_mb'] ?? 1024) * 4, 8192), 'memory_step_mb' => 2];
        }
        // its end: timeout_s from now, or none (timeout_s 0: expires_at null, and max_expires_at null in every read)
        $t = (int) ($b['timeout_s'] ?? 3600);
        $sb['expires_at'] = $t === 0 ? null : self::now($t);
        $id = $this->addSandbox($a['project'], $sb);
        if ($this->s['auditSeed'] !== []) {
            $this->addAuditRecords($id, ...$this->s['auditSeed']);
        }
        if (($a['egress'] ?? null) !== null) {
            // set at the create: updated_at is when the sandbox was made
            $this->s['rows'][$id]['sb']['egress'] = $a['egress'] + ['updated_at' => $this->s['rows'][$id]['sb']['created_at']];
        }
        return $this->shown($id);
    }

    private function emptyBodyOrRefuse(): bool
    {
        // no field allowed
        if ($this->body === null || $this->body === []) {
            return true;
        }
        $this->validationError('Unrecognized key(s) in object');
        return false;
    }

    private function deleteOne(string $id): void
    {
        if (!$this->isUuid($id) || !$this->emptyBodyOrRefuse()) {
            return;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        $wf = 'sandbox-delete-' . $id . '-' . self::uuid();
        if ($this->s['pending']['delete'] > 0) {
            $this->s['rows'][$id]['deleting'] = true;
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['delete'], 'typ' => 'delete', 'failure' => null, 'do' => ['delete', ['id' => $id]], 'value' => null];
            $this->s['pending']['delete'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 204 once the sandbox is gone, or why the delete failed. The sandbox disappears from GET /v1/sandboxes when it is gone.'));
            return;
        }
        $this->s['rows'][$id]['deleted'] = true;
        $this->send(204, null);
    }

    private function getRequest(string $wf): void
    {
        $u = self::UUID;
        $shape = "/^sandbox-(create-$u|delete-$u-$u|dns-add-$u-\\d{1,5}|dns-remove-$u-\\d{1,10}-$u|terminal-$u|extend-$u-$u|state-$u|snapshot-$u|snapshot-delete-$u-$u|fork-$u|resize-$u|egress-rules-$u|lifecycle-$u|template-build-$u|template-delete-$u-$u|secrets-$u|ssh-keys-$u|ssh-revoke-$u)$/i";
        if (preg_match($shape, $wf) !== 1) {
            $this->validationError("A request id is the workflow_id that a create, a delete, a name's or a terminal's request answered with 202", 'workflow_id');
            return;
        }
        $w = $this->s['workflows'][$wf] ?? null;
        if ($w === null || $w['project'] !== $this->who) {
            $this->answer(self::A['request_not_found']);
            return;
        }
        if ($w['reads'] > 0) {
            $this->s['workflows'][$wf]['reads']--;
            $this->send(202, self::pending($wf, 'Ask again in a moment: GET ' . self::requestPath($wf) . '.'));
            return;
        }
        if ($w['failure'] !== null) {
            $this->answer($w['failure']);
            return;
        }
        if ($w['do'] !== null) {
            [$what, $args] = $w['do'];
            $w['value'] = match ($what) {
                'create' => $this->doCreate($args),
                'delete' => $this->doDelete($args['id']),
                'dnsAdd' => $this->addName($args['id'], $args['port'], $args['domain']),
                'dnsRemove' => $this->removeName($args['id'], $args['nid']),
                'termOpen' => $this->openTerminal($args['id']),
                'termClose' => self::closeAnswer($this->closeTerminal($args['id'])),
                'extend' => $this->applyExtend($args['id'], $args['t']),
                'state' => $this->applyState($args['id'], $args['action']),
                'snapshot' => $this->takeSnapshot($args),
                'snapshotDelete' => $this->dropSnapshot($args['id']),
                'fork' => $this->doFork($args),
                'resize' => $this->applyResize($args['id'], $args['body']),
                'egress' => $this->applyEgress($args['id'], $args['egress']),
                'lifecycle' => $this->applyLifecycle($args),
                'secrets' => $this->applySecrets($args),
                'ssh' => $this->applySsh($args),
                'build' => $this->acceptBuild($args),
                'templateDelete' => $this->dropTemplate($args['id']),
            };
            $w['do'] = null;
            $this->s['workflows'][$wf] = $w;
        }
        // a fork answers 201 with the copy and a snapshot's take 201 with the snapshot; a snapshot's delete 204; from
        // the API of 27 Nov 2026, a lifecycle change, a change of secrets and of SSH keys 200 as the change does, a
        // template build's start 201 with the build, a template's delete 204, and the web terminal's open 201 with kind
        // web (without its password)
        match ($w['typ']) {
            'close', 'extend', 'state', 'resize', 'egress', 'lifecycle', 'secrets', 'ssh' => $this->send(200, $w['value']),
            'open' => $this->send(201, ['kind' => 'web'] + $w['value']),
            'create', 'dnsAdd', 'snapshot', 'fork', 'build' => $this->send(201, $w['value']),
            default => $this->send(204, null),
        };
    }

    private function doDelete(string $id): ?array
    {
        $this->s['rows'][$id]['deleted'] = true;
        $this->s['rows'][$id]['deleting'] = false;
        return null;
    }

    // -- exec ----------------------------------------------------------------------------------------------

    /** @return array{0: string, 1: string}|null the digest and the command line, or null after a refusal */
    private function commandInput(int $defaultTimeout, int $minTimeout, int $maxTimeout): ?array
    {
        $b = \is_array($this->body) ? $this->body : [];
        $unknown = array_diff(array_keys($b), ['argv', 'command', 'env', 'cwd', 'stdin', 'timeout_ms']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return null;
        }
        if (\array_key_exists('argv', $b) === \array_key_exists('command', $b)) {
            $this->validationError('Send either argv (a program and its arguments) or command (run by /bin/sh -c), not both');
            return null;
        }
        $timeout = $b['timeout_ms'] ?? $defaultTimeout;
        if (!\is_int($timeout) || $timeout < $minTimeout || $timeout > $maxTimeout) {
            $this->validationError("Number must be less than or equal to $maxTimeout", 'timeout_ms');
            return null;
        }
        $cmdline = isset($b['argv']) && \is_array($b['argv']) ? implode(' ', $b['argv']) : (string) ($b['command'] ?? '');
        $digest = hash('sha256', json_encode([$b['argv'] ?? null, $b['command'] ?? null, $b['env'] ?? null, $b['cwd'] ?? null, $b['stdin'] ?? null, $timeout]));
        return [$digest, $cmdline];
    }

    private function postExec(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $in = $this->commandInput(30000, 1000, 30000);
        if ($in === null) {
            return;
        }
        [$digest, $cmdline] = $in;
        $digest = hash('sha256', $id . $digest);
        $row = $this->live($id);
        if ($row === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        // a paused sandbox refuses a command; a suspended one is resumed by it (resumed: true)
        if ($row['sb']['status'] === 'paused') {
            $this->answer(self::A['not_running']);
            return;
        }
        $resumed = $row['sb']['status'] === 'suspended';
        if ($resumed) {
            $this->s['rows'][$id]['sb']['status'] = 'running';
        }
        $keyed = $this->idemKey !== '';
        $wf = $keyed ? 'sandbox-exec-key-' . hash('sha256', json_encode([$this->who, $this->idemKey])) : 'sandbox-exec-' . $id . '-' . self::uuid();
        $run = $this->s['runs'][$wf] ?? null;
        if ($run !== null) {
            // another project's run, or another command's, is never answered from
            if ($run['project'] !== $this->who || $run['digest'] !== $digest) {
                $this->answer($keyed ? self::A['key_reused'] : self::A['outcome_unknown']);
                return;
            }
        } else {
            // the command runs once per id
            $this->s['runsStarted']++;
            $steps = array_shift($this->s['execPlans']) ?? [['result' => []]];
            $run = ['project' => $this->who, 'digest' => $digest, 'steps' => $steps, 'served' => 0, 'cmdline' => $cmdline, 'resumed' => $resumed];
        }
        $step = $run['steps'][min($run['served'], \count($run['steps']) - 1)];
        $run['served']++;
        $this->s['runs'][$wf] = $run;
        if ($step['pending'] ?? false) {
            $this->send(202, ['status' => 'pending', 'workflow_id' => $wf,
                'message' => 'No result yet. ' . self::EXEC_RERUN . ' Its output cannot be fetched later in this version, so run long work in the background inside the sandbox.']);
            return;
        }
        if (isset($step['answer'])) {
            $a = self::A[$step['answer']];
            $this->answer($a, $keyed && \in_array($a[1], self::RAN_NOTHING, true) ? self::KEYED_RAN_NOTHING_HINT : null);
            return;
        }
        // duration_ms carries a fraction, as production's does (the service client's num())
        $res = ['exit_code' => 0, 'signal' => null, 'stdout' => 'ran: ' . $run['cmdline'] . "\n", 'stderr' => '',
            'stdout_truncated' => false, 'stderr_truncated' => false, 'duration_ms' => 12.5];
        if ($run['resumed']) {
            $res['resumed'] = true;
        }
        $this->send(200, array_merge($res, $step['result'] ?? []));
    }

    // -- public names --------------------------------------------------------------------------------------

    private function addName(string $id, int $port, string $domain): array
    {
        $n = ['id' => (string) $this->s['nextNameId']++, 'domain' => $domain, 'port' => $port, 'url' => 'https://' . $domain];
        $this->s['rows'][$id]['sb']['dns'][] = $n;
        $this->s['rows'][$id]['sb']['public_address'] ??= '203.0.113.20';
        return $n;
    }

    private function removeName(string $id, string $nid): ?array
    {
        $this->s['rows'][$id]['sb']['dns'] = array_values(array_filter($this->s['rows'][$id]['sb']['dns'] ?? [], static fn ($x) => $x['id'] !== $nid));
        return null;
    }

    private function postDns(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $b = \is_array($this->body) ? $this->body : [];
        $unknown = array_diff(array_keys($b), ['port', 'domain']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        $port = $b['port'] ?? null;
        if (!\is_int($port) || $port < 1 || $port > 65535) {
            $this->validationError('Number must be less than or equal to 65535', 'port');
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if (!($r['sb']['public'] ?? false)) {
            $this->answer(self::A['not_public']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['ending']);
            return;
        }
        $wf = "sandbox-dns-add-$id-$port";
        foreach ($r['sb']['dns'] ?? [] as $n) {
            if ($n['port'] === $port) {
                $this->answer(self::A['port_named']);
                return;
            }
        }
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->answer(self::A['port_named']);
            return;
        }
        $domain = \is_string($b['domain'] ?? null) && $b['domain'] !== '' ? $b['domain'] : sprintf('%s-%d-x1.redu.cloud', $r['sb']['name'] ?? 'sandbox', $port);
        if ($this->s['pending']['dnsAdd'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['dnsAdd'], 'typ' => 'dnsAdd', 'failure' => null,
                'do' => ['dnsAdd', ['id' => $id, 'port' => $port, 'domain' => $domain]], 'value' => null];
            $this->s['pending']['dnsAdd'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . " answers 201 with the name once it serves, or why it failed. It also shows in GET /v1/sandboxes/$id (dns)."));
            return;
        }
        $this->send(201, $this->addName($id, $port, $domain));
    }

    private function deleteDns(string $id, string $dnsId): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        if (preg_match('/^\d{1,10}$/', $dnsId) !== 1) {
            $this->validationError("A name's id is the `id` GET /v1/sandboxes/:id lists in `dns`", 'dns_id');
            return;
        }
        $r = $this->s['rows'][$id] ?? null;
        if ($r === null || $r['project'] !== $this->who) { // a deleted sandbox's names too
            $this->answer(self::A['not_found']);
            return;
        }
        $nid = (string) (int) $dnsId;
        $found = false;
        foreach ($r['sb']['dns'] ?? [] as $x) {
            $found = $found || $x['id'] === $nid;
        }
        if (!$found) {
            $this->answer(self::A['name_not_found']);
            return;
        }
        $wf = "sandbox-dns-remove-$id-$nid-" . self::uuid();
        if ($this->s['pending']['dnsRemove'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['dnsRemove'], 'typ' => 'dnsRemove', 'failure' => null,
                'do' => ['dnsRemove', ['id' => $id, 'nid' => $nid]], 'value' => null];
            $this->s['pending']['dnsRemove'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 204 once the name is gone, or why the removal failed.'));
            return;
        }
        $this->removeName($id, $nid);
        $this->send(204, null);
    }

    // -- terminal ------------------------------------------------------------------------------------------

    private function terminalBusy(string $wf): bool
    {
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->send(409, ['error' => ['code' => 'terminal_busy', 'message' => 'The terminal of this sandbox is being opened or closed already.',
                'hint' => 'Wait for that request to finish (GET ' . self::requestPath($wf) . '), then try again.']]);
            return true;
        }
        return false;
    }

    private function openTerminal(string $id): array
    {
        // the name for port 7681 (kept when the terminal is opened again)
        $name = null;
        foreach ($this->s['rows'][$id]['sb']['dns'] ?? [] as $n) {
            if ($n['port'] === 7681) {
                $name = $n;
            }
        }
        if ($name === null) {
            $prefix = ($this->s['rows'][$id]['sb']['name'] ?? null) !== null ? $this->s['rows'][$id]['sb']['name'] . '-terminal' : 'terminal';
            $name = $this->addName($id, 7681, $prefix . '-x2.redu.cloud');
        }
        $this->s['rows'][$id]['terminal'] = true;
        return ['dns_id' => $name['id'], 'domain' => $name['domain'], 'port' => 7681, 'url' => $name['url'], 'username' => 'redu'];
    }

    private function postTerminal(string $id): void
    {
        // cols and rows 1 to 1000, idle_timeout_s 60 to 3600 (strict; no
        // body is fine)
        if (!$this->isUuid($id) || $this->streamBodyError(['cols', 'rows', 'idle_timeout_s'])) {
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        // through the platform's websocket first, any live sandbox, private ones included
        if ($this->s['streams']) {
            if ($r['deleting']) {
                $this->answer(self::A['not_running']);
                return;
            }
            $this->openStream($id, 'terminal');
            return;
        }
        if (!($r['sb']['public'] ?? false)) {
            $this->answer(self::A['not_public']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['ending']);
            return;
        }
        $wf = 'sandbox-terminal-' . $id;
        if ($this->terminalBusy($wf)) {
            return;
        }
        $password = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $this->s['passwords'][] = $password;
        if ($this->s['pending']['termOpen'] > 0) {
            $failure = $this->s['nextTerminalFailure'];
            $this->s['nextTerminalFailure'] = null;
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['termOpen'], 'typ' => 'open', 'failure' => $failure,
                'do' => $failure === null ? ['termOpen', ['id' => $id]] : null, 'value' => null];
            $this->s['pending']['termOpen'] = 0;
            $body = self::pending($wf, 'GET ' . self::requestPath($wf) . " answers 201 with the terminal's url once it serves, or why it failed. The username and password are here, and only here.");
            $body += ['kind' => 'web', 'username' => 'redu', 'password' => $password, 'note' => self::TERMINAL_NOTE];
            $this->send(202, $body, ['Cache-Control' => 'no-store']);
            return;
        }
        $v = ['kind' => 'web'] + $this->openTerminal($id) + ['password' => $password, 'note' => self::TERMINAL_NOTE];
        $this->send(201, $v, ['Cache-Control' => 'no-store']);
    }

    private function closeTerminal(string $id): array
    {
        $r = $this->s['rows'][$id];
        $term = $r['sb']['status'] !== 'running' ? 'not_stopped' : ($r['terminal'] ? 'stopped' : 'none');
        $this->s['rows'][$id]['terminal'] = false;
        $dnsId = null;
        $keep = [];
        foreach ($r['sb']['dns'] ?? [] as $n) {
            if ($n['port'] === 7681) {
                $dnsId = $n['id'];
            } else {
                $keep[] = $n;
            }
        }
        $this->s['rows'][$id]['sb']['dns'] = $keep;
        // a terminal's close answer.engine: the sessions through the platform it ended (end_sessions)
        $ended = null;
        if ($this->s['streams']) {
            $mine = static fn (array $x): bool => $x['sandbox'] === $id && $x['kind'] === 'terminal';
            $ended = \count(array_filter($this->s['openSessions'], $mine));
            $this->s['openSessions'] = array_values(array_filter($this->s['openSessions'], static fn (array $x): bool => !$mine($x)));
        }
        return ['id' => $id, 'terminal' => $term, 'dns_id' => $dnsId, 'engine' => $ended];
    }

    private static function closeAnswer(array $v): array
    {
        $v['stopped'] = $v['terminal'] === 'stopped';
        $v['note'] = self::CLOSE_NOTE[$v['terminal']];
        // what a close says of the terminals through the platform
        $ended = $v['engine'] ?? null;
        unset($v['engine']);
        if (\is_int($ended)) {
            $v['platform_terminals'] = 'ended';
            $v['platform_terminals_ended'] = $ended;
            $v['platform_terminals_note'] = $ended === 0
                ? 'No terminal through the platform was open: none was ended. A token handed out before this no longer opens one.'
                : "$ended terminal(s) through the platform ended now; a token handed out before this no longer opens one.";
        } else {
            $v['platform_terminals'] = 'not_closed';
            $v['platform_terminals_note'] = self::STREAM_TERMINALS_NOT_CLOSED;
        }
        if ($v['terminal'] === 'not_stopped') {
            $v['hint'] = self::CLOSE_HINT;
        }
        return $v;
    }

    private function deleteTerminal(string $id): void
    {
        if (!$this->isUuid($id) || !$this->emptyBodyOrRefuse()) {
            return;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        $wf = 'sandbox-terminal-' . $id;
        if ($this->terminalBusy($wf)) {
            return;
        }
        if ($this->s['pending']['termClose'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['termClose'], 'typ' => 'close', 'failure' => null,
                'do' => ['termClose', ['id' => $id]], 'value' => null];
            $this->s['pending']['termClose'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 200 once the terminal is closed, saying whether a terminal was stopped, or why the close failed.'));
            return;
        }
        $this->send(200, self::closeAnswer($this->closeTerminal($id)));
    }

    // -- extend, pause, suspend, resume --------------------------------------------------------------------

    private function applyExtend(string $id, int $t): array
    {
        $sb = $this->s['rows'][$id]['sb'];
        $before = $sb['expires_at'] ?? null;
        // a sandbox with no end keeps it: nothing is sent to the service
        if ($before === null) {
            return $this->shown($id) + ['previous_expires_at' => null, 'capped' => false, 'extended' => false];
        }
        if ($t === 0) {
            $this->s['rows'][$id]['sb']['expires_at'] = null;
            return $this->shown($id) + ['previous_expires_at' => $before, 'capped' => false, 'extended' => true];
        }
        // the later of the current end and min(now + timeout_s, its start + the caller's longest life, while it has one)
        $policy = $this->lifetimePolicy($this->s['rows'][$id]['project'], ($sb['free'] ?? false) === true);
        $most = $policy['maxLife'] === null ? null : strtotime($sb['created_at']) + $policy['maxLife'];
        $asked = time() + $t;
        $old = strtotime($before);
        $end = max($old, $most === null ? $asked : min($asked, $most));
        $this->s['rows'][$id]['sb']['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', $end);
        return $this->shown($id) + ['previous_expires_at' => $before, 'capped' => $most !== null && $asked > $most, 'extended' => $end > $old];
    }

    private function postExtend(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $b = $this->body;
        if (!\is_array($b)) {
            $this->validationError('Required', 'timeout_s');
            return;
        }
        $unknown = array_diff(array_keys($b), ['timeout_s']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        // as the create's: 0 asks for no end where the platform offers it
        $t = $b['timeout_s'] ?? null;
        if (!$this->timeoutOk($t, false)) {
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['deleting']);
            return;
        }
        // its lifetime for this caller: the free sandbox its own, any other the
        // caller's account's
        $policy = $this->lifetimePolicy($this->who, ($r['sb']['free'] ?? false) === true);
        if (!$this->lifetimeOk($policy, $t, ($r['sb']['volumes'] ?? []) !== [])) {
            return;
        }
        $failure = $this->takeNoEndDown($t);
        $wf = 'sandbox-extend-' . $id . '-' . self::uuid();
        if ($this->s['pending']['extend'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['extend'], 'typ' => 'extend', 'failure' => $failure,
                'do' => $failure === null ? ['extend', ['id' => $id, 't' => $t]] : null, 'value' => null];
            $this->s['pending']['extend'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . " answers 200 with the sandbox and its new expires_at once the extend is applied, or why it failed. Sending the same extend again is safe: it never shortens the sandbox's life."));
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(200, $this->applyExtend($id, $t));
    }

    private function applyState(string $id, string $action): array
    {
        $before = $this->s['rows'][$id]['sb']['status'];
        $target = ['pause' => 'paused', 'suspend' => 'suspended', 'resume' => 'running'][$action];
        $this->s['rows'][$id]['sb']['status'] = $target;
        $v = ['id' => $id, 'action' => $action, 'status' => $target, 'expires_at' => $this->s['rows'][$id]['sb']['expires_at']];
        if ($before === $target) {
            $v['already'] = true;
        }
        if ($action === 'resume' && $before === 'suspended') {
            $v['from'] = 'disk';
        }
        return $v;
    }

    private function postState(string $id, string $action): void
    {
        if (!$this->isUuid($id) || !$this->emptyBodyOrRefuse()) {
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['not_running']);
            return;
        }
        $wf = 'sandbox-state-' . $id; // one id per sandbox
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->send(409, ['error' => ['code' => 'sandbox_state_busy', 'message' => 'A pause, suspend or resume of this sandbox is already under way.',
                'hint' => 'Wait for it (GET ' . self::requestPath($wf) . '), then try again.']]);
            return;
        }
        $before = $r['sb']['status'];
        $failure = null;
        if ($action === 'pause' && $before === 'suspended') {
            $failure = self::A['suspended'];
        } elseif ($action === 'suspend' && $this->s['cannotSuspend']) {
            $failure = self::A['cannot_suspend'];
            $this->s['cannotSuspend'] = false;
        } elseif ($action === 'resume' && $before === 'suspended' && $this->s['resumeUnavailable']) {
            $failure = self::A['resume_unavailable'];
            $this->s['resumeUnavailable'] = false;
        }
        if ($this->s['pending']['state'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['state'], 'typ' => 'state', 'failure' => $failure,
                'do' => $failure === null ? ['state', ['id' => $id, 'action' => $action]] : null, 'value' => null];
            $this->s['pending']['state'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . " answers 200 with the sandbox's state once it is done, or why it failed. GET /v1/sandboxes/$id shows its status meanwhile."));
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(200, $this->applyState($id, $action));
    }

    // -- files ---------------------------------------------------------------------------------------------

    private function fileTarget(string $id): ?string
    {
        if (!$this->isUuid($id)) {
            return null;
        }
        $path = $this->query['path'] ?? '';
        if ($path === '' || $path[0] !== '/' || \strlen($path) > 4096) {
            $this->validationError('path is an absolute path', 'path');
            return null;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return null;
        }
        return $path;
    }

    private function getFile(string $id): void
    {
        $path = $this->fileTarget($id);
        if ($path === null) {
            return;
        }
        $file = $this->s['files'][$id][$path] ?? null;
        if ($file === null) {
            $this->answer(self::A['file_not_found']);
            return;
        }
        $data = base64_decode($file['data']);
        $size = \strlen($data);
        $max = $this->s['fileReadMax'];
        $range = $this->headers['range'] ?? '';
        if ($range === '') {
            if ($size > $max) {
                $this->send(413, ['error' => ['code' => 'file_too_large',
                    'message' => sprintf('The file is %d bytes, more than one read answers (%d).', $size, $max),
                    'hint' => 'Read it in ranges: send a Range header (bytes=0-8388607, then on).']]);
                return;
            }
            $this->bytes(200, $data, ['Accept-Ranges' => 'bytes']);
            return;
        }
        if (preg_match('/^bytes=(\d+)-(\d*)$/', $range, $m) !== 1) {
            $this->validationError('Range is one range: bytes=start-end or bytes=start-', 'range');
            return;
        }
        $first = (int) $m[1];
        $askedLast = $m[2] !== '' ? (int) $m[2] : $size - 1;
        if ($first >= $size || $askedLast < $first) {
            $this->send(416, ['error' => ['code' => 'range_not_satisfiable',
                'message' => sprintf('The range starts at or after the end of the file (%d bytes).', $size)]], ['Content-Range' => "bytes */$size"]);
            return;
        }
        $last = min($askedLast, $size - 1, $first + $max - 1);
        $total = $this->s['unknownSize'] ? '*' : (string) $size;
        $this->bytes(206, substr($data, $first, $last - $first + 1), ['Content-Range' => "bytes $first-$last/$total", 'Accept-Ranges' => 'bytes']);
    }

    private function putFile(string $id): void
    {
        $path = $this->fileTarget($id);
        if ($path === null) {
            return;
        }
        $mode = $this->query['mode'] ?? null;
        if ($mode !== null && preg_match('/^[0-7]{3,4}$/', $mode) !== 1) {
            $this->validationError('mode is 3 or 4 octal digits', 'mode');
            return;
        }
        if (\strlen($this->raw) > 12517376) {
            $this->send(413, ['error' => ['code' => 'file_too_large', 'message' => 'A file is at most 12517376 bytes.']]);
            return;
        }
        $this->s['files'][$id][$path] = ['data' => base64_encode($this->raw), 'mode' => $mode];
        $this->send(200, ['path' => $path, 'bytes' => \strlen($this->raw)]);
    }

    // -- background commands -------------------------------------------------------------------------------

    private function view(array $x): array
    {
        return [
            'id' => $x['id'], 'status' => $x['status'], 'cmdline' => $x['cmdline'], 'pid' => $x['pid'], 'exit_code' => $x['exit_code'],
            'signal' => $x['signal'], 'error' => $x['error'], 'started_at' => $x['started_at'], 'ended_at' => $x['ended_at'],
            'duration_ms' => $x['duration_ms'],
            'stdout_bytes' => $x['dropped']['stdout'] + \strlen($x['out']['stdout']),
            'stderr_bytes' => $x['dropped']['stderr'] + \strlen($x['out']['stderr']),
        ];
    }

    private function postCommand(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $in = $this->commandInput(3600000, 1000, 3600000);
        if ($in === null) {
            return;
        }
        [$digest, $cmdline] = $in;
        $digest = hash('sha256', $id . $digest);
        $row = $this->live($id);
        if ($row === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($row['sb']['status'] === 'paused') {
            $this->answer(self::A['not_running']);
            return;
        }
        $keyed = $this->idemKey !== '';
        $wf = $keyed ? 'sandbox-command-key-' . hash('sha256', json_encode([$this->who, $this->idemKey])) : 'sandbox-command-' . $id . '-' . self::uuid();
        $run = $this->s['startRuns'][$wf] ?? null;
        if ($run !== null) {
            if ($run['project'] !== $this->who || $run['digest'] !== $digest) {
                $this->answer($keyed ? self::A['key_reused'] : self::A['outcome_unknown']);
                return;
            }
        } else {
            $steps = array_shift($this->s['startPlans']) ?? [[]];
            $run = ['project' => $this->who, 'digest' => $digest, 'steps' => $steps, 'served' => 0, 'command' => null];
        }
        $step = $run['steps'][min($run['served'], \count($run['steps']) - 1)];
        $run['served']++;
        $this->s['startRuns'][$wf] = $run;
        if ($step['pending'] ?? false) {
            $this->send(202, ['status' => 'pending', 'workflow_id' => $wf, 'message' => 'No result yet. ' . self::EXEC_RERUN]);
            return;
        }
        if (isset($step['answer'])) {
            $a = self::A[$step['answer']];
            $this->answer($a, $keyed && \in_array($a[1], self::RAN_NOTHING, true) ? self::KEYED_RAN_NOTHING_HINT : null);
            return;
        }
        if ($run['command'] === null) {
            // the command starts once per id; 16 running per sandbox at most
            $running = 0;
            foreach ($this->s['commands'] as $x) {
                if ($x['sandbox'] === $id && $x['status'] === 'running') {
                    $running++;
                }
            }
            if ($running >= 16) {
                $this->answer(self::A['commands_busy']);
                return;
            }
            if ($row['sb']['status'] === 'suspended') {
                $this->s['rows'][$id]['sb']['status'] = 'running';
            }
            $this->s['commandsStarted']++;
            $script = array_shift($this->s['commandScripts']) ?? [['stdout' => "ran: $cmdline\n", 'exit' => 0]];
            $cid = self::uuid();
            $this->s['commands'][$cid] = [
                'id' => $cid, 'sandbox' => $id, 'cmdline' => $cmdline, 'status' => 'running', 'pid' => null, 'exit_code' => null,
                'signal' => null, 'error' => null, 'started_at' => self::now(), 'ended_at' => null, 'duration_ms' => null,
                'out' => ['stdout' => '', 'stderr' => ''], 'dropped' => ['stdout' => 0, 'stderr' => 0], 'script' => $script,
            ];
            $this->s['commandOrder'][] = $cid;
            $run['command'] = $cid;
            $this->s['startRuns'][$wf] = $run;
        }
        $this->send(202, ['command' => $this->view($this->s['commands'][$run['command']])]);
    }

    private function commandRow(string $id): bool
    {
        if (!$this->isUuid($id)) {
            return false;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return false;
        }
        return true;
    }

    private function listCommands(string $id): void
    {
        if (!$this->commandRow($id)) {
            return;
        }
        $out = [];
        foreach ($this->s['commandOrder'] as $cid) {
            $x = $this->s['commands'][$cid];
            if ($x['sandbox'] === $id) {
                $out[] = $this->view($x);
            }
        }
        $this->send(200, ['commands' => $out]);
    }

    /** One step of the command's script: its output so far, and perhaps its end. */
    private function advance(string $cid): void
    {
        $x = $this->s['commands'][$cid];
        if ($x['status'] !== 'running') {
            return;
        }
        $x['pid'] ??= 4242;
        if ($x['script'] !== []) {
            $step = array_shift($x['script']);
            foreach (['stdout', 'stderr'] as $k) {
                $buf = $x['out'][$k] . ($step[$k] ?? '');
                $keep = $this->s['keepBytes'];
                if (\strlen($buf) > $keep) { // only the last keepBytes are kept: what goes before is lost
                    $drop = \strlen($buf) - $keep;
                    $x['dropped'][$k] += $drop;
                    $buf = substr($buf, $drop);
                }
                $x['out'][$k] = $buf;
            }
            if (isset($step['lost'])) {
                $x['status'] = 'lost';
                $x['error'] = $step['lost'];
            }
            if (\array_key_exists('exit', $step)) {
                $x['status'] = 'exited';
                $x['exit_code'] = $step['exit'];
            }
            if ($x['status'] !== 'running') {
                $x['ended_at'] = self::now();
                $x['duration_ms'] = 1234.5;
            }
        }
        $this->s['commands'][$cid] = $x;
    }

    private function getCommand(string $id, string $cid): void
    {
        if (!$this->commandRow($id)) {
            return;
        }
        $x = $this->s['commands'][$cid] ?? null;
        if ($x === null || $x['sandbox'] !== $id) {
            $this->answer(self::A['command_not_found']);
            return;
        }
        $nums = [];
        foreach (['stdout_offset' => 2 ** 53, 'stderr_offset' => 2 ** 53, 'wait_ms' => 20000] as $k => $most) {
            $v = $this->query[$k] ?? '0';
            if (preg_match('/^\d+$/', $v) !== 1 || (int) $v > $most) {
                $this->validationError('An offset is a whole number, wait_ms 0 to 20000', 'query');
                return;
            }
            $nums[$k] = (int) $v;
        }
        $this->advance($cid);
        $x = $this->s['commands'][$cid];
        $out = ['command' => $this->view($x)];
        foreach (['stdout', 'stderr'] as $k) {
            $asked = $nums[$k . '_offset'];
            $base = $x['dropped'][$k];
            $end = $base + \strlen($x['out'][$k]);
            $from = min(max($asked, $base), $end);
            $upto = min($from + $this->s['maxOutputBytes'], $end);
            $out[$k] = substr($x['out'][$k], $from - $base, $upto - $from);
            $out[$k . '_offset'] = $from;
            $out[$k . '_next'] = $upto;
            $out[$k . '_lost'] = $asked < $base ? $base - $asked : 0;
            $out[$k . '_more'] = $upto < $end;
        }
        $this->send(200, $out);
    }

    private function deleteCommand(string $id, string $cid): void
    {
        if (!$this->commandRow($id)) {
            return;
        }
        $sig = strtoupper($this->query['signal'] ?? '');
        $sig = $sig === '' ? 'TERM' : (str_starts_with($sig, 'SIG') ? substr($sig, 3) : $sig);
        if (!isset(self::SIGNAL_NUMBERS[$sig])) {
            $this->validationError('signal is one of TERM, KILL, INT, HUP, QUIT, USR1, USR2', 'signal');
            return;
        }
        $x = $this->s['commands'][$cid] ?? null;
        if ($x === null || $x['sandbox'] !== $id) {
            $this->answer(self::A['command_not_found']);
            return;
        }
        if ($x['status'] === 'running') {
            $x['status'] = 'exited';
            $x['signal'] = self::SIGNAL_NUMBERS[$sig];
            $x['ended_at'] = self::now();
            $x['duration_ms'] = 25.4;
            $x['script'] = [];
            $this->s['commands'][$cid] = $x;
        }
        $this->send(202, ['command' => $this->view($x)]);
    }

    // -- snapshots, forks and the egress log ---------------------------------------------------------------

    /**
     * A snapshot of the project, as the take records it: available, unless $snap says otherwise.
     *
     * @param array<string, mixed> $snap
     *
     * @return array<string, mixed> the snapshot as the API answers it
     */
    public function addSnapshot(string $project, array $snap = []): array
    {
        $id = self::uuid();
        $s = $snap + ['name' => null, 'sandbox_id' => self::uuid(), 'template' => 'ubuntu-node', 'status' => 'available',
            'vcpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 4, 'size_bytes' => 1234567890, 'created_at' => self::now()];
        $s = ['id' => $id] + $s;
        // GBP 0.07 per GB-month of its size
        $s['price'] ??= ['currency' => 'GBP', 'per_gb_month' => 0.07,
            'per_month' => \is_int($s['size_bytes']) ? round($s['size_bytes'] * 0.07 / 1024 ** 3, 4) : null];
        $this->s['snapshots'][$id] = ['snap' => $s, 'project' => $project, 'deleted' => false];
        return $s;
    }

    /** The project's snapshot, not deleted. */
    private function liveSnapshot(string $id): ?array
    {
        $r = $this->s['snapshots'][$id] ?? null;
        return $r !== null && $r['project'] === $this->who && !$r['deleted'] ? $r : null;
    }

    private function isSnapshotId(string $id): bool
    {
        if (preg_match('/^' . self::UUID . '$/i', $id) === 1) {
            return true;
        }
        $this->validationError('A snapshot id is a UUID (see GET /v1/sandboxes/snapshots)', 'snapshot_id');
        return false;
    }

    /** A command running in the sandbox: the sandbox service takes no snapshot and makes no copy meanwhile. */
    private function busy(string $id): bool
    {
        foreach ($this->s['commands'] as $x) {
            if ($x['sandbox'] === $id && $x['status'] === 'running') {
                return true;
            }
        }
        return false;
    }

    private function getSnapshots(): void
    {
        if ($this->s['pending']['snapshots'] > 0) {
            $this->s['pending']['snapshots']--;
            $this->send(202, self::pending('sandbox-snapshots-' . $this->who . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $out = [];
        foreach ($this->s['snapshots'] as $r) {
            if ($r['project'] === $this->who && !$r['deleted']) {
                $out[] = $r['snap'];
            }
        }
        $this->send(200, ['snapshots' => $out]);
    }

    private function getSnapshot(string $sid): void
    {
        if (!$this->isSnapshotId($sid)) {
            return;
        }
        $r = $this->liveSnapshot($sid);
        if ($r === null) {
            $this->answer(self::A['snapshot_not_found']);
            return;
        }
        if ($this->s['pending']['snapshotGet'] > 0) {
            $this->s['pending']['snapshotGet']--;
            $this->send(202, self::pending('sandbox-snapshot-get-' . $sid . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $this->send(200, $r['snap']);
    }

    private function postSnapshot(string $id): void
    {
        // a take's body (strict, optional)
        if (!$this->isUuid($id)) {
            return;
        }
        $b = $this->body;
        if ($b !== null && (!\is_array($b) || array_diff(array_keys($b), ['name']) !== [])) {
            $this->validationError('Unrecognized key(s) in object');
            return;
        }
        $name = $b['name'] ?? null;
        if ($name !== null && (!\is_string($name) || trim($name) === '' || \strlen(trim($name)) > 255)) {
            $this->validationError('String must contain at least 1 character(s)', 'name');
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting'] || $r['sb']['status'] === 'suspended') {
            $this->answer(self::A['snapshot_not_possible']);
            return;
        }
        // one take at a time per sandbox: one workflow id
        $wf = 'sandbox-snapshot-' . $id;
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->send(409, ['error' => ['code' => 'snapshot_in_progress', 'message' => 'A snapshot of this sandbox is already being taken.',
                'hint' => 'Wait for it (GET ' . self::requestPath($wf) . '), then try again.']]);
            return;
        }
        $failure = $this->s['nextSnapshotFailure'];
        $this->s['nextSnapshotFailure'] = null;
        if ($failure === null && $this->busy($id)) {
            $failure = self::A['snapshot_busy'];
        }
        if ($failure === null) {
            $held = 0;
            foreach ($this->s['snapshots'] as $s) {
                $held += $s['project'] === $this->who && !$s['deleted'] ? 1 : 0;
            }
            if ($held >= self::SNAPSHOT_LIMIT) {
                $failure = self::A['snapshot_limit'];
            }
        }
        $args = ['project' => $this->who, 'sandbox' => $id, 'name' => $name === null ? null : trim($name), 'template' => $r['sb']['template']];
        if ($this->s['pending']['snapshot'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['snapshot'], 'typ' => 'snapshot',
                'failure' => $failure, 'do' => $failure === null ? ['snapshot', $args] : null, 'value' => null];
            $this->s['pending']['snapshot'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 201 with the snapshot once it is taken, or why it was not. It also shows in GET /v1/sandboxes/snapshots once it is taken.'));
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(201, $this->takeSnapshot($args));
    }

    /** @param array<string, mixed> $a */
    private function takeSnapshot(array $a): array
    {
        $this->s['snapshotsTaken']++;
        return $this->addSnapshot($a['project'], ['name' => $a['name'], 'sandbox_id' => $a['sandbox'], 'template' => $a['template']]);
    }

    private function deleteSnapshot(string $sid): void
    {
        // no body, no billing gate
        if (!$this->isSnapshotId($sid) || !$this->emptyBodyOrRefuse()) {
            return;
        }
        $r = $this->liveSnapshot($sid);
        if ($r === null) {
            $this->answer(self::A['snapshot_not_found']);
            return;
        }
        if (\in_array($r['snap']['status'], ['creating', 'deleting'], true)) {
            $this->answer(self::A['snapshot_deleting']);
            return;
        }
        $wf = 'sandbox-snapshot-delete-' . $sid . '-' . self::uuid();
        if ($this->s['pending']['snapshotDelete'] > 0) {
            $this->s['snapshots'][$sid]['snap']['status'] = 'deleting';
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['snapshotDelete'], 'typ' => 'snapshotDelete',
                'failure' => null, 'do' => ['snapshotDelete', ['id' => $sid]], 'value' => null];
            $this->s['pending']['snapshotDelete'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 204 once the snapshot is gone, or why the delete failed. It disappears from GET /v1/sandboxes/snapshots when it is gone.'));
            return;
        }
        $this->dropSnapshot($sid);
        $this->send(204, null);
    }

    private function dropSnapshot(string $sid): ?array
    {
        $this->s['snapshots'][$sid]['deleted'] = true;
        return null;
    }

    private function postFork(string $id): void
    {
        // a fork's body (strict: no template, public, size or egress)
        if (!$this->isUuid($id)) {
            return;
        }
        $b = $this->body ?? [];
        if (!\is_array($b) || (array_is_list($b) && $b !== [])) {
            $this->validationError('Expected object, received array');
            return;
        }
        $unknown = array_diff(array_keys($b), ['name', 'timeout_s', 'env', 'max_spend', 'idle_pause_s']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        if (\array_key_exists('idle_pause_s', $b) && !self::idlePauseOk($b['idle_pause_s'])) {
            $this->validationError(self::IDLE_PAUSE_TEXT, 'idle_pause_s');
            return;
        }
        // the finite rule only: a copy is never given no end at its fork, and the copy's
        // lifetime is the caller's account's
        if (\array_key_exists('timeout_s', $b) && (!$this->timeoutOk($b['timeout_s'], true)
            || !$this->lifetimeOk($this->lifetimePolicy($this->who), $b['timeout_s'], false))) {
            return;
        }
        if (\array_key_exists('max_spend', $b) && !$this->spendCapOk($b['max_spend'])) {
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['not_running']);
            return;
        }
        $failure = $this->s['nextForkFailure'];
        $this->s['nextForkFailure'] = null;
        if ($failure === null && $this->busy($id)) {
            $failure = self::A['fork_not_now'];
        }
        $wf = 'sandbox-fork-' . self::uuid();
        $args = ['project' => $this->who, 'parent' => $id, 'body' => $b];
        if ($this->s['pending']['fork'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['fork'], 'typ' => 'fork',
                'failure' => $failure, 'do' => $failure === null ? ['fork', $args] : null, 'value' => null];
            $this->s['pending']['fork'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 201 with the new sandbox once it is running, or why the fork failed. It also shows up in GET /v1/sandboxes when it is ready.'));
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(201, $this->doFork($args));
    }

    /** @param array<string, mixed> $a */
    private function doFork(array $a): array
    {
        $this->s['forksMade']++;
        $o = $this->s['rows'][$a['parent']]['sb'];
        $b = $a['body'];
        // the copy takes the original's template and placement, its own name, lifetime and cap
        $sb = ['template' => $o['template'], 'forked_from' => $a['parent']];
        if (\is_string($b['name'] ?? null)) {
            $sb['name'] = $b['name'];
        }
        if (($o['public'] ?? false) === true) {
            $sb['public'] = true;
        }
        if (isset($b['max_spend'])) {
            $sb['max_spend'] = (float) $b['max_spend'];
            $sb['spend'] = 0.0;
        }
        // the API of 27 Nov 2026: the copy's own idle pause, else the original's
        if (\is_int($b['idle_pause_s'] ?? null) || isset($o['idle_pause_s'])) {
            $sb['idle_pause_s'] = $b['idle_pause_s'] ?? $o['idle_pause_s'];
        }
        $sb['expires_at'] = self::now((int) ($b['timeout_s'] ?? 3600));
        $id = $this->addSandbox($a['project'], $sb);
        if (isset($o['egress'])) {
            // the copy keeps the original's rules, from its own start
            $this->s['rows'][$id]['sb']['egress'] = ['updated_at' => $this->s['rows'][$id]['sb']['created_at']] + $o['egress'];
        }
        return $this->shown($id);
    }

    // -- resize and the audit log ------------------------------------------------------------------

    /** @param array<string, mixed> $egress */
    private function applyEgress(string $id, array $egress): array
    {
        $this->s['rows'][$id]['sb']['egress'] = $egress + ['updated_at' => self::now()];
        return ['id' => $id, 'egress' => $this->s['rows'][$id]['sb']['egress'], 'connections_closed' => $this->s['connectionsClosed']];
    }

    private function putEgress(string $id): void
    {
        // the egress policy (the create's egress rule), the live row (404; 409 sandbox_ending
        // while it is being deleted), then the change under the sandbox's one workflow id (409 egress_change_busy while
        // one runs): 200 {id, egress, connections_closed}, or 202 while it runs
        if (!$this->isUuid($id)) {
            return;
        }
        $egress = $this->egressPolicy($this->body, true);
        if ($egress === null) {
            return;
        }
        $row = $this->live($id);
        if ($row === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($row['deleting']) {
            $this->answer(self::A['egress_ending']);
            return;
        }
        $wf = 'sandbox-egress-rules-' . $id;
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->answer(self::A['egress_change_busy']);
            return;
        }
        $failure = match (true) {
            !$this->s['egressChangeOffered'] => self::A['egress_change_unavailable'],
            $row['sb']['status'] === 'suspended' => self::A['egress_suspended'],
            default => null,
        };
        if ($this->s['pending']['egress'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['egress'], 'typ' => 'egress', 'failure' => $failure,
                'do' => $failure === null ? ['egress', ['id' => $id, 'egress' => $egress]] : null, 'value' => null];
            $this->s['pending']['egress'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . " answers 200 with the sandbox's egress rules once they are changed, or why the change failed."));
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(200, $this->applyEgress($id, $egress));
    }

    /** @param array<string, mixed> $asked */
    private function applyResize(string $id, array $asked): array
    {
        $sb = $this->s['rows'][$id]['sb'];
        $from = ['vcpus' => $sb['vcpus'] ?? 1, 'memory_mb' => $sb['memory_mb'] ?? 1024];
        $to = $asked + $from;
        $to = ['vcpus' => $to['vcpus'], 'memory_mb' => $to['memory_mb']];
        $this->s['rows'][$id]['sb'] = $to + $sb;
        $busy = round(0.038 * $to['vcpus'] + 0.012 * $to['memory_mb'] / 1024, 6);
        return $this->shown($id) + ['resize' => ['from' => $from, 'to' => $to], 'price' => ['currency' => 'GBP',
            'cpu_per_vcpu_hour_busy' => 0.038, 'memory_per_gb_hour' => 0.012, 'included_disk_gb' => 10,
            'idle_per_hour' => round(0.012 * $to['memory_mb'] / 1024, 6), 'busy_per_hour' => $busy]];
    }

    private function postResize(string $id): void
    {
        // vcpus 1 to 4, memory_mb 1024 to 8192, at least one; one resize
        // at a time per sandbox (409 resize_busy)
        if (!$this->isUuid($id)) {
            return;
        }
        $b = $this->body;
        if (!\is_array($b) || array_is_list($b) && $b !== []) {
            $this->validationError('Expected object, received undefined');
            return;
        }
        $unknown = array_diff(array_keys($b), ['vcpus', 'memory_mb']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        if ($b === []) {
            $this->validationError('Send vcpus, memory_mb or both');
            return;
        }
        if (\array_key_exists('vcpus', $b) && (!\is_int($b['vcpus']) || $b['vcpus'] < 1 || $b['vcpus'] > 4)) {
            $this->validationError('vcpus is 1 to 4', 'vcpus');
            return;
        }
        if (\array_key_exists('memory_mb', $b) && (!\is_int($b['memory_mb']) || $b['memory_mb'] < 1024 || $b['memory_mb'] > 8192)) {
            $this->validationError('memory_mb is 1024 to 8192', 'memory_mb');
            return;
        }
        $row = $this->live($id);
        if ($row === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        // the free sandbox keeps its size
        if (($row['sb']['free'] ?? false) === true) {
            $this->answer(self::A['free_sandbox_size']);
            return;
        }
        if (!$this->s['resizeOffered']) {
            $this->answer(self::A['resize_not_available']);
            return;
        }
        // the sandbox service refuses a size outside the sandbox's own range
        $rr = $this->s['rows'][$id]['sb']['resize_range'] ?? null;
        if ($rr !== null) {
            $v = $b['vcpus'] ?? null;
            $m = $b['memory_mb'] ?? null;
            if (($v !== null && ($v < $rr['min_vcpus'] || $v > $rr['max_vcpus']))
                || ($m !== null && ($m < $rr['min_memory_mb'] || $m > $rr['max_memory_mb'] || ($m - $rr['min_memory_mb']) % $rr['memory_step_mb'] !== 0))) {
                $this->answer(self::A['resize_out_of_range']);
                return;
            }
        }
        $wf = 'sandbox-resize-' . $id;
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->answer(self::A['resize_busy']);
            return;
        }
        if ($this->s['pending']['resize'] > 0) {
            $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending']['resize'], 'typ' => 'resize', 'failure' => null,
                'do' => ['resize', ['id' => $id, 'body' => $b]], 'value' => null];
            $this->s['pending']['resize'] = 0;
            $this->send(202, self::pending($wf, 'GET ' . self::requestPath($wf) . ' answers 200 with the sandbox at its new size once it is resized, or why it failed.'));
            return;
        }
        $this->send(200, $this->applyResize($id, $b));
    }

    // -- the API of 27 Nov 2026: a sandbox's lifecycle --------

    private function lifecycleView(string $id): array
    {
        $sb = $this->s['rows'][$id]['sb'];
        return [
            'id' => $id, 'status' => $sb['status'], 'idle_pause_s' => $sb['idle_pause_s'] ?? null,
            'idle_pause_changeable' => $this->s['idlePauseChangeable'], 'created_at' => $sb['created_at'],
            'expires_at' => $sb['expires_at'], 'max_expires_at' => $this->maxExpiresAt($sb),
            'spend' => $sb['spend'] ?? 0, 'max_spend' => $sb['max_spend'] ?? null, 'spend_updated_at' => $sb['spend_updated_at'] ?? null,
            'key_spend_cap' => null,
        ];
    }

    private function getLifecycle(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($this->s['pending']['lifecycleRead'] > 0) {
            $this->s['pending']['lifecycleRead']--;
            $this->send(202, self::pending('sandbox-get-' . $id . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $this->send(200, $this->lifecycleView($id));
    }

    private function putLifecycle(string $id): void
    {
        // a lifecycle change's body (strict): timeout_s the extend's, max_spend the create's or null, idle_pause_s
        if (!$this->isUuid($id)) {
            return;
        }
        $b = $this->body;
        if (!\is_array($b) || (array_is_list($b) && $b !== [])) {
            $this->validationError('Expected object, received ' . get_debug_type($b));
            return;
        }
        $unknown = array_diff(array_keys($b), ['timeout_s', 'max_spend', 'idle_pause_s']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        // the extend's finite rule only: never 0, no end is asked of an extend
        $t = $b['timeout_s'] ?? null;
        if (\array_key_exists('timeout_s', $b) && !$this->timeoutOk($t, true)) {
            return;
        }
        $hasCap = \array_key_exists('max_spend', $b);
        $m = $b['max_spend'] ?? null;
        if ($hasCap && $m !== null && !$this->spendCapOk($m)) {
            return;
        }
        $hasIdle = \array_key_exists('idle_pause_s', $b);
        if ($hasIdle && !self::idlePauseOk($b['idle_pause_s'])) {
            $this->validationError(self::IDLE_PAUSE_TEXT, 'idle_pause_s');
            return;
        }
        if ($b === []) {
            $this->validationError('Send timeout_s, max_spend or idle_pause_s (a field left out stays as it is)');
            return;
        }
        if ($hasIdle && !$this->s['idlePauseChangeable']) {
            $this->answer(self::A['idle_pause_not_changeable']);
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['deleting']);
            return;
        }
        // the free sandbox costs nothing, and its lifetime is its own; any other's is
        // the caller's account's
        $free = ($r['sb']['free'] ?? false) === true;
        if ($free && $hasCap) {
            $this->answer(self::A['free_no_max_spend']);
            return;
        }
        if (\is_int($t) && !$this->lifetimeOk($this->lifetimePolicy($this->who, $free), $t, ($r['sb']['volumes'] ?? []) !== [])) {
            return;
        }
        $spend = $r['sb']['spend'] ?? 0;
        if ($m !== null && $m <= $spend) {
            $a = self::A['max_spend_below_spend'];
            $a[2] = sprintf('That max_spend (GBP %s) is not above what the sandbox has cost so far (GBP %s), so it would be deleted at once. Nothing changed.', $m, $spend);
            $this->answer($a);
            return;
        }
        $wf = 'sandbox-lifecycle-' . $id; // one change per sandbox at a time
        if ($this->busy409($wf, 'lifecycle_busy', "A change of this sandbox's lifecycle is already under way.")) {
            return;
        }
        $failure = $this->s['nextChangeFailure']['lifecycle'];
        $this->s['nextChangeFailure']['lifecycle'] = null;
        $args = ['id' => $id, 'body' => $b];
        if ($this->s['pending']['lifecycle'] > 0) {
            $this->pendingChange($wf, 'lifecycle', $failure, $args, 'GET ' . self::requestPath($wf) . " answers 200 with the sandbox's lifecycle once the change is made, or why it failed. Do not send another change of it meanwhile (409 lifecycle_busy).");
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(200, $this->applyLifecycle($args));
    }

    /** @param array<string, mixed> $a */
    private function applyLifecycle(array $a): array
    {
        $id = $a['id'];
        $b = $a['body'];
        $sb = $this->s['rows'][$id]['sb'];
        $changed = [];
        if (\array_key_exists('idle_pause_s', $b)) {
            $changed['idle_pause_s'] = ['from' => $sb['idle_pause_s'] ?? null, 'to' => $b['idle_pause_s']];
            $sb['idle_pause_s'] = $b['idle_pause_s'];
        }
        if (\array_key_exists('max_spend', $b)) {
            $changed['max_spend'] = ['from' => $sb['max_spend'] ?? null, 'to' => $b['max_spend']];
            $sb['max_spend'] = $b['max_spend'];
        }
        if (\array_key_exists('timeout_s', $b) && ($sb['expires_at'] ?? null) === null) {
            // a sandbox with no end keeps it: nothing is extended
            $changed['expires_at'] = ['from' => null, 'to' => null, 'capped' => false, 'extended' => false];
        } elseif (\array_key_exists('timeout_s', $b)) {
            // the extend's own rule: never shorter, never past the caller's longest life from its start, while it has one
            $policy = $this->lifetimePolicy($this->s['rows'][$id]['project'], ($sb['free'] ?? false) === true);
            $from = $sb['expires_at'];
            $most = $policy['maxLife'] === null ? null : strtotime($sb['created_at']) + $policy['maxLife'];
            $want = time() + $b['timeout_s'];
            $to = max($want, strtotime($from));
            if ($most !== null) {
                $to = min($to, $most);
            }
            $sb['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', $to);
            $changed['expires_at'] = ['from' => $from, 'to' => $sb['expires_at'], 'capped' => $most !== null && $want > $most, 'extended' => $to > strtotime($from)];
        }
        $this->s['rows'][$id]['sb'] = $sb;
        return $this->lifecycleView($id) + ['changed' => (object) $changed];
    }

    // -- the API of 27 Nov 2026: the account's limits ------------------

    private function getLimits(): void
    {
        if ($this->s['pending']['limits'] > 0) {
            $this->s['pending']['limits']--;
            $this->send(202, self::pending('sandbox-limits-' . $this->who . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $used = ['sandboxes' => 0, 'vcpus' => 0, 'memory_mb' => 0, 'disk_gb' => 0];
        $by = ['starting' => 0, 'running' => 0, 'paused' => 0, 'suspended' => 0];
        foreach ($this->s['rows'] as $r) {
            if ($r['project'] !== $this->who || $r['deleted']) {
                continue;
            }
            $used['sandboxes']++;
            $used['vcpus'] += $r['sb']['vcpus'] ?? 1;
            $used['memory_mb'] += $r['sb']['memory_mb'] ?? 1024;
            $used['disk_gb'] += $r['sb']['disk_gb'] ?? 4;
            if (isset($by[$r['sb']['status']])) {
                $by[$r['sb']['status']]++;
            }
        }
        $limits = $this->s['limitsOf'];
        $snaps = 0;
        foreach ($this->s['snapshots'] as $x) {
            $snaps += $x['project'] === $this->who && !$x['deleted'] ? 1 : 0;
        }
        $available = [];
        foreach ($limits as $k => $l) {
            $available[$k] = max(0, $l - $used[$k]);
        }
        $view = [
            'limits' => $limits, 'used' => $used, 'available' => $available, 'by_status' => $by,
            'snapshots' => ['limit' => self::SNAPSHOT_LIMIT, 'used' => $snaps],
            'counted' => 'Every sandbox of your account that is starting, running, paused or suspended counts against these limits, with its vCPUs, memory and disk; a sandbox that has ended or been deleted does not. A sandbox asleep (idle_pause_s) still counts.',
            'raise' => "To raise a limit, write to support@redu.cloud with your account's email and the limits you need.",
        ];
        // 1 Dec 2026: how long this account's sandboxes may live, and its free sandbox
        if ($this->s['limitsLifetime']) {
            $policy = $this->lifetimePolicy($this->who);
            $view['max_lifetime_s'] = $policy['maxTimeout'];
            $view['no_end'] = $policy['noEnd'] === true;
        }
        if ($this->s['limitsFree']) {
            $view['free_sandbox'] = $this->freeView();
        }
        $this->send(200, $view);
    }

    /** Whether the account can have its free sandbox now, and its hours this month. */
    private function freeView(): array
    {
        $used = round((float) $this->s['freeHoursUsed'], 2);
        $refusal = $this->s['freeRefusal'];
        return [
            'available' => $refusal === null,
            'reason' => $refusal === null ? null : ['code' => $refusal[1], 'message' => $refusal[2]] + ($refusal[3] !== '' ? ['hint' => $refusal[3]] : []),
            'size' => self::FREE_SIZE, 'hours_per_month' => self::FREE_HOURS, 'hours_used' => $used,
            'hours_left' => max(0.0, round(self::FREE_HOURS - $used, 2)), 'month' => gmdate('Y-m'),
            'resets_at' => self::nextMonthStart(), 'sandbox_id' => $this->liveFree($this->who),
            'counted' => "Running and paused time counts (asleep is paused); suspended time does not. 50 hours a calendar month (UTC), across the account's free sandboxes of that month.",
            'at_limit' => "When the month's 50 hours are used, the free sandbox is deleted (within a few minutes) and no new one can be made until the 1st of the next month (UTC).",
            // the longest it lives after its create, extends included: 30 days, never no end (its free)
            'max_lifetime_s' => $this->lifetimePolicy($this->who, true)['maxTimeout'],
        ];
    }

    // -- 1 Dec 2026: lifetimes and the free sandbox's
    // gate ----------------------------------------------------------

    /** The platform's longest life in seconds, or null: no cap (and no end offered to an account with a card). */
    private function platformMaxS(): ?int
    {
        $days = (int) $this->s['maxLifetimeDays'];
        return $days === 0 ? null : $days * 86400;
    }

    /**
     * A sandbox's view max_expires_at: the platform's longest life after its start; null for a sandbox with no
     * end (its expires_at null), or where the platform has no cap.
     *
     * @param array<string, mixed> $sb
     */
    private function maxExpiresAt(array $sb): ?string
    {
        $max = $this->platformMaxS();
        if (($sb['expires_at'] ?? null) === null || $max === null) {
            return null;
        }
        return gmdate('Y-m-d\TH:i:s\Z', strtotime($sb['created_at']) + $max);
    }

    /**
     * An account's longest life (null: none), its largest finite timeout_s, and
     * whether it may ask for no end (true) or why not (needs_card, not_offered, not_for_free). With a card: the
     * platform's; with none, 30 days whatever the setting, and never no end; the account's free sandbox, whatever the
     * account, as one with no card, and never no end.
     *
     * @return array{maxLife: ?int, maxTimeout: int, noEnd: true|string}
     */
    private function lifetimePolicy(string $project, bool $free = false): array
    {
        $platform = $this->platformMaxS();
        if (!$free && \in_array($project, $this->s['cards'], true)) {
            return ['maxLife' => $platform, 'maxTimeout' => $platform ?? self::LIFETIME_CEILING_S, 'noEnd' => $platform === null ? true : 'not_offered'];
        }
        $most = $platform === null ? self::NO_CARD_LIFETIME_S : min($platform, self::NO_CARD_LIFETIME_S);
        return ['maxLife' => $most, 'maxTimeout' => $most, 'noEnd' => $free ? 'not_for_free' : ($platform === null ? 'needs_card' : 'not_offered')];
    }

    /** "2592000 (30 days)" */
    private static function secondsText(int $s): string
    {
        return sprintf('%d (%d days)', $s, (int) round($s / 86400));
    }

    /** NoEndNotOfferedText */
    private function noEndNotOfferedText(): string
    {
        return 'timeout_s 0 asks for a sandbox with no end, which is not offered yet: give timeout_s in seconds, 60 to '
            . self::secondsText($this->platformMaxS() ?? self::LIFETIME_CEILING_S) . '.';
    }

    /**
     * A refusal of timeout_s as a validation issue on that field, as the API answer one:
     * 400 validation_error whose message is the issue's.
     */
    private function timeoutIssue(string $message): void
    {
        $this->send(400, ['error' => ['code' => 'validation_error', 'message' => $message,
            'details' => [['code' => 'custom', 'path' => ['timeout_s'], 'message' => $message]]]]);
    }

    /**
     * The validator's rule for timeout_s, the platform's only: a create's or an extend's (0 asks for no end, where the
     * platform offers it), a fork's or a lifecycle change's (60 and up).
     * False after answering 400.
     */
    private function timeoutOk(mixed $t, bool $finite): bool
    {
        if (!\is_int($t)) {
            $this->timeoutIssue('Expected number, received ' . get_debug_type($t));
            return false;
        }
        $offered = $this->platformMaxS() === null;
        if ($t === 0 && !$finite) {
            if ($offered) {
                return true;
            }
            $this->timeoutIssue($this->noEndNotOfferedText());
            return false;
        }
        if ($t < 60) {
            $this->timeoutIssue('timeout_s is at least 60' . (!$finite && $offered ? ', or 0 for a sandbox with no end' : '') . '.');
            return false;
        }
        $most = $this->platformMaxS() ?? self::LIFETIME_CEILING_S;
        if ($t > $most) {
            $this->timeoutIssue('timeout_s is at most ' . self::secondsText($most));
            return false;
        }
        return true;
    }

    /**
     * The caller's account's own rule after the validator: timeout_s 0 only where the account
     * may have no end (403 no_end_needs_card without a card; 403 free_sandbox_options for the free sandbox) and the
     * sandbox has no volume; a finite one at most the account's largest (30 days without a card, and for the free
     * sandbox: the no-card lifetime text and the free sandbox's lifetime text). False after answering.
     *
     * @param array{maxLife: ?int, maxTimeout: int, noEnd: true|string} $policy
     */
    private function lifetimeOk(array $policy, int $t, bool $volumes): bool
    {
        if ($t === 0) {
            if ($policy['noEnd'] === 'not_for_free') {
                $this->answer(self::A['free_no_end']);
            } elseif ($policy['noEnd'] === 'needs_card') {
                $this->answer(self::A['no_end_needs_card']);
            } elseif ($policy['noEnd'] !== true) {
                $this->timeoutIssue($this->noEndNotOfferedText());
            } elseif ($volumes) {
                $this->timeoutIssue(self::NO_END_WITH_VOLUMES_TEXT);
            } else {
                return true;
            }
            return false;
        }
        if ($t <= $policy['maxTimeout']) {
            return true;
        }
        $most = self::secondsText($policy['maxTimeout']);
        $this->timeoutIssue($policy['noEnd'] === 'not_for_free'
            ? "timeout_s is at most $most for the free sandbox: give a shorter timeout_s, or create a paid sandbox for a longer life."
            : "timeout_s is at most $most for an account with no card: add a payment method for longer lives, or give a shorter timeout_s.");
        return false;
    }

    /** A create or an extend that asked for no end while it cannot be given, once. */
    private function takeNoEndDown(int $t): ?array
    {
        if ($t !== 0 || !$this->s['noEndDown']) {
            return null;
        }
        $this->s['noEndDown'] = false;
        return self::A['no_end_unavailable'];
    }

    /**
     * The create is the free sandbox when its body says "free": true, or, from an account with no card, when it does
     * not say "free": false. Then, in order: the account's free tier (its refusal), the options the free sandbox takes
     * (403 free_sandbox_options: the free sandbox's create check, no end included), the redu MCP's signature (403
     * free_sandbox_mcp_only: an SDK's request never carries one), one free create at a time (409
     * free_sandbox_creating), one free sandbox at a time (403 free_sandbox_exists) and the month's hours (402
     * free_sandbox_hours_used).
     *
     * @param array<string, mixed> $b
     *
     * @return array{0: bool, 1: bool} whether the create is the free sandbox, and whether it goes on (false: answered)
     */
    private function freeGate(array $b): array
    {
        $card = \in_array($this->who, $this->s['cards'], true);
        if (!(($b['free'] ?? null) === true || (!\array_key_exists('free', $b) && !$card))) {
            return [false, true];
        }
        $other = \array_key_exists('snapshot', $b)
            || (\array_key_exists('vcpus', $b) && $b['vcpus'] !== self::FREE_SIZE['vcpus'])
            || (\array_key_exists('memory_mb', $b) && $b['memory_mb'] !== self::FREE_SIZE['memory_mb'])
            || \array_key_exists('disk_gb', $b) || ($b['public'] ?? null) === true || \array_key_exists('network_id', $b)
            || \count($b['volumes'] ?? []) > 0 || \array_key_exists('max_spend', $b) || ($b['timeout_s'] ?? null) === 0;
        $id = $this->liveFree($this->who);
        $used = round((float) $this->s['freeHoursUsed'], 2);
        $refusal = match (true) {
            $this->s['freeRefusal'] !== null => $this->s['freeRefusal'],
            $other => self::A['free_sandbox_options'],
            !$this->s['mcpSigned'] => self::A['free_sandbox_mcp_only'],
            $this->s['freeCreating'] => [409, 'free_sandbox_creating', "This account's free sandbox is being created.",
                'GET /v1/sandboxes/requests/sandbox-create-' . self::uuid() . ' answers with it once it is running, or says why the create failed.'],
            $id !== null => [403, 'free_sandbox_exists', "This account already has its free sandbox ($id): one at a time.",
                "Use it, or delete it (DELETE /v1/sandboxes/$id) to make another; or " . self::CARD_HINT . '.'],
            $used >= self::FREE_HOURS => [402, 'free_sandbox_hours_used', "This account's free sandbox has used its 50 hours for this month ($used hours counted).",
                'A new one can be made from ' . self::nextMonthStart() . ' (the 1st, UTC); or ' . self::CARD_HINT . '.'],
            default => null,
        };
        if ($refusal !== null) {
            $this->answer($refusal);
            return [true, false];
        }
        return [true, true];
    }

    /** The project's live free sandbox, or null. */
    private function liveFree(string $project): ?string
    {
        foreach ($this->s['rows'] as $id => $r) {
            if ($r['project'] === $project && !$r['deleted'] && ($r['sb']['free'] ?? false) === true) {
                return (string) $id;
            }
        }
        return null;
    }

    /** The 1st of the next calendar month (UTC), when the hours count again. */
    private static function nextMonthStart(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', gmmktime(0, 0, 0, (int) gmdate('n') + 1, 1, (int) gmdate('Y')));
    }

    // -- the API of 27 Nov 2026: ended sandboxes (a sandbox's read with state=ended) ------

    /**
     * A sandbox of the project that ended $agoS seconds ago, as redu's record keeps it.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed> the ended sandbox as the API answers it
     */
    public function addEnded(string $project, array $extra = [], int $agoS = 60): array
    {
        $ended = time() - $agoS;
        $sb = $extra + ['id' => self::uuid(), 'name' => null, 'template' => 'ubuntu-node', 'status' => 'ended', 'vcpus' => 1, 'memory_mb' => 1024,
            'disk_gb' => 4, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $ended - 3600), 'ended_at' => gmdate('Y-m-d\TH:i:s\Z', $ended),
            'end_reason' => 'deleted', 'spend' => 0.01, 'max_spend' => null, 'readable_until' => gmdate('Y-m-d\TH:i:s\Z', $ended + 7 * 86400)];
        $this->s['ended'][$sb['id']] = ['sb' => $sb, 'project' => $project];
        return $sb;
    }

    /** A next_cursor: the last ended sandbox of a page. */
    private static function endedCursor(array $sb): string
    {
        return rtrim(strtr(base64_encode($sb['ended_at'] . '|' . $sb['id']), '+/', '-_'), '=');
    }

    private function listEnded(): void
    {
        $limitText = $this->query['limit'] ?? null;
        if ($limitText !== null && (preg_match('/^\d{1,3}$/', $limitText) !== 1 || (int) $limitText < 1 || (int) $limitText > 100)) {
            $this->validationError('limit is a whole number from 1 to 100', 'limit');
            return;
        }
        $limit = $limitText === null ? 50 : (int) $limitText;
        // newest end first
        $all = [];
        foreach ($this->s['ended'] as $e) {
            if ($e['project'] === $this->who) {
                $all[] = $e['sb'];
            }
        }
        usort($all, static fn (array $a, array $b): int => [$b['ended_at'], $b['id']] <=> [$a['ended_at'], $a['id']]);
        $start = 0;
        if (isset($this->query['cursor'])) {
            $i = null;
            foreach ($all as $k => $x) {
                if (self::endedCursor($x) === $this->query['cursor']) {
                    $i = $k;
                }
            }
            if ($i === null) {
                $this->validationError('cursor is the next_cursor of the last page of GET /v1/sandboxes?state=ended', 'cursor');
                return;
            }
            $start = $i + 1;
        }
        $page = \array_slice($all, $start, $limit);
        $more = \count($all) > $start + $limit;
        $this->send(200, ['sandboxes' => $page, 'next_cursor' => $more && $page !== [] ? self::endedCursor($page[\count($page) - 1]) : null]);
    }

    private function getEndedOne(string $id): void
    {
        $e = $this->s['ended'][$id] ?? null;
        if ($e === null || $e['project'] !== $this->who) {
            $this->answer(self::A['ended_not_found']);
            return;
        }
        $this->send(200, $e['sb']);
    }

    // -- the API of 27 Nov 2026: templates built from container images (a template build and the routes after
    // it) ------------------------------------------------------------------------------------

    private const BUILD_ACTIVE = ['queued', 'pulling', 'unpacking', 'building', 'uploading', 'registering'];

    private function buildView(array $b, ?string $log = null): array
    {
        // a built template is billed as stored data, as a snapshot is
        $v = $b + ['price' => ['currency' => 'GBP', 'per_gb_month' => 0.07,
            'per_month' => \is_int($b['size_bytes']) ? round($b['size_bytes'] * 0.07 / 1024 ** 3, 4) : null]];
        if ($log !== null) {
            $v['log'] = $log;
        }
        return $v;
    }

    private function postBuild(): void
    {
        // a template build's body (strict)
        $b = $this->body;
        if (!\is_array($b) || (array_is_list($b) && $b !== [])) {
            $this->validationError('Expected object, received ' . get_debug_type($b));
            return;
        }
        $unknown = array_diff(array_keys($b), ['name', 'image', 'vcpus', 'memory_mb', 'disk_gb', 'registry_auth']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        if (!\is_string($b['name'] ?? null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $b['name']) !== 1) {
            $this->validationError("name is 1 to 100 letters, digits, '.', '_' and '-', starting with a letter or a digit", 'name');
            return;
        }
        $img = $b['image'] ?? null;
        if (!\is_string($img) || \strlen($img) > 512 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/:]*(@sha256:[0-9a-f]{64})?$/D', $img) !== 1 || str_contains($img, '..')) {
            $this->validationError('image is a container image reference, such as python:3.12, ghcr.io/owner/app:1.0 or one with @sha256:<digest>; registry credentials go in registry_auth, never in image', 'image');
            return;
        }
        if (\array_key_exists('vcpus', $b) && (!\is_int($b['vcpus']) || $b['vcpus'] < 1 || $b['vcpus'] > 4)) {
            $this->validationError('vcpus is 1 to 4', 'vcpus');
            return;
        }
        if (\array_key_exists('memory_mb', $b) && !\in_array($b['memory_mb'], [1024, 2048, 4096, 8192], true)) {
            $this->validationError('memory_mb is one of 1024, 2048, 4096, 8192', 'memory_mb');
            return;
        }
        if (\array_key_exists('disk_gb', $b) && (!\is_int($b['disk_gb']) || $b['disk_gb'] < 1 || $b['disk_gb'] > 10)) {
            $this->validationError('disk_gb is 1 to 10', 'disk_gb');
            return;
        }
        if (\array_key_exists('registry_auth', $b)) {
            $ra = $b['registry_auth'];
            $ok = static fn (mixed $v): bool => \is_string($v) && \strlen($v) >= 1 && \strlen($v) <= 4096;
            if (!\is_array($ra) || array_diff(array_keys($ra), ['username', 'password']) !== [] || !$ok($ra['username'] ?? null) || !$ok($ra['password'] ?? null)) {
                // a refusal never echoes the credentials
                $this->validationError('registry_auth is { username, password }, each 1 to 4096 characters', 'registry_auth');
                return;
            }
        }
        // one build at a time per account, and a name the account has once
        foreach ($this->s['builds'] as $x) {
            if ($x['project'] === $this->who && \in_array($x['build']['status'], self::BUILD_ACTIVE, true)) {
                $this->answer(self::A['template_build_in_progress']);
                return;
            }
        }
        foreach ($this->s['privateTemplates'] as $t) {
            if ($t['project'] === $this->who && $t['name'] === $b['name']) {
                $this->answer(self::A['template_name_taken']);
                return;
            }
        }
        $failure = $this->s['nextChangeFailure']['build'];
        $this->s['nextChangeFailure']['build'] = null;
        // the credentials are used for the build and kept nowhere: not in the args either
        $args = ['project' => $this->who, 'name' => $b['name'], 'image' => $img, 'vcpus' => $b['vcpus'] ?? null,
            'memory_mb' => $b['memory_mb'] ?? 1024, 'disk_gb' => $b['disk_gb'] ?? null];
        $wf = 'sandbox-template-build-' . self::uuid();
        if ($this->s['pending']['build'] > 0) {
            $this->pendingChange($wf, 'build', $failure, $args, 'GET ' . self::requestPath($wf) . ' answers 201 with the build once the platform has accepted it, or why it did not. GET /v1/sandboxes/templates/builds lists it then.');
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(201, $this->acceptBuild($args));
    }

    /** @param array<string, mixed> $a */
    private function acceptBuild(array $a): array
    {
        $build = ['id' => self::uuid(), 'name' => $a['name'], 'image' => $a['image'], 'status' => 'queued', 'template_id' => null,
            'digest' => null, 'error' => null, 'size_bytes' => null, 'vcpus' => $a['vcpus'], 'memory_mb' => $a['memory_mb'],
            'disk_gb' => $a['disk_gb'], 'cancel_requested' => false, 'created_at' => self::now(), 'started_at' => null, 'finished_at' => null];
        $this->s['builds'][$build['id']] = ['build' => $build, 'project' => $a['project'], 'log' => ''];
        return $this->buildView($build);
    }

    /**
     * A build ends: done, with a template of its account's (a create can name it by its id or its name), or failed; or
     * it reaches registering, where a cancel no longer stops it.
     *
     * @return array<string, mixed> the build as the platform keeps it
     */
    public function finishBuild(string $buildId, string $status = 'done'): array
    {
        $e = $this->s['builds'][$buildId];
        $b = $e['build'];
        $b['status'] = $status;
        $b['started_at'] ??= self::now();
        if ($status === 'registering') {
            $e['log'] .= "pulling\nunpacking\nbuilding\nuploading\nregistering\n";
        } else {
            $b['finished_at'] = self::now();
            if ($status === 'done') {
                $b['template_id'] = self::uuid();
                $b['digest'] = 'sha256:' . str_repeat('a', 64);
                $b['size_bytes'] = 536870912;
                $this->s['privateTemplates'][$b['template_id']] = ['project' => $e['project'], 'name' => $b['name'], 'snapshots' => []];
                $this->s['templates'][] = ['id' => $b['template_id'], 'name' => $b['name'], 'vcpus' => $b['vcpus'] ?? 1,
                    'memory_mb' => $b['memory_mb'] ?? 1024, 'disk_gb' => $b['disk_gb'] ?? 4];
                $e['log'] .= "pulling\nunpacking\nbuilding\nuploading\nregistering\ndone\n";
            } else {
                $b['error'] = 'The image could not be pulled: no such image.';
                $e['log'] .= "pulling\nfailed\n";
            }
        }
        $e['build'] = $b;
        $this->s['builds'][$buildId] = $e;
        return $b;
    }

    private function getBuilds(): void
    {
        $out = [];
        foreach (array_reverse($this->s['builds']) as $x) {
            if ($x['project'] === $this->who) {
                $out[] = $this->buildView($x['build']);
            }
        }
        $this->send(200, ['builds' => $out]);
    }

    private function buildId(string $buildId): bool
    {
        if (preg_match('/^' . self::UUID . '$/i', $buildId) === 1) {
            return true;
        }
        $this->validationError('A build id is a UUID (see GET /v1/sandboxes/templates/builds)', 'build_id');
        return false;
    }

    private function getBuild(string $buildId): void
    {
        if (!$this->buildId($buildId)) {
            return;
        }
        $e = $this->s['builds'][$buildId] ?? null;
        if ($e === null || $e['project'] !== $this->who) {
            $this->answer(self::A['template_build_not_found']);
            return;
        }
        if ($this->s['buildFinishesOnRead'] && \in_array($e['build']['status'], self::BUILD_ACTIVE, true)) {
            $this->finishBuild($buildId);
            $e = $this->s['builds'][$buildId];
        }
        $this->send(200, $this->buildView($e['build'], $e['log']));
    }

    private function deleteBuild(string $buildId): void
    {
        if (!$this->buildId($buildId) || !$this->emptyBodyOrRefuse()) {
            return;
        }
        $e = $this->s['builds'][$buildId] ?? null;
        if ($e === null || $e['project'] !== $this->who) {
            $this->answer(self::A['template_build_not_found']);
            return;
        }
        $status = $e['build']['status'];
        if ($status === 'registering') {
            $this->send(202, ['id' => $buildId, 'status' => 'finishing',
                'message' => 'The build was registering its template, which a cancel no longer stops: it will be done in a moment, and its template is billed as stored data until you delete it.',
                'hint' => 'Read it at GET /v1/sandboxes/templates/builds/:build_id, then delete its template with DELETE /v1/sandboxes/templates/:template_id.']);
            return;
        }
        if (\in_array($status, self::BUILD_ACTIVE, true)) {
            $this->s['builds'][$buildId]['build']['cancel_requested'] = true;
            $this->send(202, ['id' => $buildId, 'status' => 'cancelling', 'message' => 'The build stops at its next step and cleans up after itself; it then reads failed. Delete it again to forget it.']);
            return;
        }
        unset($this->s['builds'][$buildId]);
        $this->send(204, null);
    }

    private function deletePrivateTemplate(string $templateId): void
    {
        if (preg_match('/^' . self::UUID . '$/i', $templateId) !== 1) {
            $this->validationError('A template id is a UUID: the template_id of one of your builds (see GET /v1/sandboxes/templates/builds)', 'template_id');
            return;
        }
        if (!$this->emptyBodyOrRefuse()) {
            return;
        }
        $t = $this->s['privateTemplates'][$templateId] ?? null;
        if ($t === null || $t['project'] !== $this->who) {
            $this->answer(self::A['private_template_not_found']);
            return;
        }
        // the route names the snapshots that need it
        $failure = $t['snapshots'] !== [] ? [...self::A['template_in_use'], ['snapshots' => $t['snapshots']]] : null;
        $wf = 'sandbox-template-delete-' . $templateId . '-' . self::uuid();
        if ($this->s['pending']['templateDelete'] > 0) {
            $this->pendingChange($wf, 'templateDelete', $failure, ['id' => $templateId], 'GET ' . self::requestPath($wf) . ' answers 204 once the template is gone, or why the delete failed.');
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->dropTemplate($templateId);
        $this->send(204, null);
    }

    private function dropTemplate(string $templateId): ?array
    {
        unset($this->s['privateTemplates'][$templateId]);
        $this->s['templates'] = array_values(array_filter($this->s['templates'], static fn (array $t): bool => $t['id'] !== $templateId));
        return null;
    }

    // -- the API of 27 Nov 2026: secrets bound to hosts -------------------------------------------

    private const IDLE_PAUSE_TEXT = 'idle_pause_s is a whole number of seconds from 0 (never) to 86400';

    private static function idlePauseOk(mixed $v): bool
    {
        return \is_int($v) && $v >= 0 && $v <= 86400;
    }

    /**
     * At most 16 (at least 1 at a create), each name once; never echoing a value. The
     * secrets as the platform takes them, or [message, path] after a refusal.
     *
     * @return array{0: bool, 1: mixed, 2: list<string|int>}
     */
    private static function checkSecrets(mixed $raw, bool $allowEmpty): array
    {
        if (!\is_array($raw) || !array_is_list($raw)) {
            return [false, 'Expected array', []];
        }
        if (!$allowEmpty && $raw === []) {
            return [false, 'secrets lists at least one secret, or is left out', []];
        }
        if (\count($raw) > 16) {
            return [false, 'At most 16 secrets', []];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $i => $x) {
            if (!\is_array($x) || (array_is_list($x) && $x !== []) || array_diff(array_keys($x), ['name', 'value', 'hosts']) !== []) {
                return [false, 'A secret is { name, value, hosts }', [$i]];
            }
            if (!\is_string($x['name'] ?? null) || preg_match('/^[A-Z_][A-Z0-9_]{0,63}$/D', $x['name']) !== 1) {
                return [false, "A secret's name is an env variable name: capitals, digits and _, not starting with a digit, at most 64", [$i, 'name']];
            }
            if (!\is_string($x['value'] ?? null) || preg_match('/^[\x20-\x7e]{1,8192}$/D', $x['value']) !== 1) {
                return [false, "A secret's value is 1 to 8192 printable ASCII characters (it goes into a request header)", [$i, 'value']];
            }
            $hosts = [];
            foreach (\is_array($x['hosts'] ?? null) ? $x['hosts'] : [] as $h) {
                $hosts[] = \is_string($h) ? rtrim(strtolower(trim($h)), '.') : '';
            }
            if (\count($hosts) < 1 || \count($hosts) > 16) {
                return [false, 'A secret lists 1 to 16 hosts', [$i, 'hosts']];
            }
            foreach ($hosts as $h) {
                if (preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $h) !== 1 || preg_match('/^[\d.]+$/D', $h) === 1) {
                    return [false, "A secret's host is a host name such as api.anthropic.com: no wildcards", [$i, 'hosts']];
                }
            }
            if (isset($seen[$x['name']])) {
                return [false, "Each secret's name may be given once", [$i, 'name']];
            }
            $seen[$x['name']] = true;
            $out[] = ['name' => $x['name'], 'value' => $x['value'], 'hosts' => array_values(array_unique($hosts))];
        }
        return [true, $out, []];
    }

    private function changeSecrets(string $id, string $method): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $list = [];
        if ($method === 'PUT') {
            $b = $this->body;
            if (!\is_array($b) || (array_is_list($b) && $b !== [])) {
                $this->validationError('Required', 'secrets');
                return;
            }
            $unknown = array_diff(array_keys($b), ['secrets']);
            if ($unknown !== []) {
                $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
                return;
            }
            [$ok, $v, $at] = self::checkSecrets($b['secrets'] ?? null, true);
            if (!$ok) {
                $this->validationError($v, 'secrets', ...$at);
                return;
            }
            $list = $v;
        } elseif (!$this->emptyBodyOrRefuse()) {
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['not_running']);
            return;
        }
        $wf = 'sandbox-secrets-' . $id;
        if ($this->busy409($wf, 'secrets_change_busy', "A change of this sandbox's secrets is already under way.")) {
            return;
        }
        $failure = $this->s['nextChangeFailure']['secrets'];
        $this->s['nextChangeFailure']['secrets'] = null;
        // the names and hosts only: a value is never shown back
        $args = ['id' => $id, 'secrets' => array_map(static fn (array $x): array => ['name' => $x['name'], 'hosts' => $x['hosts']], $list)];
        if ($this->s['pending']['secrets'] > 0) {
            $this->pendingChange($wf, 'secrets', $failure, $args, 'GET ' . self::requestPath($wf) . " answers 200 with the sandbox's secrets (names and hosts) once they are changed, or why the change failed. Do not send another change of them meanwhile (409 secrets_change_busy).");
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(200, $this->applySecrets($args));
    }

    /** @param array<string, mixed> $a */
    private function applySecrets(array $a): array
    {
        $this->s['rows'][$a['id']]['sb']['secrets'] = $a['secrets'];
        return ['id' => $a['id'], 'secrets' => $a['secrets']];
    }

    // -- the API of 27 Nov 2026: SSH -----------------

    private const SSH_CONNECT_NOTE = 'To connect: add your public key (POST /v1/sandboxes/:id/ssh/keys), add the lines of known_hosts to ~/.ssh/known_hosts, add ssh_config to ~/.ssh/config, and run ssh.';
    private const STREAM_SSH_NOTE = "One SSH connection to the sandbox's SSH server, over a websocket: open url within 60 seconds, once.";
    private const STREAM_TERMINAL_NOTE = 'A root shell in the sandbox, over a websocket: open url within 60 seconds, once.';
    private const HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFakeHostKeyOfTheSandbox';
    private const STREAM_TERMINALS_NOT_CLOSED = 'This closes the web terminal only. A terminal opened through the platform (kind websocket) is not ended by it: it ends when its connection closes, after its idle_timeout_s with no byte either way (at most 3600 seconds), or when the sandbox is deleted. To end every session for certain, delete the sandbox.';

    private function sshView(string $id): array
    {
        $ssh = $this->s['rows'][$id]['ssh'] ?? ['server' => 'stopped', 'keys' => []];
        return [
            'id' => $id, 'server' => $ssh['server'], 'keys' => $ssh['keys'],
            'host_keys' => [['type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:' . str_repeat('H', 43), 'key' => self::HOST_KEY]],
            'known_hosts' => [$id . ' ' . self::HOST_KEY],
            'connect' => ['user' => 'root', 'host_key_alias' => $id, 'ssh' => "ssh -a -x $id", 'ssh_config' => "Host $id\n  User root\n  HostKeyAlias $id\n", 'note' => self::SSH_CONNECT_NOTE],
        ];
    }

    private function getSsh(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if (!$this->s['streams']) {
            $this->answer(self::A['ssh_unavailable']);
            return;
        }
        if ($this->s['pending']['sshRead'] > 0) {
            $this->s['pending']['sshRead']--;
            $this->send(202, self::pending('sandbox-ssh-get-' . $id . '-' . self::uuid(), 'Ask again in a moment.'));
            return;
        }
        $this->send(200, $this->sshView($id));
    }

    /** One line of a .pub file: its type, SHA256 fingerprint (as ssh-keygen -lf) and comment; null when it is not one. */
    private static function parsePublicKey(mixed $line): ?array
    {
        if (!\is_string($line) || preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) +([A-Za-z0-9+\/]+={0,3})(?: +(.*))?$/D', trim($line), $m) !== 1) {
            return null;
        }
        $fp = 'SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode($m[2], true), true)), '=');
        return ['type' => $m[1], 'fingerprint' => $fp, 'comment' => $m[3] ?? ''];
    }

    private function changeSshKeys(string $id, string $method): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        $add = null;
        $remove = null;
        $all = false;
        if ($method === 'POST') {
            // one line of a .pub file; a refusal never echoes the line
            $b = $this->body;
            if (!\is_array($b) || (array_is_list($b) && $b !== [])) {
                $this->validationError('key is one public key: the one line of a .pub file', 'key');
                return;
            }
            $unknown = array_diff(array_keys($b), ['key']);
            if ($unknown !== []) {
                $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
                return;
            }
            $add = self::parsePublicKey($b['key'] ?? null);
            if ($add === null) {
                $this->validationError('key is one public key: the one line of a .pub file, such as ssh-ed25519 AAAA... me@laptop', 'key');
                return;
            }
        } else {
            // fingerprint=SHA256:... or all=true, exactly one
            if (!$this->emptyBodyOrRefuse()) {
                return;
            }
            $unknown = array_diff(array_keys($this->query), ['fingerprint', 'all']);
            if ($unknown !== []) {
                $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
                return;
            }
            $fp = $this->query['fingerprint'] ?? null;
            $a = $this->query['all'] ?? null;
            if (($fp === null) === ($a === null)) {
                $this->validationError('Send fingerprint=SHA256:... to remove one key, or all=true to remove every key');
                return;
            }
            if ($a !== null && $a !== 'true') {
                $this->validationError('all=true removes every key', 'all');
                return;
            }
            if ($fp !== null) {
                $fp = str_replace(' ', '+', $fp);
                if (preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/D', $fp) !== 1) {
                    $this->validationError('fingerprint is a key\'s SHA256 fingerprint (SHA256: and 43 characters), as GET /v1/sandboxes/:id/ssh lists it', 'fingerprint');
                    return;
                }
                $remove = $fp;
            }
            $all = $a === 'true';
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['not_running']);
            return;
        }
        if ($add !== null && !$this->s['streams']) {
            $this->answer(self::A['ssh_unavailable']);
            return;
        }
        $wf = $all ? 'sandbox-ssh-revoke-' . $id : 'sandbox-ssh-keys-' . $id;
        // a removal of every key joins one that runs, never refused busy
        if (!$all && $this->busy409($wf, 'ssh_keys_busy', "A change of this sandbox's SSH keys is already under way.")) {
            return;
        }
        $failure = $this->s['nextChangeFailure']['ssh'];
        $this->s['nextChangeFailure']['ssh'] = null;
        $args = ['id' => $id, 'add' => $add, 'remove' => $remove, 'all' => $all];
        if ($this->s['pending']['ssh'] > 0) {
            $this->pendingChange($wf, 'ssh', $failure, $args, 'GET ' . self::requestPath($wf) . " answers 200 with the sandbox's SSH once its keys are changed, or why the change failed. Do not send another change of them meanwhile (409 ssh_keys_busy).");
            return;
        }
        if ($failure !== null) {
            $this->answer($failure);
            return;
        }
        $this->send(200, $this->applySsh($args));
    }

    /** @param array<string, mixed> $a */
    private function applySsh(array $a): array
    {
        $id = $a['id'];
        $ssh = $this->s['rows'][$id]['ssh'] ?? ['server' => 'stopped', 'keys' => []];
        if ($a['add'] !== null) {
            if (!\in_array($a['add']['fingerprint'], array_column($ssh['keys'], 'fingerprint'), true)) {
                $ssh['keys'][] = $a['add'];
            }
            $ssh['server'] = 'running';
        } elseif ($a['remove'] !== null) {
            $ssh['keys'] = array_values(array_filter($ssh['keys'], static fn (array $k): bool => $k['fingerprint'] !== $a['remove']));
            if ($ssh['keys'] === []) {
                $ssh['server'] = 'stopped';
            }
        } else {
            $ssh = ['server' => 'stopped', 'keys' => []];
            $this->s['openSessions'] = array_values(array_filter($this->s['openSessions'], static fn (array $x): bool => !($x['sandbox'] === $id && $x['kind'] === 'ssh')));
        }
        $this->s['rows'][$id]['ssh'] = $ssh;
        return $this->sshView($id);
    }

    private function postSsh(string $id): void
    {
        if (!$this->isUuid($id)) {
            return;
        }
        // idle_timeout_s 60 to 3600 (strict; no body is fine)
        $bad = $this->streamBodyError(['idle_timeout_s']);
        if ($bad) {
            return;
        }
        $r = $this->live($id);
        if ($r === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($r['deleting']) {
            $this->answer(self::A['not_running']);
            return;
        }
        if (!$this->s['streams']) {
            $this->answer(self::A['ssh_unavailable']);
            return;
        }
        $this->openStream($id, 'ssh');
    }

    /**
     * Strict, no body is fine. True after answering 400.
     *
     * @param list<string> $allowed
     */
    private function streamBodyError(array $allowed): bool
    {
        $b = $this->body;
        if ($b === null) {
            return false;
        }
        if (!\is_array($b) || (array_is_list($b) && $b !== [])) {
            $this->validationError('Expected object');
            return true;
        }
        $unknown = array_diff(array_keys($b), $allowed);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return true;
        }
        foreach (['cols', 'rows'] as $k) {
            if (\array_key_exists($k, $b) && (!\is_int($b[$k]) || $b[$k] < 1 || $b[$k] > 1000)) {
                $this->validationError("$k is 1 to 1000", $k);
                return true;
            }
        }
        if (\array_key_exists('idle_timeout_s', $b) && (!\is_int($b['idle_timeout_s']) || $b['idle_timeout_s'] < 60 || $b['idle_timeout_s'] > 3600)) {
            $this->validationError('idle_timeout_s is 60 to 3600 seconds', 'idle_timeout_s');
            return true;
        }
        return false;
    }

    /**
     * A session through the platform's websocket, its one-time token answered once (no-store), or a
     * 202 that says to open it again (the token is not kept for later). The protocol names are placeholders here.
     */
    private function openStream(string $id, string $kind): void
    {
        $wf = "sandbox-stream-$kind-$id-" . self::uuid();
        if ($this->s['pending']['sessions'] > 0) {
            $this->s['pending']['sessions']--;
            $this->send(202, self::pending($wf, "Its token is good for a minute and opens one session, so it is not kept for you: open it again in a moment (POST /v1/sandboxes/$id/$kind again). A suspended sandbox is woken first, which can take a minute or two."), ['Cache-Control' => 'no-store']);
            return;
        }
        $token = str_replace('-', '', self::uuid() . self::uuid());
        $this->s['sessionTokens'][] = $token;
        $this->s['openSessions'][] = ['sandbox' => $id, 'token' => $token, 'kind' => $kind];
        $protocol = "fake.$kind.v1";
        $session = self::uuid();
        $b = \is_array($this->body) ? $this->body : [];
        $base = [
            'id' => $id, 'kind' => 'websocket', 'session_id' => $session, 'url' => "wss://streams.example.test/v1/sessions/$session",
            'token' => $token, 'protocol' => $protocol, 'subprotocols' => [$protocol, "fake.token.$token"],
            'expires_at' => self::now(60), 'idle_timeout_s' => $b['idle_timeout_s'] ?? 900,
        ];
        if ($kind === 'terminal') {
            $v = $base + ['note' => self::STREAM_TERMINAL_NOTE];
        } else {
            $v = $base + ['user' => 'root', 'host_key_alias' => $id, 'known_hosts' => [$id . ' ' . self::HOST_KEY],
                'ssh' => "ssh -a -x -o HostKeyAlias=$id -o ProxyCommand=\"websocat --binary --protocol $protocol -H='Authorization: Bearer $token' {$base['url']}\" root@$id",
                'note' => self::STREAM_SSH_NOTE];
        }
        $this->send(201, $v, ['Cache-Control' => 'no-store']);
    }

    // -- the API of 27 Nov 2026: helpers for the changes above --------------------------------------------------------

    /** One change of each kind per sandbox at a time. True after answering 409. */
    private function busy409(string $wf, string $code, string $message): bool
    {
        if (($this->s['workflows'][$wf]['reads'] ?? 0) > 0) {
            $this->send(409, ['error' => ['code' => $code, 'message' => $message, 'hint' => 'Wait for it (GET ' . self::requestPath($wf) . '), then send yours again.']]);
            return true;
        }
        return false;
    }

    /**
     * A change that ran past redu's wait: kept as a request, read at GET /v1/sandboxes/requests/{wf}.
     *
     * @param array<int, mixed>|null $failure
     * @param array<string, mixed> $args
     */
    private function pendingChange(string $wf, string $typ, ?array $failure, array $args, string $shows): void
    {
        $this->s['workflows'][$wf] = ['project' => $this->who, 'reads' => $this->s['pending'][$typ], 'typ' => $typ, 'failure' => $failure,
            'do' => $failure === null ? [$typ, $args] : null, 'value' => null];
        $this->s['pending'][$typ] = 0;
        $this->send(202, self::pending($wf, $shows));
    }

    /**
     * Records of a sandbox's audit log, in order: each a record's own text, as the sandbox service wrote it, or an
     * array, a record withheld in its place (as redu answers it).
     *
     * @param string|array<string, mixed> ...$records
     */
    public function addAuditRecords(string $sandboxId, string|array ...$records): void
    {
        foreach ($records as $r) {
            if (\is_array($r)) {
                $this->s['auditRecords'][$sandboxId][] = ['seq' => $r['seq'], 'kind' => $r['kind'] ?? null, 'withheld' => $r];
                continue;
            }
            preg_match('/^\{"seq": (\d+)/', $r, $seq);
            preg_match('/"kind": "([^"]*)"/', $r, $kind);
            $this->s['auditRecords'][$sandboxId][] = ['seq' => (int) $seq[1], 'kind' => $kind[1] ?? null, 'text' => $r];
        }
    }

    private function getAuditLog(string $id): void
    {
        // the records
        // after since of the kinds asked for, at most limit, scanning at most auditScanMax records, each record's own
        // text written in as it is
        if (!$this->isUuid($id)) {
            return;
        }
        $unknown = array_diff(array_keys($this->query), ['since', 'limit', 'kind']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        $since = $this->query['since'] ?? '0';
        if (preg_match('/^\d{1,16}$/', $since) !== 1) {
            $this->validationError('since is a whole number: 0, or the next_since of the last answer', 'since');
            return;
        }
        $limit = $this->query['limit'] ?? '200';
        if (preg_match('/^\d{1,3}$/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > 500) {
            $this->validationError('limit is a whole number from 1 to 500', 'limit');
            return;
        }
        $kinds = [];
        if (isset($this->query['kind'])) {
            $kinds = array_values(array_unique(array_filter(array_map('trim', explode(',', $this->query['kind'])), static fn (string $k): bool => $k !== '')));
            sort($kinds);
            $ok = \count($kinds) >= 1 && \count($kinds) <= 10;
            foreach ($kinds as $k) {
                $ok = $ok && \strlen($k) <= 64 && preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/D', $k) === 1;
            }
            if (!$ok) {
                $this->validationError('kind is an event kind or a family of kinds (exec, exec.request, file.write, egress, proc, vm.paused), or up to 10 of them comma-separated', 'kind');
                return;
            }
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($this->s['pending']['auditLog'] > 0) {
            $this->s['pending']['auditLog']--;
            $this->send(202, self::pending('sandbox-audit-log-' . $id . '-' . (int) $since . '-' . (int) $limit . '-' . ($kinds === [] ? 'all' : 'kind-' . implode('+', $kinds)), 'Ask again in a moment.'));
            return;
        }
        $cursor = (int) $since;
        $recs = array_values(array_filter($this->s['auditRecords'][$id] ?? [], static fn (array $r): bool => $r['seq'] > $cursor));
        usort($recs, static fn (array $x, array $y): int => $x['seq'] <=> $y['seq']);
        $parts = [];
        $more = false;
        foreach ($recs as $i => $r) {
            if ($i >= $this->s['auditScanMax']) {
                $more = true;
                break;
            }
            $cursor = $r['seq'];
            $match = $kinds === [];
            foreach ($kinds as $k) {
                $match = $match || (\is_string($r['kind']) && ($r['kind'] === $k || str_starts_with($r['kind'], $k . '.')));
            }
            if (!$match) {
                continue;
            }
            $parts[] = $r['text'] ?? json_encode($r['withheld'], JSON_UNESCAPED_SLASHES);
            if (\count($parts) >= (int) $limit) {
                $more = $i < \count($recs) - 1;
                break;
            }
        }
        $this->resp = [200, 'application/json; charset=utf-8', '{"events":[' . implode(',', $parts) . '],"next_since":' . $cursor . ',"more":' . ($more ? 'true' : 'false') . '}', []];
    }

    /**
     * Records of a sandbox's event log: a connection event as the API answers it (with its seq), or an int: the seq
     * of a record of another kind (a command's), which the log route skips.
     *
     * @param int|array<string, mixed> ...$records
     */
    public function addEgressRecords(string $sandboxId, int|array ...$records): void
    {
        foreach ($records as $r) {
            $this->s['egressRecords'][$sandboxId][] = \is_int($r) ? ['seq' => $r, 'event' => null] : ['seq' => $r['seq'], 'event' => $r];
        }
    }

    private function getEgressLog(string $id): void
    {
        // the connection log's read:
        // the connection events after since, at most limit, scanning at most egressScanMax records; next_since is the
        // last record scanned, more whether the log goes on past it
        if (!$this->isUuid($id)) {
            return;
        }
        $unknown = array_diff(array_keys($this->query), ['since', 'limit']);
        if ($unknown !== []) {
            $this->validationError('Unrecognized key(s) in object: ' . implode(', ', $unknown));
            return;
        }
        $since = $this->query['since'] ?? '0';
        if (preg_match('/^\d{1,16}$/', $since) !== 1) {
            $this->validationError('since is a whole number: 0, or the next_since of the last answer', 'since');
            return;
        }
        $limit = $this->query['limit'] ?? '200';
        if (preg_match('/^\d{1,3}$/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > 500) {
            $this->validationError('limit is a whole number from 1 to 500', 'limit');
            return;
        }
        if ($this->live($id) === null) {
            $this->answer(self::A['not_found']);
            return;
        }
        if ($this->s['pending']['egressLog'] > 0) {
            $this->s['pending']['egressLog']--;
            $this->send(202, self::pending('sandbox-egress-log-' . $id . '-' . (int) $since . '-' . (int) $limit, 'Ask again in a moment.'));
            return;
        }
        $cursor = (int) $since;
        $recs = array_values(array_filter($this->s['egressRecords'][$id] ?? [], static fn (array $r): bool => $r['seq'] > $cursor));
        usort($recs, static fn (array $x, array $y): int => $x['seq'] <=> $y['seq']);
        $events = [];
        $more = false;
        foreach ($recs as $i => $r) {
            if ($i >= $this->s['egressScanMax']) {
                $more = true;
                break;
            }
            $cursor = $r['seq'];
            if ($r['event'] === null) {
                continue;
            }
            $events[] = $r['event'];
            if (\count($events) >= (int) $limit) {
                $more = $i < \count($recs) - 1;
                break;
            }
        }
        $this->send(200, ['events' => $events, 'next_since' => $cursor, 'more' => $more]);
    }
}
