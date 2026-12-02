<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** The answer of Sandboxes::setSecrets() and removeSecrets(): the secrets the sandbox has now, names and hosts only. */
final readonly class SandboxSecrets
{
    public string $id;
    /** @var list<SecretView> */
    public array $secrets;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->secrets = array_map(static fn (array $s): SecretView => new SecretView($s), $f->objects('secrets'));
    }
}
