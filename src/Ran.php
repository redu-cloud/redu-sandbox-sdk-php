<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * Whether a command ran, as far as its answers say. It is set only on the exceptions of Sandboxes::exec() and
 * Sandboxes::startCommand(); it is null on every other exception.
 */
enum Ran: string
{
    /** The command ran (502 exec_result_lost). Check its effects before running it again. */
    case Yes = 'yes';
    /** Nothing ran. Running it again is safe (with a new Idempotency-Key when the key was yours). */
    case No = 'no';
    /**
     * It may have run, or may still run. Repeat it only with the same Idempotency-Key, which never runs it
     * twice, or check its effects first.
     */
    case Unknown = 'unknown';
}
