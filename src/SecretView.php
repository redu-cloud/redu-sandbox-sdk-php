<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A secret as redu shows it: its name and hosts, never its value (Sandbox::$secrets, SandboxSecrets::$secrets). */
final readonly class SecretView
{
    public string $name;
    /** @var list<string> */
    public array $hosts;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->name = $f->requiredStr('name');
        $this->hosts = $f->optStrings('hosts') ?? [];
    }
}
