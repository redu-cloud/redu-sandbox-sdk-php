<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** The answer of Sandboxes::writeFile(): the path and how many bytes were written. */
final readonly class WrittenFile
{
    public string $path;
    public int $bytes;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->path = $f->str('path');
        $this->bytes = $f->int('bytes');
    }
}
