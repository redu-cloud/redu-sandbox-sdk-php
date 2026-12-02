<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * Why an account cannot have its free sandbox now (FreeSandbox::$reason), in redu's words: $code (such as
 * free_sandbox_unavailable, trial_exhausted or account_suspended), $message, and $hint, the next step (null when redu
 * gives none).
 */
final readonly class FreeSandboxReason
{
    public string $code;
    public string $message;
    public ?string $hint;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->code = $f->str('code');
        $this->message = $f->str('message');
        $this->hint = $f->optStr('hint');
    }
}
