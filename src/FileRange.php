<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * A part of a file read from a sandbox: $data (at most 8 MiB) starting at $offset. $next is where the next part
 * starts. $size is the file's size, or -1 while the sandbox does not know it (a file that is still growing, a
 * /proc file).
 */
final readonly class FileRange
{
    public function __construct(
        public string $data,
        public int $offset,
        public int $next,
        public int $size,
    ) {
    }
}
