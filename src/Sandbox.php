<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A sandbox as /v1/sandboxes answers it. Times are ISO 8601 strings, as redu sends them; money is in GBP, as
 * floats.
 */
readonly class Sandbox
{
    public string $id;
    public ?string $name;
    public string $template;
    /** "running" once it can run commands; "paused" and "suspended" after a pause or a suspend; others come from the sandbox service. */
    public string $status;
    public ?string $createdAt;
    /**
     * When it is deleted by itself unless it is extended. Null: no end (created or extended with timeout_s 0), it runs
     * until it is deleted; never that it has ended.
     */
    public ?string $expiresAt;
    public ?string $ipAddress;
    /** True for a sandbox made with public: it can have public names and a web terminal. */
    public bool $public;
    /** The address inside redu its names forward to, once it has a name. It is not reachable from the internet. */
    public ?string $publicAddress;
    /** @var list<PublicName> its public names, on a public sandbox */
    public array $dns;
    /** What it has cost so far. Needs the redu API version that adds spend caps; null before it. */
    public ?float $spend;
    /** Its own spend cap, when it was made with one. */
    public ?float $maxSpend;
    /**
     * When the usage $spend comes from was read, or null before the first read. redu reads usage about every
     * minute and the sandbox service reports it at its own interval, so $spend can trail what it has cost.
     */
    public ?string $spendUpdatedAt;
    /**
     * The latest it can live, however often it is extended: the platform's longest life after its create (30 days
     * unless raised). Null: no latest end (a sandbox with no end, or a platform with no longest life), and from an API
     * before extend. An account with no card is held to 30 days whatever it says (Sandboxes::limits(), $maxLifetimeS).
     */
    public ?string $maxExpiresAt;
    /** The id of the snapshot it was created from (create(snapshot: ...)), or null. */
    public ?string $fromSnapshot;
    /** The id of the sandbox it is a copy of (fork()), or null. */
    public ?string $forkedFrom;
    /**
     * What it may connect out to. A sandbox created without rules reads "allow", no rules and a null updatedAt.
     * Needs the redu API version that adds egress rules; null before it.
     */
    public ?SandboxEgress $egress;
    /**
     * Its size as it is now: its template's, or what its create asked for; a resize changes $vcpus and $memoryMb. It
     * is the size it is billed at. Null when redu does not report it (an API from before sizes).
     */
    public ?int $vcpus;
    public ?int $memoryMb;
    public ?int $diskGb;
    /** The private network it was created on (create(networkId: ...)), or null. */
    public ?string $networkId;
    /** @var list<SandboxVolume> the volumes attached to it (create(volumes: ...)); empty when it has none */
    public array $volumes;
    /**
     * The sizes a resize of it may ask, or null. redu leaves it out when the sandbox service reported no range (the
     * general bounds apply: vCPUs 1 to 4, memory 1024 to 8192 MB), and sends it null when the service reports that the
     * sandbox cannot be resized; both read null here.
     */
    public ?SandboxResizeRange $resizeRange;
    /**
     * Seconds without activity before it is paused by itself (create(idlePauseS: ...), Sandboxes::setLifecycle()); 0
     * never pauses it. Null when the sandbox service reports none.
     */
    public ?int $idlePauseS;
    /** @var list<SecretView> its secrets bound to hosts: each one's name and hosts, never a value; empty when it has none */
    public array $secrets;
    /**
     * True for the account's free sandbox (Sandboxes::create(free: true)): 1 vCPU and 1 GB of memory, never charged, with
     * its hours limited each month (Sandboxes::limits(), $freeSandbox). False for any other, and from an API before it.
     */
    public bool $free;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->name = $f->optStr('name');
        $this->template = $f->str('template');
        $this->status = $f->str('status');
        $this->createdAt = $f->optStr('created_at');
        $this->expiresAt = $f->optStr('expires_at');
        $this->ipAddress = $f->optStr('ip_address');
        $this->public = $f->bool('public');
        $this->publicAddress = $f->optStr('public_address');
        $this->dns = array_map(static fn (array $n) => new PublicName($n), $f->objects('dns'));
        $this->spend = $f->optFloat('spend');
        $this->maxSpend = $f->optFloat('max_spend');
        $this->spendUpdatedAt = $f->optStr('spend_updated_at');
        $this->maxExpiresAt = $f->optStr('max_expires_at');
        $this->fromSnapshot = $f->optStr('from_snapshot');
        $this->forkedFrom = $f->optStr('forked_from');
        $egress = $f->optObject('egress');
        $this->egress = $egress === null ? null : new SandboxEgress($egress);
        $this->vcpus = $f->optInt('vcpus');
        $this->memoryMb = $f->optInt('memory_mb');
        $this->diskGb = $f->optInt('disk_gb');
        $this->networkId = $f->optStr('network_id');
        $this->volumes = array_map(static fn (array $v): SandboxVolume => new SandboxVolume($v), $f->objects('volumes'));
        $range = $f->optObject('resize_range');
        $this->resizeRange = $range === null ? null : SandboxResizeRange::fromJson($range);
        $this->idlePauseS = $f->optInt('idle_pause_s');
        $this->secrets = array_map(static fn (array $x): SecretView => new SecretView($x), $f->objects('secrets'));
        $this->free = $f->bool('free');
    }
}
