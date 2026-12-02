# redu-sandbox-sdk-php

A PHP client for the redu.cloud API. Version 0.1 covers sandboxes: isolated machines started from a template, for
running commands. It has the features and semantics of the Go client (redu-sandbox-sdk-go), and of the TypeScript,
Python, Ruby and Rust ones.

- PHP 8.2 or later, with the curl extension. No framework, no other dependency.
- Composer package `redu-cloud/sandbox-sdk`, namespace `Redu\Sandbox`.
- Apache-2.0 licensed (see "License").

An account that sandboxes are not open to gets `403 sandboxes_not_available` on every sandbox route;
`$client->sandboxesEnabled()` tells whether they are open to yours. The documentation of the service is at
https://docs.redu.cloud/Services/sandboxes.

## Install

```sh
composer require redu-cloud/sandbox-sdk
```

Every example below runs with Composer's autoloader loaded (`require 'vendor/autoload.php';`).

## Quick start

```php
$client = new Redu\Sandbox\Client(); // reads REDU_API_KEY, and REDU_API_BASE when it is set
$sb = $client->sandboxes->create(template: 'ubuntu-node', timeoutS: 600);
try {
    $out = $client->sandboxes->exec($sb->id, 'node -v');
    echo $out->exitCode, ' ', $out->stdout;
} finally {
    $client->sandboxes->delete($sb->id);
}
```

## Credentials

| Argument | Sent as | Notes |
|---|---|---|
| `apiKey: '...'` | `Authorization: Bearer <key>` | The key needs `sandbox:*`, or the route's own `sandbox:<action>`. A full-access `*` key does not include sandboxes: `403 insufficient_scope`. |
| `token: '...'`, `tokenSource: fn () => ...` | `Authorization: Bearer <token>` | A signed-in session's access token. A source is asked for a fresh token before each request. |

Give one of them. With none, the client reads `REDU_API_KEY` from the environment. The base URL defaults to
`REDU_API_BASE`, else `https://console.redu.cloud`. The key never shows in a dump of the client.

```php
$withSession = new Redu\Sandbox\Client(tokenSource: fn (): string => $mySignIn->accessToken());
$on = $client->sandboxesEnabled(); // from GET /v1/capabilities: are sandboxes on for this account?
```

## Sandboxes

Every route is a method of `$client->sandboxes`:

| Method | Route | Answer |
|---|---|---|
| `templates()` | `GET /v1/sandboxes/templates` | `list<Template>` (name, vcpus, memoryMb, diskGb, price) |
| `list()` | `GET /v1/sandboxes` | your live sandboxes |
| `get($id)` | `GET /v1/sandboxes/{id}` | one `Sandbox` |
| `create(template: ...)` | `POST /v1/sandboxes` | the sandbox once it is running |
| `exec($id, $command)` | `POST /v1/sandboxes/{id}/exec` | `ExecResult`: exit code, stdout, stderr |
| `delete($id)` | `DELETE /v1/sandboxes/{id}` | returns once it is gone |
| `addPublicName($id, $port)` | `POST /v1/sandboxes/{id}/dns` | `PublicName` (id, domain, port, url) once it serves |
| `removePublicName($id, $dnsId)` | `DELETE /v1/sandboxes/{id}/dns/{dns_id}` | returns once it no longer serves |
| `openTerminal($id, cols: ..., rows: ..., idleTimeoutS: ...)` | `POST /v1/sandboxes/{id}/terminal` | a `TerminalSession` over the platform's websocket (url, token()), or the web `Terminal` (url, username, password()) |
| `closeTerminal($id)` | `DELETE /v1/sandboxes/{id}/terminal` | `TerminalClosed`: whether a web terminal was stopped, and `platformTerminals` |
| `extend($id, $timeoutS)` | `POST /v1/sandboxes/{id}/extend` | `ExtendedSandbox`: the sandbox with its new `expiresAt` (null: no end) |
| `pause($id)`, `resume($id)`, `suspend($id)` | `POST /v1/sandboxes/{id}/pause`, `/resume`, `/suspend` | `SandboxState` (status, already, from, expiresAt) |
| `readFile($id, $path)` | `GET /v1/sandboxes/{id}/files?path=` | the bytes of a file of at most 8 MiB |
| `readFileRange($id, $path, $offset, $length)` | the same, with a `Range` | one `FileRange` (data, offset, next, size) |
| `readFileRanges($id, $path)`, `readLargeFile($id, $path, $sink)` | the same, part after part | a generator of `FileRange`, or the whole file to a stream or a callable |
| `writeFile($id, $path, $data)` | `PUT /v1/sandboxes/{id}/files?path=` | `WrittenFile` (path, bytes) |
| `startCommand($id, $command)` | `POST /v1/sandboxes/{id}/commands` | `StartedCommand`, running in the background |
| `listCommands($id)` | `GET /v1/sandboxes/{id}/commands` | the running ones and the last 32 that ended |
| `getCommand($id, $commandId)` | `GET /v1/sandboxes/{id}/commands/{command_id}` | `CommandOutput`: the command and its output past the offsets |
| `followCommand($id, $commandId, $fn)`, `waitForCommand(...)` | the same, until it ends | its output to `$fn` as it comes, or `CommandEnd` with all of it |
| `stopCommand($id, $commandId, $signal)` | `DELETE /v1/sandboxes/{id}/commands/{command_id}` | the `Command`, signalled |
| `takeSnapshot($id, $name)` | `POST /v1/sandboxes/{id}/snapshots` | the `Snapshot` once it is taken |
| `listSnapshots()` | `GET /v1/sandboxes/snapshots` | your snapshots, oldest first |
| `getSnapshot($snapshotId)` | `GET /v1/sandboxes/snapshots/{snapshot_id}` | one `Snapshot` |
| `deleteSnapshot($snapshotId)` | `DELETE /v1/sandboxes/snapshots/{snapshot_id}` | returns once it is gone |
| `fork($id)` | `POST /v1/sandboxes/{id}/fork` | the new `Sandbox`, a running copy |
| `changeEgress($id, $policy)` | `PUT /v1/sandboxes/{id}/egress` | `EgressChange`: its rules now, and how many connections they closed |
| `egressLog($id, $since, $limit)` | `GET /v1/sandboxes/{id}/egress/log` | one `EgressLogPage` (events, nextSince, more) |
| `egressEvents($id, $since)` | the same, page after page | a generator of `EgressEvent` |
| `auditLog($id, $since, $limit, $kind)` | `GET /v1/sandboxes/{id}/audit` | one `AuditLogPage` (events, nextSince, more) |
| `auditEvents($id, $since)` | the same, page after page | a generator of `AuditEvent` |
| `resize($id, vcpus: ..., memoryMb: ...)` | `POST /v1/sandboxes/{id}/resize` | `ResizedSandbox`: the sandbox at its new size, `resizedFrom`, `resizedTo`, `price` |
| `getLifecycle($id)` | `GET /v1/sandboxes/{id}/lifecycle` | `SandboxLifecycle`: its idle pause, its end and its spend in one view |
| `setLifecycle($id, timeoutS: ..., maxSpend: ..., idlePauseS: ..., removeMaxSpend: ...)` | `PUT /v1/sandboxes/{id}/lifecycle` | `LifecycleChanged`: the lifecycle after the change, and `changed` |
| `limits()` | `GET /v1/sandboxes/limits` | `SandboxLimits`: the account's limits, what is used and what is left, how long its sandboxes may live, and its free sandbox |
| `listEnded(limit: ..., cursor: ...)` | `GET /v1/sandboxes?state=ended` | one `EndedSandboxPage` of the sandboxes that ended in the last 7 days, and `nextCursor` |
| `getEnded($id)` | `GET /v1/sandboxes/{id}?state=ended` | one `EndedSandbox` |
| `buildTemplate($name, $image)` | `POST /v1/sandboxes/templates/builds` | the `TemplateBuild`, once accepted (queued) |
| `listTemplateBuilds()` | `GET /v1/sandboxes/templates/builds` | your builds, newest first |
| `getTemplateBuild($buildId)` | `GET /v1/sandboxes/templates/builds/{build_id}` | one `TemplateBuild`, with its log |
| `cancelTemplateBuild($buildId)` | `DELETE /v1/sandboxes/templates/builds/{build_id}` | `TemplateBuildCancel`: cancelling, finishing, forgotten or pending |
| `deleteTemplate($templateId)` | `DELETE /v1/sandboxes/templates/{template_id}` | returns once it is gone |
| `setSecrets($id, $secrets)`, `removeSecrets($id)` | `PUT`, `DELETE /v1/sandboxes/{id}/secrets` | `SandboxSecrets`: names and hosts, never a value |
| `getSsh($id)` | `GET /v1/sandboxes/{id}/ssh` | `SandboxSsh`: its SSH server, keys, host keys and how to connect |
| `addSshKey($id, $key)`, `removeSshKey($id, $fingerprint)`, `removeAllSshKeys($id)` | `POST`, `DELETE /v1/sandboxes/{id}/ssh/keys` | the `SandboxSsh` after the change |
| `openSsh($id, idleTimeoutS: ...)` | `POST /v1/sandboxes/{id}/ssh` | one connection: an `SshSession` (url, token(), knownHosts, ssh()) |
| `getRequest($workflowId)` | `GET /v1/sandboxes/requests/{workflow_id}` | one read of a request that answered 202 |
| `waitForRequest($workflowId, $timeout)` | the same, until it ends | how it ended (`RequestState`) |

Every method that can answer 202 has a `start...` form that does not wait: `startCreate`, `startDelete`,
`startAddPublicName`, `startRemovePublicName`, `startOpenTerminal`, `startCloseTerminal`, `startExtend`, `startPause`,
`startResume`, `startSuspend`, `startTakeSnapshot`, `startDeleteSnapshot`, `startFork`, `startResize`,
`startChangeEgress`, `startSetLifecycle`, `startBuildTemplate`, `startDeleteTemplate`, `startSetSecrets`,
`startRemoveSecrets`, `startAddSshKey`, `startRemoveSshKey`, `startRemoveAllSshKeys`, `startOpenSsh`. The waiting forms
take `waitTimeout:` in seconds (by default the longest the request can run).

Extend, pause, suspend, resume, files and background commands need the redu API version that adds them (the API of
20 Nov 2026). An API from before answers them `404 not_found`. Snapshots, forks, egress rules and the egress log need
the version after that: an API from before answers their routes `404 not_found`, and refuses a create's `snapshot` and
`egress` (`400 validation_error`). A create's size and private network, the resize and the audit log need the version
after that (20 Nov 2026, later): an API from before answers them `404 not_found` and refuses a create's `vcpus`,
`memoryMb`, `diskGb`, `networkId` and `volumes`. The storage prices (a template's `storagePerGbMonth` and
`pausedOrSuspended...`, a snapshot's `price`) need the version of the evening of 20 Nov 2026, and `changeEgress` and
`resizeRange` the version of 21 Nov 2026: an API from before answers `changeEgress` `404 not_found`, and the fields it
does not send are `null`. A sandbox's lifecycle, the limits, ended sandboxes, templates built from container images,
secrets, SSH and the terminal over the platform's websocket need the API version of 27 Nov 2026: an API from before
answers their routes `404 not_found`, and refuses `idlePauseS` or `secrets` in a create (`400 validation_error`). A
sandbox with no end (`timeoutS: 0`), the free sandbox (`free:`) and the limits' `maxLifetimeS`, `noEnd` and
`freeSandbox` need the API version of 1 Dec 2026: an API from before refuses `timeout_s` 0 and `free`
(`400 validation_error`), and those three read `null`.

Times are ISO 8601 strings, as redu sends them. Durations (`durationMs`) and money (`spend`, `maxSpend`, prices) are
floats, whether redu sends `12` or `12.5`.

### Create

```php
$sb = $client->sandboxes->create(
    template: 'ubuntu-node',     // a name or id from templates()
    name: 'build-42',            // optional
    timeoutS: 3600,              // 60 up to your longest life, or 0 for no end (see "Lifetime"); default 3600
    env: ['NODE_ENV' => 'test'], // optional
    public: true,                // optional: it can then have public names and a web terminal
    maxSpend: 2.0,               // optional, GBP: see "Spend cap"
);
```

A left-out argument is left out of the request. redu answers 201 once the sandbox is running. When it is still being
made after about 40 seconds, redu answers 202 with a `workflow_id`, and `create` waits for it through
`GET /v1/sandboxes/requests/{workflow_id}`, reading it every 5 seconds. `startCreate` hands the 202 back instead:

```php
$r = $client->sandboxes->startCreate(template: 'ubuntu-node');
if ($r instanceof Redu\Sandbox\PendingRequest) {
    $r = $client->sandboxes->waitForRequest($r->workflowId)->sandbox;
}
echo $r->id, "\n";
```

The client never sends a create twice by itself: a create whose answer was lost may still be running, and a second
one makes a second sandbox (`list()` shows the first one once it is ready). `idempotencyKey:` lets you repeat a create
safely once the first one has answered: redu stores that answer for the key for 24 hours.

Give `snapshot:` (a snapshot's id) instead of `template:` to start from a snapshot (see "Snapshots"): exactly one of
the two. `egress:` limits what the sandbox may connect to (see "Egress rules"). `idlePauseS:` pauses it by itself after
that long without activity (see "Lifecycle"), `secrets:` gives it secrets bound to hosts (see "Secrets"), and `free:`
asks for the account's free sandbox (see "The free sandbox"). Every `Sandbox` read shows `fromSnapshot`, `forkedFrom`,
`egress`, `idlePauseS`, `secrets` and `free`.

```php
$big = $client->sandboxes->create(template: 'ubuntu-node', vcpus: 2, memoryMb: 2048, diskGb: 8);
echo $big->vcpus, ' vCPUs, ', $big->memoryMb, " MB\n"; // 2 vCPUs, 2048 MB
```

A create from a template takes a size: `vcpus:` 1 to 4, `memoryMb:` one of 1024, 2048, 4096 and 8192
(`Sandboxes::MEMORY_MB`), and
`diskGb:` 1 to 10 (at least that much disk: a template with more keeps its own). Each one left out is the template's
own (`templates()` lists them), and a sandbox made from a snapshot has the snapshot's size (the client refuses a size
with `snapshot:`). `400 size_unsupported` when the template cannot be made at that size. It is billed at the same
price for its size. `networkId:` puts the sandbox on one of your private networks (`GET /v1/private_networks`): it
reaches your machines there (their own security groups decide what it may reach), all its traffic leaves through that
network (one with no router to the internet gives it no internet), and it is not public, so not with `public: true`.
`404 network_not_found`, `409 network_unusable` (no IPv4 subnet). Every read shows `vcpus`, `memoryMb`, `diskGb` and
`networkId`. The client checks only the types; redu checks the bounds (`400 validation_error`).

```php
$work = $client->sandboxes->create(template: 'ubuntu-node', volumes: [
    new Redu\Sandbox\VolumeMount('6a0e3c43-0d7e-4b8e-9b1f-2a6f5f1b9c01', mountPath: '/work'), // from GET /v1/volumes/list
]);
echo $work->volumes[0]->mountPath, ' ', $work->volumes[0]->status, "\n"; // /work attached
$client->sandboxes->delete($work->id); // the volume is unmounted and detached, and keeps its data
```

`volumes:` attaches and mounts up to two volumes of yours (`Sandboxes::VOLUMES_MAX`), from a template only (the
client refuses it with `snapshot:`): each a `VolumeMount` (`id`; `mountPath`, by default `/mnt/volumes/<id>`; and
`format`) or a volume's id. `format` (true by default) formats a volume on which no filesystem, partition table or
other signature is found, so a blank one, and one written raw, loses its data; one with a signature is mounted as it
is (`format: false`: a volume with none fails the create instead). When the sandbox is deleted or ends, its volumes
are unmounted and detached and keep their data; a volume is never deleted with its sandbox, and it is billed as any
volume. An API key needs `volume:attach` (or `volume:*`) beside its sandbox scope. Every read shows them as `volumes`
(each a `SandboxVolume`: `volumeId`, `mountPath`, `status`). A sandbox with volumes is not snapshotted, forked or
suspended (`409 sandbox_has_volumes`: pause it instead). `404 volume_not_found`, `409 volume_in_use`,
`volume_not_available`, `volumes_unavailable`, `400 volume_unsupported`, `too_many_volumes`,
`502 volume_attach_failed` (no sandbox was made, and the volumes stay available).

### Spend cap (`maxSpend`)

`maxSpend` is a cap in GBP for one sandbox (at least 0.10, at most 1000; a smaller one is refused with
`400 validation_error`). When what the sandbox has cost reaches it, the sandbox is deleted, and nothing is charged
above it. It can keep running past its cap for up to one usage interval of the sandbox service plus a minute before it
is deleted; that run is not charged. A sandbox made with one shows `spend` (so far), `maxSpend` and `spendUpdatedAt`
(when the usage `spend` comes from was read; null before the first read), so `spend` can trail what it has cost. With
the same API version, each template has a `price`. An API without spend caps refuses the field (`400
validation_error`). A key with a monthly sandbox cap that has been reached gets `402 spend_cap_reached` on create.

### Exec

```php
$out = $client->sandboxes->exec(
    $sb->id,
    ['node', '-e', 'console.log(1 + 1)'], // or a command line: 'echo hi' (run by /bin/sh -c)
    env: ['A' => '1'],
    cwd: '/root',
    timeoutMs: 30000,                     // 1000 to 30000
);
echo $out->exitCode, ' ', $out->stdout, $out->stderr, $out->durationMs, ' ', $out->idempotencyKey, ' ', $out->attempts, "\n";
```

`exitCode` is null when a signal ended the command (`signal`). A command runs for at most 30 seconds: start longer
work in the background (see "Background commands"). Stdout and stderr are cut at 64 KiB each (`stdoutTruncated`).

A command is not safe to run twice, so every call carries an `Idempotency-Key` (yours, or a new random one), and the
answers decide what happens next:

| Answer | Did it run? | What the client does |
|---|---|---|
| 200 | yes | returns the result |
| 202 (no result after about 40 s) | may have | sends it again with the **same** key, which never runs it twice and answers from the first run |
| no answer (lost connection, timeout, a proxy's error page) | may have | the same: sends it again with the same key |
| a 2xx whose body is not JSON (`unexpected_answer`) | may have: the request got through | the same; on the last attempt it throws with `Ran::Unknown` |
| 502 `exec_outcome_unknown` | may have | sends it once more with the same key; a second one is final (`Ran::Unknown`) |
| 502 `exec_result_lost` | yes | throws (`Ran::Yes`): check its effects before running it again |
| 503 `exec_not_started`, 429 `sandbox_busy` | no | the key keeps this answer for about a day, so with its own key the client tries once more under a new key; with your key it throws (`Ran::No`) |
| 409 `idempotency_key_reused` | no | throws: the same key was used for another command |
| any other error | no, or unknown after an earlier lost answer | throws |

At most `maxAttempts:` requests (default 4) are sent per call. Every exec exception carries `ran` and
`idempotencyKey`, so you know whether running it again is safe and under which key it was tried. To repeat a command
yourself after `Ran::Unknown`, call `exec` again with the same input and that key:

```php
try {
    $client->sandboxes->exec($sb->id, 'echo hi');
} catch (Redu\Sandbox\ReduException $e) {
    if ($e->ran !== Redu\Sandbox\Ran::Unknown) {
        throw $e;
    }
    $client->sandboxes->exec($sb->id, 'echo hi', idempotencyKey: $e->idempotencyKey);
}
```

### Public names

A sandbox made with `public: true` can have one public https name per port. The program must listen on
`0.0.0.0:<port>` and keep running after the command that starts it.

```php
$client->sandboxes->exec($sb->id, "nohup node -e \"require('http').createServer((q, s) => s.end('ok')).listen(8000, '0.0.0.0')\" > /tmp/http.log 2>&1 &");
$name = $client->sandboxes->addPublicName($sb->id, 8000);
echo $name->url, "\n"; // https://...redu.cloud
$client->sandboxes->removePublicName($sb->id, $name->id);
```

Without `domain:` a name is generated under redu.cloud; a domain of your own must be verified for your account first.

### Terminal

`openTerminal` gives a root shell in the sandbox. Where the platform offers terminals over its websocket, any live
sandbox gets one, private ones included; elsewhere a sandbox made with `public: true` gets the web terminal.

```php
$term = $client->sandboxes->openTerminal($sb->id, cols: 120, rows: 40);
if ($term instanceof Redu\Sandbox\TerminalSession) {
    echo $term->url, ' ', $term->subprotocols()[0], "\n"; // open within 60 seconds, once, with a websocket client of your own
} else {
    echo $term->url, ' ', $term->username, ' ', strlen((string) $term->password()), "\n"; // the web terminal
}
$closed = $client->sandboxes->closeTerminal($sb->id);
echo $closed->terminal, ' ', $closed->platformTerminals, "\n"; // "none ended": no web terminal ran, the other one ended
```

A terminal over the websocket is a `TerminalSession` (`kind` `websocket`): open its `url` within 60 seconds, once,
offering `subprotocols()` (or with `token()` as a bearer token); binary messages are the terminal's input and output.
`cols:` and `rows:` (1 to 1000) set its size, and `idleTimeoutS:` (60 to 3600) how long it may sit with no byte either
way. Its token is good for one session, and redu keeps none for later: when redu answers 202 (a suspended sandbox is
woken first), the client opens it again after the poll interval, up to `Sandboxes::SESSION_OPEN_ATTEMPTS` (3) requests
in all, then throws `still_pending`; `startOpenTerminal` hands the 202 back instead. `closeTerminal` ends these
sessions too where the platform can (`platformTerminals` is `TerminalClosed::PLATFORM_ENDED`, with
`platformTerminalsEnded`; else `PLATFORM_NOT_CLOSED`, and they end when their connection closes or the sandbox is
deleted).

The web terminal is a `Terminal` (`kind` `web`): a root shell in the browser, at a public name of port 7681, behind a
username and a password. Anyone with the URL and the password has the shell. redu answers the password once and keeps
it nowhere: opening the terminal again restarts it with a new password and keeps the URL. When the open answers 202,
the password comes with the 202 and the URL with the request's end; `openTerminal` puts them together. If its wait ends
early (`wait_timeout`), that password is lost with it; `startOpenTerminal` hands the 202 (with `password()`) back
instead. `closeTerminal` says what it found: `stopped`, `none` (no web terminal was running), or `not_stopped` (the
sandbox is paused or not running: its name is removed, but the terminal may run again with its old password, so close
it again once the sandbox runs, or delete the sandbox). One open or close runs at a time per sandbox:
`409 terminal_busy`.

The password and the token are read with `password()` and `token()`, and never show in `var_dump`, `print_r`,
`var_export` or `json_encode` of their object, nor in any exception (a session is not serialized at all). The client
never sends an open twice by itself.

### Lifetime

A sandbox is deleted by itself at its `expiresAt`, `timeoutS` seconds after its create (3600 by default), unless it is
extended. A `timeoutS` is 60 up to your account's longest life, `limits()->maxLifetimeS` (2592000, 30 days, for an
account with no card; at most 31536000, 365 days). redu checks it, not this client.

```php
$x = $client->sandboxes->extend($sb->id, 7200); // seconds from now
echo $x->expiresAt, ' ', $x->previousExpiresAt, ' ', $x->maxExpiresAt, ' ', var_export($x->extended, true), "\n";
```

The sandbox then ends `$timeoutS` seconds from now, never sooner than it already would (`extended` is false then), and,
where a longest life holds, at most that long after it was created (`maxExpiresAt`; `capped` is true when that cut the
ask). Calling it again is safe, so it works as a keep-alive; send no `idempotencyKey:` for that, since a repeated key
replays the first answer and extends nothing. A sandbox costs while it lives. `409 sandbox_deleting`,
`402 max_spend_reached` or `spend_cap_reached`, and `404 sandbox_not_found` once it has ended.

`timeoutS: 0`, at a create or an extend (`extend($id, 0)`), asks for a sandbox with no end: it runs until you delete it,
or until its `maxSpend`, its API key's monthly cap or a suspended account ends it, and it is billed by use as any
sandbox (`idlePauseS:` still puts it to sleep). It reads `expiresAt` null and `maxExpiresAt` null, which never means it
has ended, and an extend of it changes nothing. It is for an account with a card, where `limits()->noEnd` is true, and
never for a sandbox with volumes or for the free sandbox. A fork and a lifecycle change never take 0: extend the sandbox
for that.

```php
$limits = $client->sandboxes->limits();
echo 'timeout_s at most ', $limits->maxLifetimeS, ', no end: ', var_export($limits->noEnd, true), "\n";
if ($limits->noEnd) {
    $kept = $client->sandboxes->create(template: 'ubuntu-node', timeoutS: 0);
    echo 'no end ', var_export($kept->expiresAt, true), ' ', var_export($kept->maxExpiresAt, true), "\n"; // no end NULL NULL
    $client->sandboxes->delete($kept->id); // it runs until it is deleted
}
```

| Code | What it means |
|---|---|
| `403 no_end_needs_card` | the account has no card: give `timeoutS` in seconds, or add a payment method |
| `503 no_end_unavailable` | no end cannot be given right now: nothing was made or changed. Try again in a few minutes, or give `timeoutS` in seconds and extend it later |
| `400 validation_error` | on `timeout_s`, with the reason: no end is not offered, the sandbox has volumes, or the ask is above your longest life |

The first two are `ReduException::NO_END_NEEDS_CARD` and `NO_END_UNAVAILABLE`. The client sends `timeoutS` as you give
it and leaves these checks to redu; a `503 no_end_unavailable` is redu's answer about the request, so a wait on a 202
ends with it at once.

The platform's maintenance (an update or a planned restart of the server a sandbox runs on) pauses a sandbox with no end
for a few minutes and brings it back as it was; open connections, terminals and SSH sessions are cut. A sandbox lives
on one server with its memory and disk, so a hardware failure there can still end it: the platform then deletes it, and
it ends as `lost` (see "Limits and ended sandboxes").

### Pause, suspend, resume

```php
$client->sandboxes->pause($sb->id);   // CPUs stop, memory kept: no CPU charge
$client->sandboxes->suspend($sb->id); // memory saved and freed: no memory charge
$r = $client->sandboxes->resume($sb->id);
echo $r->status, ' ', $r->from, "\n"; // running disk
```

Each returns a `SandboxState`: `status`, `already` (it was in that state), `from` (`"disk"` after a suspend) and
`expiresAt`. A paused sandbox refuses commands (`409 sandbox_not_running`); a suspended one is resumed by its next
command (`ExecResult::$resumed`). Both are still deleted at `expiresAt` and still count against your limits. A 202 is
waited on. Codes: `409 sandbox_suspended` (a suspended sandbox cannot be paused), `409 sandbox_cannot_suspend` (a
command or file transfer runs in it, or it was just created: try again in a minute, or pause it), `409
sandbox_resume_unavailable` (no room right now: it stays suspended with its memory and files), `409
sandbox_state_busy` (another change of it is under way). No `Idempotency-Key` is ever sent with these: redu's replay
cache keys on the credential and the key, whatever the route, so a reused key would replay a pause's answer for a
resume.

A paused or suspended sandbox is billed for storage only: its memory at the storage rate. Each template's `price`
shows it: `pausedOrSuspendedPerHour`, `pausedOrSuspendedPerMonth` (730 hours) and `storagePerGbMonth`.

### Files

```php
$client->sandboxes->writeFile($sb->id, '/root/app/main.py', "print('hi')\n", mode: '644');
echo $client->sandboxes->readFile($sb->id, '/root/app/main.py'); // at most 8 MiB
$sink = fopen('php://temp', 'w+');                                // any stream: a file, php://output
$client->sandboxes->readLargeFile($sb->id, '/root/app/main.py', $sink);
foreach ($client->sandboxes->readFileRanges($sb->id, '/root/app/main.py') as $part) {
    echo $part->offset, ' ', strlen($part->data), ' ', $part->size, "\n"; // size is -1 while the sandbox does not know it
}
```

Paths are absolute (at most 4096 characters). `readFile` throws `413 file_too_large` for a file over 8 MiB (its
message says the size): read it with `readLargeFile` (to a stream resource, or a callable that takes each part), part
by part with the `readFileRanges` generator, or with `readFileRange($id, $path, $offset, $length)` (length 0: to the
end), which follows the `Content-Range` of each answer. `416 range_not_satisfiable` past the end, `404 file_not_found`
when the sandbox has no such file. `writeFile` sends at most `Sandboxes::FILE_WRITE_MAX_BYTES` (12517376 bytes, 12 MiB
less 64 KiB; a larger file is refused before anything is sent), replaces a file that is there, and creates missing
parent folders. A file's read or write is not sent again by the client on a lost answer.

### Background commands

```php
$cmd = $client->sandboxes->startCommand($sb->id, 'npm run build', cwd: '/root/app');
$client->sandboxes->followCommand($sb->id, $cmd->id, function (Redu\Sandbox\CommandOutput $o): void {
    echo $o->stdout;
});
$end = $client->sandboxes->waitForCommand($sb->id, $cmd->id); // or all of it at the end
echo $end->command->exitCode, ' ', $end->stdout, $end->stdoutLost, "\n";
$client->sandboxes->stopCommand($sb->id, $cmd->id, 'KILL'); // TERM when left out
```

A background command runs for up to an hour (`timeoutMs:`, default and most 3600000), at most 16 at once per sandbox
(`429 sandbox_busy`). `startCommand` follows exec's rules for a lost answer and its `Idempotency-Key` (the table
above): the same key never starts it twice, and its exceptions carry `ran` and `idempotencyKey`. `getCommand` reads
the output past `stdoutOffset:` and `stderrOffset:`, waiting up to `waitMs:` (20000 at most) for more; ask again from
`stdoutNext` and `stderrNext`. A read refused with `429 sandbox_busy`, or that gets no answer, is read again, up to
three times in all. `followCommand` reads until the command has ended and all its output is read (`timeout:` in
seconds stops following with `wait_timeout`, its `details` holding the offsets to follow on from, while the command
runs on; no read waits longer than the time the follow has left). An exception thrown by your callable stops the
follow. The sandbox keeps the last 1 MiB of each stream: what was written faster than it was read is counted in
`stdoutLost` and `stderrLost`. `404 command_not_found` once it is forgotten (the last 32 ended ones are kept).

### Snapshots

```php
$snap = $client->sandboxes->takeSnapshot($sb->id, name: 'after-build');
echo $snap->name, ' ', $snap->status, ' ', $snap->sizeBytes, "\n"; // after-build available ...
$again = $client->sandboxes->create(snapshot: $snap->id, timeoutS: 600);
echo 'from ', $again->fromSnapshot, "\n";
foreach ($client->sandboxes->listSnapshots() as $s) {
    echo $s->id, ' ', $s->name, ' ', $s->status, "\n";
}
$client->sandboxes->delete($again->id);
$client->sandboxes->deleteSnapshot($snap->id);
```

A snapshot holds a running or paused sandbox's files, memory and running programs; the sandbox pauses for about a
second while it is written. It costs storage by its size from when it is taken until it is deleted: its `price` (a
`SnapshotPrice`) has `perGbMonth`, the storage rate, and `perMonth`, a month of it at its size. It is kept until you delete it, also after the sandbox is gone, on the server the sandbox
ran on (it is not a backup), and `create(snapshot: $id)` starts new sandboxes from it as the sandbox was then, at its
size and template. `status` is `available`, `creating`, `deleting` or `error` (`Snapshot::AVAILABLE` and the
others); a sandbox is created only from an available one (`409 snapshot_unavailable`). A 202 is waited on as a
create's is; `startTakeSnapshot` and `startDeleteSnapshot` hand it back.

One take at a time per sandbox: `409 snapshot_in_progress` while one runs, and that exception's `workflowId` is the
take under way (`waitForRequest` waits for it). `409 sandbox_busy_for_snapshot`: a command or a file transfer runs in
it, take it between commands. `409 snapshot_not_possible`: it is not running or paused (resume a suspended one first).
`409 snapshot_limit_reached`: delete a snapshot first. `409 snapshot_deleting` on a delete while it is still being
taken. `404 snapshot_not_found`. A create from a snapshot can answer `503 snapshot_server_unavailable`: the server
that keeps it cannot start a sandbox from it now, so try again later or use a template.

The client never sends a take twice by itself, and a take whose answer was lost may still have taken the snapshot.
Two answers say how such a take ended, and they must not be confused:

```php
try {
    $client->sandboxes->takeSnapshot($sb->id, name: 'nightly');
} catch (Redu\Sandbox\ReduException $e) {
    if ($e->errorCode === Redu\Sandbox\ReduException::SNAPSHOT_OUTCOME_UNKNOWN) {
        // it MAY have been taken, and then it counts against your snapshot limit without being listed:
        // listSnapshots() cannot show it. Wait a few minutes before you take another.
        error_log((string) $e->hint);
    } elseif ($e->errorCode !== Redu\Sandbox\ReduException::SNAPSHOT_NOT_TAKEN) {
        throw $e; // SNAPSHOT_NOT_TAKEN: nothing was kept, so taking it again is safe
    }
}
```

A snapshot taken by a take that answered `SNAPSHOT_OUTCOME_UNKNOWN` is never listed, since redu kept no record of it:
if `snapshot_limit_reached` answers while fewer snapshots are listed, write to support@redu.cloud (the exception's
`hint` says so). A take that got no answer at all (`network_error`) or that the client stopped waiting for
(`wait_timeout`) may also have been taken: `listSnapshots()` shows it once it is. `idempotencyKey:` works as for a
create.

### Resize

```php
$r = $client->sandboxes->resize($big->id, vcpus: 4, memoryMb: 4096);
echo $r->resizedFrom->vcpus, ' to ', $r->resizedTo->vcpus, ' vCPUs, GBP ', $r->price?->busyPerHour, " an hour busy\n";
```

`resize` changes a running sandbox's vCPUs (1 to 4) and memory (1024 to 8192 MB, within its template's range: memory
moves in 2 MB steps, and a shrink stops at what the sandbox can free) live: nothing restarts, and its files and
programs stay. Give either or both. It answers a `ResizedSandbox`: the sandbox at its new size, `resizedFrom` and
`resizedTo` (each a `SandboxSize`) and `price` at that size, which it is billed at from then on. The size is a target,
not a step, so asking again for the same size is safe. A 202 is waited on through
`GET /v1/sandboxes/requests/sandbox-resize-<id>`; `startResize` hands it back. `409 resize_not_available`
(`ReduException::RESIZE_NOT_AVAILABLE`): the template cannot be resized, nothing changed, and a new sandbox at the size
you need is the way. `409 resize_busy` carries the resize under way as its `workflowId`. `400 resize_out_of_range`,
`409 resize_refused` (try again in a minute), `429 resize_limit_reached`, `502 resize_failed` (nothing changed),
`resize_incomplete` and `resize_outcome_unknown` (`get()` shows the size it has, which is what it is billed at).

```php
$range = $client->sandboxes->get($big->id)->resizeRange;
if ($range !== null) {
    echo $range->minVcpus, ' to ', $range->maxVcpus, ' vCPUs, up to ', $range->maxMemoryMb, " MB\n";
    echo $range->allows(vcpus: 2, memoryMb: 2048) ? "inside\n" : "outside\n"; // inside
}
```

Every read shows the sandbox's own `resizeRange` when the sandbox service reports it (a `SandboxResizeRange`: vCPUs
`minVcpus` to `maxVcpus`, memory `minMemoryMb` to `maxMemoryMb` in steps of `memoryStepMb`), set by the size it was
created at and fixed while it lives. It is `null` when redu leaves it out (the service reported no range: the general
bounds apply) and when redu sends it `null` (the service reports that the sandbox cannot be resized).
`allows(vcpus:, memoryMb:)` says whether a resize to that size is inside it; redu answers one outside it
`400 resize_out_of_range`.

### Fork

```php
$copy = $client->sandboxes->fork($sb->id, name: 'try-b', timeoutS: 1800);
echo $copy->id, ' forked from ', $copy->forkedFrom, "\n";
$client->sandboxes->delete($copy->id);
```

A fork is a NEW sandbox, a running copy of one of yours as it is now (running or paused): its files, memory and
running programs, at its template and size, public when it is (with no public names yet), with its egress rules. Its
`timeoutS` (60 up to `limits()->maxLifetimeS`, default 3600; never 0: extend the copy for no end), `maxSpend` and `env`
are its own: the original's cap and environment are not copied; `idlePauseS:` gives it its own idle pause, else it
keeps the original's.
Programs keep running in the copy, so anything they do outside now happens twice, and connections open at the moment
of the copy are cut in the copy. `409 fork_not_now`: a command or a file transfer runs in it, fork between commands.
`409 fork_unsupported`, `409 sandbox_not_running`, `503 fork_no_room` (a copy starts on its original's server, which
is full: try again in a few minutes). A 202 is waited on; `startFork` hands it back. The client never sends a fork
twice by itself: one whose answer was lost may still make its copy (`list()` shows it, with `forkedFrom`), so do not
fork again meanwhile. `idempotencyKey:` works as for a create.

### Egress rules

```php
$policy = new Redu\Sandbox\EgressPolicy(Redu\Sandbox\EgressRule::DENY, [
    Redu\Sandbox\EgressRule::allow(hosts: ['pypi.org', '*.pythonhosted.org'], ports: [443]),
    Redu\Sandbox\EgressRule::allow(cidrs: ['198.51.100.0/24']),
]);
$locked = $client->sandboxes->create(template: 'ubuntu-node', egress: $policy);
echo $locked->egress?->defaultAction, ' ', count($locked->egress?->rules ?? []), " rules\n"; // deny 2 rules
```

What a sandbox may connect out to is set at its create, and every read shows it as `egress` (a `SandboxEgress`:
`defaultAction`, `rules`, `updatedAt`; `toPolicy()` gives the same rules for another create). Rules are tried in
order and the first match decides; the default action decides the rest. A rule matches `hosts` (exact names, or
`*.example.com` for every name under it, matched against the name a TLS or HTTP connection carries) or `cidrs` (IPv4
networks), not both, with `ports` (443, or a range `'8000-8999'`) or without, or `ports` alone. Without `egress:`
everything is allowed, and a sandbox reads `allowsAll()`. A fork keeps its original's rules. The client checks only
the types; redu checks the rest (at most 32 rules, 256 names, 128 networks and 32 ports a rule) and answers
`400 validation_error` with the field's path in `details`.

```php
$change = $client->sandboxes->changeEgress($locked->id, new Redu\Sandbox\EgressPolicy(Redu\Sandbox\EgressRule::DENY, [
    Redu\Sandbox\EgressRule::allow(hosts: ['pypi.org', '*.pythonhosted.org', 'registry.npmjs.org'], ports: [443]),
]));
echo count($change->egress->rules[0]->hosts ?? []), ' hosts, ', $change->connectionsClosed, " connections closed\n";
```

`changeEgress` replaces a running or paused sandbox's rules, live: nothing restarts, and the open connections the new
rules refuse are closed. It takes what a create's `egress:` takes, with the same rules and limits;
`EgressPolicy::allowAll()` removes every rule. It returns an `EgressChange`: `egress`, the rules now (every read shows
them from then on), and `connectionsClosed`. A 202 is waited on through
`GET /v1/sandboxes/requests/sandbox-egress-rules-<id>`; `startChangeEgress` hands it back. One change of a sandbox's
rules runs at a time: `409 egress_change_busy` carries the one under way as its `workflowId`. Sending the same rules
again is safe, but the client never sends a change twice by itself: after `502 egress_change_outcome_unknown` (it may
have been made; `get()` shows the rules last confirmed) send the same rules again yourself. `409
egress_change_unavailable` (`ReduException::EGRESS_CHANGE_UNAVAILABLE`): this platform cannot change a running
sandbox's rules yet, nothing changed, and it keeps the rules it was created with, so create a sandbox with the rules
you need. `409 egress_change_unsupported` (it started before its rules could be changed while it runs),
`egress_not_filtered`, `sandbox_suspended` (resume it first), `sandbox_changing` (a resize, a suspend or a resume of
it runs: try again in a moment), `sandbox_ending`, `sandbox_not_running`; `400 egress_rules_refused`.

### Egress log

```php
$page = $client->sandboxes->egressLog($locked->id, limit: 100);
foreach ($page->events as $e) {
    echo $e->seq, ' ', $e->type, ' ', $e->host ?? $e->address, ':', $e->port, "\n";
}
$events = $client->sandboxes->egressEvents($locked->id, since: $page->nextSince);
foreach ($events as $e) {
    if ($e->type === Redu\Sandbox\EgressEvent::DENIED) {
        echo 'rule ', $e->rule, ' denied connection ', $e->connectSeq, "\n";
    }
}
echo 'read again later from ', $events->getReturn(), "\n";
$client->sandboxes->delete($locked->id);
```

The sandbox's outbound connections, oldest first, one `EgressEvent` each: `connect` (`host`, `claimedHost`,
`address`, `requestedAddress`, `port`, `protocol`), `denied` (`connectSeq`, `rule`: the rule's number from 1, or
`'default'`), `closed` (`connectSeq`, `bytesOut`, `bytesIn`, `durationMs`), `failed` (`connectSeq`) and `refused`
(`reason`: `too_many_open`, `too_fast` or `local_address`, with `counts`), each with `seq` and `at`. `egressLog` reads
one page after `since` (0, or the last page's `nextSince`), at most `limit` events (1 to 500; 0 leaves redu's default,
200). `egressEvents` follows `nextSince` page after page while redu says `more` (a page can come back empty with
`more` true when the records it scanned held no connection: it reads on), ends at a page with `more` false, and
returns the `since` to read from next time (`getReturn()`). It never loops: a page whose `nextSince` does not move past
its `since`, with events or with `more`, throws `unexpected_answer` rather than being read again. Host names are what
a program in the sandbox sent: show them, never trust them.

### Audit log

```php
$chain = new Redu\Sandbox\AuditChain();
$commands = 0;
foreach ($client->sandboxes->auditEvents($big->id) as $event) {
    $chain->add($event); // Redu\Sandbox\AuditChainException where the chain breaks
    $commands += $event->kind === 'exec.request' ? 1 : 0;
}
echo $chain->checked(), ' records checked, ', $chain->withheld(), ' withheld, ', $commands, " commands\n";
$client->sandboxes->delete($big->id);
```

The sandbox's own event log, oldest first: each command sent to it through the API (`exec.request`, `exec.result`,
`exec.kill`), each file read or write through the API (`file.read`, `file.write`), its outbound connections
(`egress.connect`, `egress.close`, ...), the programs started and ended inside it as it reports them (`proc.exec`,
`proc.exit`), the rule decisions that refuse something (`rule.deny`), and the machine's own life (`sandbox.claim`,
`vm.paused`, `vm.resumed`, ...); never a command's env, its output or a file's content. Each `AuditEvent` is a record
exactly as the sandbox service wrote it: `seq`, `tNs` and `monoNs` (nanoseconds), `sandboxId`, `source`, `kind`,
`trust`, `data`, `prev` and `h`, with `record` (the whole record) and `text` (its own JSON text). trust `host` is
written by the host from what it saw; `guest` is reported from inside the sandbox, which a program with root there can
stop or forge. A record redu cannot answer whole comes `withheld` in its place (`platform_detail`, `too_large` or
`not_json`), with its `seq`, `at`, `kind`, `source`, `trust`, `prev`, `h` and `bytes`. The answer is read by the
client's own JSON reader, so a record keeps its exact text, and a string json_decode() would refuse (a lone surrogate
a program in the sandbox wrote) is read.

`Redu\Sandbox\AuditChain` checks the hash chain exactly as redu describes it: `seq` counts 1, 2, 3 without gaps, `prev`
is the `h` of the record before (64 zeros for seq 1), and `h` is the SHA-256 of the record without its `h`, written as
Python's `json.dumps(record, sort_keys=True, separators=(",", ":"))` writes it. `add()` throws
`Redu\Sandbox\AuditChainException` (with `seq` and `reason`: `seq`, `prev`, `hash` or `unreadable`) at the first
break; a withheld record's own `h` cannot be checked, the order across it can. `AuditChain::verify($events)` checks a
list, `new AuditChain($seq, $h)` goes on from a record checked before, and `AuditChain::digest($text)` is the `h` of
one record's text. Read from since 0 to check from the first record. `kind:` (an event kind or a family of kinds such
as `'exec'`, `'file.write'` or `'vm'`, or a list of up to 10) leaves the other kinds out, so a page read with it is
checked record by record with `AuditChain::verifyEach()`. The chain has no key or signature: it shows a record changed
or removed in the middle, not a log cut at its end or replaced as a whole.

`auditLog` reads one page (`limit` 1 to 500; 0 leaves redu's default, 200); `auditEvents` follows `nextSince` as
`egressEvents` does, and never loops. At most 2 reads of your account's logs run at once: `429 too_many_log_reads` is
asked again after its Retry-After, as a 202 is. `502 event_log_unreadable`: the log cannot be read past that since. The
log is read only while the sandbox exists.

### Lifecycle

What puts a sandbox to sleep and what ends it, in one place: its idle pause, its end, and its spend against its cap.

```php
$l = $client->sandboxes->getLifecycle($sb->id);
echo $l->idlePauseS ?? 'none', ' ', $l->expiresAt, ' ', $l->maxExpiresAt, ' ', $l->spend, ' ', $l->maxSpend ?? 'no cap', "\n";
$after = $client->sandboxes->setLifecycle($sb->id, idlePauseS: 300, maxSpend: 5.0, timeoutS: 7200);
echo 'idle pause ', $after->changed->idlePauseS?->from ?? 'none', ' to ', $after->changed->idlePauseS?->to, "\n"; // none to 300
$client->sandboxes->setLifecycle($sb->id, removeMaxSpend: true); // no cap from now on
```

`idlePauseS` (0 to 86400 seconds; 0 never pauses it) also goes in a create or a fork: the sandbox is paused after that
long without activity (no command, file transfer or connection), billed for its memory only, and resumes on its next
command. In `setLifecycle` a part left out stays as it is: `timeoutS` works as `extend` does (60 up to
`limits()->maxLifetimeS`, never 0; a sandbox with no end keeps it), `maxSpend` must be above what it has cost so far
(`409 max_spend_below_spend`; the free sandbox takes none, `403 free_sandbox_options`), and `removeMaxSpend: true`
removes the cap (it sends `max_spend: null`; not with `maxSpend`). It answers a `LifecycleChanged`: the lifecycle after
the change, and `changed`, what it did (`idlePauseS`, `maxSpend` and `expiresAt`, each `from` and `to`, or null when it
left that part as it was). One change of a sandbox's lifecycle runs at a time: `409 lifecycle_busy` carries the one
under way as its `workflowId`. A 202 is waited on through `GET /v1/sandboxes/requests/sandbox-lifecycle-<id>`;
`startSetLifecycle` hands it back. Sending the same change again is safe, but the client never sends it twice by itself: after
`502 idle_pause_outcome_unknown` send it again yourself. A change that failed after its idle pause or its cap was
applied says so in the exception's `details['applied']`. `409 idle_pause_not_changeable` (this platform cannot change
it yet: leave `idlePauseS` out), `idle_pause_change_unsupported` (fork it with one instead), `503 usage_not_current`.

### Limits and ended sandboxes

```php
$limits = $client->sandboxes->limits();
echo $limits->available->vcpus, ' vCPUs left, ', $limits->used->sandboxes, ' sandboxes, ', $limits->snapshotLimit, " snapshots at most\n";
$page = $client->sandboxes->listEnded(limit: 20);
while (true) {
    foreach ($page->sandboxes as $ended) {
        echo $ended->id, ' ', $ended->endedAt, ' ', $ended->endReason ?? '-', ' ', $ended->spend, "\n";
    }
    if ($page->nextCursor === null) {
        break;
    }
    $page = $client->sandboxes->listEnded(limit: 20, cursor: $page->nextCursor);
}
```

`limits()` answers the account's limits (`limits`, `used`, `available`: each `sandboxes`, `vcpus`, `memoryMb`,
`diskGb`), the counted sandboxes `byStatus`, `snapshotLimit` and `snapshotsUsed`, and in redu's words what is `counted`
and how to have a limit `raise`d. `maxLifetimeS` and `noEnd` say how long your sandboxes may live (see "Lifetime"), and
`freeSandbox` shows your free sandbox (see "The free sandbox"); each of the three is null when redu does not answer it.
Ended sandboxes are the ones that ended in the last 7 days, newest end first, from redu's own record (each an
`EndedSandbox`): `endReason` is `deleted`, `expired`, `max_spend`, `key_spend_cap`, `lost` (a sandbox with no end that a
hardware failure ended, deleted by the platform; `EndedSandbox::DELETED` and the others) or null. `limit:` is 1 to 100
(`Sandboxes::ENDED_PAGE_MAX_LIMIT`; 0 leaves redu's default, 50). `getEnded($id)` reads one (`404 sandbox_not_found`
otherwise, a live one too).

### The free sandbox

An account with the free tier has one free sandbox: 1 vCPU and 1 GB of memory from a template, never charged, one at a
time, with 50 hours a calendar month (UTC) of running and paused time (suspended time does not count). An account with
no card has it during its 7-day trial; an account with a card has it every month, beside its paid sandboxes. When the
month's hours are used it is deleted, and a new one can be made from the 1st of the next month. It never has no end, and
it lives at most 30 days after its create, extends included. `create(template: ..., free: true)` asks for it,
`free: false` for a paid sandbox; left out, nothing is sent, and an account with no card gets its free sandbox while any
other gets a paid one. It takes no `snapshot:`, other size, `diskGb:`, `public:`, `networkId:`, `volumes:`, `maxSpend:`
or `timeoutS: 0`, and it is created through the redu MCP only: a create from this client that asks for it (`free: true`,
or an account with no card leaving `free` out) answers `403 free_sandbox_mcp_only` once nothing else refuses it.

Once made it is used as any sandbox, and its reads say so (`free` is true). It keeps its size (a resize answers
`403 free_sandbox_size`) and takes no `maxSpend` (`403 free_sandbox_options`); an extend of it with 0 answers
`403 free_sandbox_options`, and one past its 30 days a `400 validation_error` on `timeout_s`. `limits()->freeSandbox`
(a `FreeSandbox`) says whether your account can have it now (`available`, and `reason` when not: a `FreeSandboxReason`
with `code`, `message` and `hint`), its `size`, its `hoursPerMonth`, the `hoursUsed` and `hoursLeft` of this `month`
and when they reset (`resetsAt`), the live one's `sandboxId`, in redu's words what is `counted` and what happens
`atLimit`, and its own `maxLifetimeS` (30 days), each null when redu does not say it:

```php
$free = $client->sandboxes->limits()->freeSandbox;
if ($free !== null) {
    echo 'free sandbox ', var_export($free->available, true), ' ', $free->hoursLeft, ' hours left until ', $free->resetsAt, "\n";
}
```

| Code | What it means |
|---|---|
| `403 free_sandbox_mcp_only` | it is created through the redu MCP only |
| `403 free_sandbox_options` | the create asked for something it does not take, or an extend asked it for no end |
| `403 free_sandbox_exists` | the account has its free sandbox already: use it, or delete it to make another |
| `409 free_sandbox_creating` | the account's free sandbox is being created |
| `402 free_sandbox_hours_used` | its hours for this month are used: a new one can be made from the 1st (UTC) |
| `403 free_sandbox_size` | a resize of it: it keeps 1 vCPU and 1 GB of memory |
| `403 free_sandbox_unavailable` | the account cannot have a free sandbox now: its setup is not complete |

Each is a constant of `ReduException` (`FREE_SANDBOX_MCP_ONLY` and the others).

### Templates from container images

```php
$build = $client->sandboxes->buildTemplate(name: 'my-python', image: 'python:3.12', memoryMb: 2048);
while (!($build = $client->sandboxes->getTemplateBuild($build->id))->hasEnded()) {
    sleep(15); // it goes on by itself: pulling, unpacking, building, uploading, registering
}
echo 'built ', $build->name, ' ', $build->status, "\n"; // built my-python done
if ($build->templateId !== null) {
    $mine = $client->sandboxes->create(template: $build->templateId);
    $client->sandboxes->delete($mine->id);
    $client->sandboxes->deleteTemplate($build->templateId);
}
```

A build is accepted (`queued`) and then goes on by itself to `done` (with its `templateId`, which a create takes as its
`template:`) or `failed` (with its `error`); `getTemplateBuild` reads it with its `log`. One build runs at a time per
account (`409 template_build_in_progress`), so the client sends no `Idempotency-Key` and never sends one twice.
`registryAuth:` is for a private image (`new Redu\Sandbox\RegistryAuth($user, $token)`, or `['username' => ...,
'password' => ...]`): it is used for that one build, kept nowhere, and never shows in a dump, an exception or a trace. A
built template is billed as stored data, as a snapshot is (its `price`), from when its build is done until
`deleteTemplate` deletes it; `409 template_in_use` while snapshots need it (the exception's `details['snapshots']`
names them). `cancelTemplateBuild` cancels a running build (`TemplateBuildCancel::CANCELLING`, or `FINISHING` once it
is registering), forgets one that ended (`FORGOTTEN`), or says redu had no answer in time (`PENDING`: cancel it again).
`409 template_name_taken`, `template_limit_reached`, `template_builds_unavailable`; `400 template_build_refused`;
`429 template_build_rate_limited` (the account's builds of the last 24 hours: never sent again by the client).

### Secrets

```php
$withKey = $client->sandboxes->create(template: 'ubuntu-node', secrets: [
    new Redu\Sandbox\SecretInput('OPENAI_API_KEY', (string) getenv('OPENAI_API_KEY'), ['api.openai.com']),
]);
foreach ($withKey->secrets as $secret) {
    echo $secret->name, ' for ', implode(', ', $secret->hosts), "\n"; // never its value
}
$client->sandboxes->setSecrets($withKey->id, []); // replaces them all, values included; [] removes them
$client->sandboxes->removeSecrets($withKey->id);
$client->sandboxes->delete($withKey->id);
```

A secret is bound to hosts: the sandbox sees a placeholder in its env variable, and the platform puts the real value
into requests to those hosts only, so code in the sandbox never reads it. Each is a `SecretInput` (`name`, `value`,
`hosts`) or `['name' => ..., 'value' => ..., 'hosts' => [...]]`, up to 16, a name not also in `env`. Answers name each
secret and its hosts (`SecretView`), never its value, and this client never shows one: not in a dump of a
`SecretInput`, an exception or a trace, and a refusal of its own names the secret by its place and name. A value is
never shown back: it lives in the sandbox's own memory, and to keep the sandbox through the platform's maintenance (an
update or a planned restart) it is written into the sandbox's saved state on the server it runs on, readable by the
platform only, and removed when the sandbox is brought back. `setSecrets` replaces the whole list, values included. One
change at a time: `409 secrets_change_busy` carries the one under way as its `workflowId`. `409 secrets_unavailable`,
`secrets_unsupported`, `secrets_need_egress_filtering`; `400 secrets_refused`; `502 secrets_failed` (nothing was set)
and `secrets_outcome_unknown` (send the same list again: the same list twice is one change).

### SSH

```php
$ssh = $client->sandboxes->addSshKey($sb->id, 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl me@laptop');
echo $ssh->server, ' ', $ssh->keys[0]->fingerprint, "\n";            // the one line of your .pub file
echo $ssh->connect->sshConfig, implode("\n", $ssh->knownHosts), "\n"; // for ~/.ssh/config and ~/.ssh/known_hosts
$once = $client->sandboxes->openSsh($sb->id);
echo 'ssh session ', $once->url, "\n"; // $once->ssh() is a ready command for this one connection, within 60 seconds
$client->sandboxes->removeSshKey($sb->id, $ssh->keys[0]->fingerprint);
$client->sandboxes->removeAllSshKeys($sb->id);
```

SSH reaches any live sandbox of yours through the platform, private ones included, when its template has an SSH server
(`409 ssh_unsupported` otherwise; `409 ssh_unavailable` where the platform has no SSH). Adding or removing a key needs
an API key with `sandbox:ssh`; `openSsh` needs `sandbox:ssh_connect`. `openSsh` answers an `SshSession` with a
one-time `token()`, opened again on a 202 as a terminal over the websocket is (`startOpenSsh` hands the 202 back); its
`ssh()` command carries the token, so it never shows in a dump either. `removeAllSshKeys` also stops the SSH server
and ends the sessions open through the platform. A change of keys that answers 202 is waited on (`startAddSshKey` and
the others hand it back); one at a time: `409 ssh_keys_busy` carries the one under way as its `workflowId`.
`400 ssh_key_refused`, `403 denied_by_sandbox_rules`, `502 ssh_failed` and `ssh_outcome_unknown` (`getSsh` shows its
keys).

### Delete

```php
$client->sandboxes->delete($sb->id); // returns once it is gone
```

## Errors

Every refusal or failure is a `Redu\Sandbox\ReduException`. Input the client refuses before sending anything (an empty
id, a relative path, a file over the limit) is an `\InvalidArgumentException`.

```php
try {
    $client->sandboxes->get($sb->id);
} catch (Redu\Sandbox\ReduException $e) {
    if ($e->errorCode !== 'sandbox_not_found') {
        throw $e;
    }
    echo $e->status, ' ', $e->getMessage(), ' ', $e->hint, "\n"; // 404, and redu's own sentences
}
```

| Field | Meaning |
|---|---|
| `status` (also `getCode()`) | the HTTP status, or 0 when no answer came back |
| `errorCode` | redu's stable code (`quota_exceeded`, `sandbox_not_public`, ...), or one of the client's own: `network_error`, `wait_timeout`, `still_pending`, `unexpected_answer` |
| `getMessage()`, `hint` | redu's sentences, unchanged |
| `details` | the rest of redu's error, as an array (a validation error's issues, a scope error's `required_scope`, a lifecycle change's `applied`, a template's `snapshots`) |
| `retryAfter` | from Retry-After, in seconds |
| `workflowId` | when the error is how a request that answered 202 ended, or a wait for it, on `snapshot_in_progress` the take under way, on `resize_busy` the resize under way, and on `egress_change_busy`, `lifecycle_busy`, `secrets_change_busy` and `ssh_keys_busy` the change under way |
| `ran`, `idempotencyKey` | on exec and startCommand exceptions (see the table above) |
| `method`, `path` | the request's |

`summary()` gives it as one line: `redu: <message> (<code>, HTTP <status>)`. A `429 rate_limited` is sent again by the
client after its Retry-After (up to `maxRateLimitRetries:`, default 2; a Retry-After longer than a minute is thrown):
redu's rate limits answer before any route runs, so nothing was done.

The codes of snapshots and forks are constants of `ReduException` too, to compare with `errorCode`:
`SNAPSHOT_NOT_FOUND`, `SNAPSHOT_LIMIT_REACHED`, `SNAPSHOT_IN_PROGRESS`, `SNAPSHOT_SANDBOX_BUSY`,
`SNAPSHOT_NOT_POSSIBLE`, `SNAPSHOT_UNAVAILABLE`, `SNAPSHOT_SERVER_UNAVAILABLE`, `SNAPSHOT_DELETING`, `FORK_NOT_NOW`,
`FORK_UNSUPPORTED`, `FORK_NO_ROOM`, and the two ends of a take whose answer redu lost: `SNAPSHOT_NOT_TAKEN` (nothing
was kept) and `SNAPSHOT_OUTCOME_UNKNOWN` (it may have been taken: see "Snapshots"). So are those of a create's size and
network, a resize and the logs: `SIZE_UNSUPPORTED`, `NETWORK_NOT_FOUND`, `NETWORK_UNUSABLE`, `RESIZE_NOT_AVAILABLE`,
`RESIZE_OUT_OF_RANGE`, `RESIZE_REFUSED`, `RESIZE_BUSY`, `RESIZE_LIMIT_REACHED`, `RESIZE_FAILED`, `RESIZE_INCOMPLETE`,
`RESIZE_OUTCOME_UNKNOWN`, `EVENT_LOG_UNREADABLE` and `TOO_MANY_LOG_READS`; those of a change of egress rules:
`EGRESS_CHANGE_UNAVAILABLE`, `EGRESS_CHANGE_UNSUPPORTED`, `EGRESS_CHANGE_BUSY`, `EGRESS_CHANGE_OUTCOME_UNKNOWN`,
`EGRESS_NOT_FILTERED`, `EGRESS_RULES_REFUSED` and `SANDBOX_CHANGING`; and those of volumes at create:
`VOLUME_NOT_FOUND`, `VOLUME_IN_USE`, `VOLUME_NOT_AVAILABLE`, `VOLUME_UNSUPPORTED`, `TOO_MANY_VOLUMES`,
`VOLUMES_UNAVAILABLE`, `VOLUME_ATTACH_FAILED` and `SANDBOX_HAS_VOLUMES`. So are those of a sandbox's lifecycle, its
templates from images, its secrets and SSH: `LIFECYCLE_BUSY`, `IDLE_PAUSE_NOT_CHANGEABLE`,
`IDLE_PAUSE_CHANGE_UNSUPPORTED`, `IDLE_PAUSE_OUTCOME_UNKNOWN`, `MAX_SPEND_BELOW_SPEND`, `USAGE_NOT_CURRENT`,
`MAX_SPEND_REACHED`, `SPEND_CAP_REACHED`, `TEMPLATE_BUILD_IN_PROGRESS`, `TEMPLATE_BUILD_NOT_FOUND`,
`TEMPLATE_BUILD_RATE_LIMITED`, `TEMPLATE_BUILD_REFUSED`, `TEMPLATE_BUILDS_UNAVAILABLE`, `TEMPLATE_IN_USE`,
`TEMPLATE_LIMIT_REACHED`, `TEMPLATE_NAME_TAKEN`, `SECRETS_CHANGE_BUSY`, `SECRETS_UNAVAILABLE`, `SECRETS_UNSUPPORTED`,
`SECRETS_REFUSED`, `SECRETS_NEED_EGRESS_FILTERING`, `SECRETS_FAILED`, `SECRETS_OUTCOME_UNKNOWN`, `SSH_KEYS_BUSY`,
`SSH_UNAVAILABLE`, `SSH_UNSUPPORTED`, `SSH_KEYS_REVOKED`, `SSH_KEY_REFUSED`, `SSH_FAILED`, `SSH_OUTCOME_UNKNOWN`,
`DENIED_BY_SANDBOX_RULES`, `TERMINAL_UNAVAILABLE`, `SESSIONS_NOT_CLOSABLE` and `COMMAND_STOP_UNCONFIRMED`. So are those
of a sandbox with no end and of the free sandbox: `NO_END_NEEDS_CARD`, `NO_END_UNAVAILABLE`, `FREE_SANDBOX_OPTIONS`,
`FREE_SANDBOX_MCP_ONLY`, `FREE_SANDBOX_EXISTS`, `FREE_SANDBOX_CREATING`, `FREE_SANDBOX_HOURS_USED`, `FREE_SANDBOX_SIZE`
and `FREE_SANDBOX_UNAVAILABLE` (see "Lifetime" and "The free sandbox"). A break in an audit log's chain is not an answer
of redu's: `AuditChainException` is a `\RuntimeException` of its own (see "Audit log").

## Options

```php
$client = new Redu\Sandbox\Client(
    apiKey: getenv('REDU_API_KEY') ?: null,
    baseUrl: getenv('REDU_API_BASE') ?: 'https://console.redu.cloud',
    requestTimeout: 120.0, // one HTTP request, in seconds; redu holds a sandbox request up to about 40 s
    pollInterval: 5.0,     // seconds between reads of a request that answered 202
    maxRateLimitRetries: 2,
    userAgent: 'my-agent/1.0',
);
```

A read of a request that answered 202 (`getRequest`, and every wait on a 202) is held by redu for up to 10 s while the
request runs, so it answers as soon as the request ends; that read may take at least 60 s
(`Sandboxes::REQUEST_READ_TIMEOUT_MIN`), whatever `requestTimeout:` says (0, no limit, stays no limit).

`httpClient:` takes your own `Redu\Sandbox\Http\HttpClient` (one method, `send`) to send the requests through another
stack. The default, `CurlHttpClient`, opens a new connection for every request: libcurl sends a request again by itself
when a reused connection turns out to be closed, and a command start or a create sent twice can run twice. An
`HttpClient` of your own must never send a request again by itself either.

## Development

The tests need PHP 8.2 or later with the curl extension, and Composer: `composer install`, then `vendor/bin/phpunit`.
They also run in an official Composer image, which carries PHP:

```sh
docker run --rm --user $(id -u):$(id -g) -e HOME=/tmp/home -v "$PWD":/work -w /work composer:2.8.4 composer install
docker run --rm --user $(id -u):$(id -g) -e HOME=/tmp/home -v "$PWD":/work -w /work composer:2.8.4 php vendor/bin/phpunit
```

The tests run against `tests/Fake/FakeRedu.php`, a fake redu on PHP's built-in server (`php -S`, started by the tests)
that answers as the redu API's sandbox routes do, as the Go fake does. When those routes change, change the fake with
them. `tests/ReadmeTest.php` parses every `php` block of this README and runs them in order against the fake.
`tests/NoDashesTest.php` fails on any em dash or en dash in the repo. `tests/fixtures/audit-chain.json` holds a real
audit log as the sandbox service wrote it, and JSON texts with the hash Python's `json` module gives them, which the
chain check must match. `.github/workflows/test.yml` runs the whole suite on PHP 8.2, 8.3 and 8.4 on every push and pull
request.

## Releasing

Packagist takes the package `redu-cloud/sandbox-sdk` from its repository,
https://github.com/redu-cloud/redu-sandbox-sdk-php, and each version from a Git tag (`v0.1.0`); `Client::VERSION`
carries the same number, so set it before you tag. `composer validate --strict` checks `composer.json`, and
`composer archive` shows what an install gets: `.gitattributes` keeps the tests, their configuration and the CI
workflow out of it, and out of the zip of a tag.

## License

Apache License 2.0 (`Apache-2.0`): see the [LICENSE](LICENSE) file. Copyright 2026 REDU CLOUD LTD.
