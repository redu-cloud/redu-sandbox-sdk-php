<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * One read of a request that answered 202: still running ($done false), or how it ended. A request that ended
 * in a failure is thrown as the ReduException it ended with, not returned as a state.
 */
final readonly class RequestState
{
    public function __construct(
        public bool $done,
        public ?RequestKind $kind,
        public string $workflowId,
        /** redu's sentence while it is still running. */
        public string $message = '',
        /** Set when a create is done, or a fork (the new copy). */
        public ?Sandbox $sandbox = null,
        /** Set when a public name's add is done. */
        public ?PublicName $name = null,
        /** Set when a terminal's open is done. It carries no password: that was answered once, with the open's 202. */
        public ?Terminal $terminal = null,
        /** Set when a terminal's close is done. */
        public ?TerminalClosed $terminalClosed = null,
        /** Set when an extend is done. */
        public ?ExtendedSandbox $extended = null,
        /** Set when a pause, a suspend or a resume is done. */
        public ?SandboxState $state = null,
        /** Set when a snapshot's take is done. */
        public ?Snapshot $snapshot = null,
        /** Set when a resize is done: the sandbox at its new size. */
        public ?ResizedSandbox $resized = null,
        /** Set when a change of egress rules is done: the rules now. */
        public ?EgressChange $egress = null,
        /** Set when a lifecycle change is done: the lifecycle after it, and what it changed. */
        public ?LifecycleChanged $lifecycle = null,
        /** Set when a change of secrets is done: the secrets the sandbox has now (names and hosts). */
        public ?SandboxSecrets $secrets = null,
        /** Set when a change of SSH keys is done: the sandbox's SSH now. */
        public ?SandboxSsh $ssh = null,
        /** Set when a template build's start is done: the build once redu accepted it (it then goes on by itself). */
        public ?TemplateBuild $build = null,
    ) {
    }
}
