<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * A root shell in a sandbox over the platform's websocket (Sandboxes::openTerminal() where the platform offers it): any
 * live sandbox, private ones included. See StreamSession for how to open it; its token never shows in a dump.
 */
final readonly class TerminalSession extends StreamSession
{
}
