<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/** What Sandboxes::cancelTemplateBuild() did. */
final readonly class TemplateBuildCancel
{
    /** A build that had ended is no longer listed; the template it made stays (204). */
    public const FORGOTTEN = 'forgotten';
    /** A running build stops at its next step, cleans up and then reads failed: cancel it again to forget it. */
    public const CANCELLING = 'cancelling';
    /** Too late to stop: it is registering its template, which is then billed until it is deleted. */
    public const FINISHING = 'finishing';
    /** redu had no answer within its wait: cancel it again in a moment (its $workflowId is not read at /requests). */
    public const PENDING = 'pending';

    /**
     * @param string $status FORGOTTEN, CANCELLING, FINISHING or PENDING
     * @param string|null $workflowId on PENDING: the request's id, which GET /v1/sandboxes/requests does not read
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?string $message = null,
        public ?string $hint = null,
        public ?string $workflowId = null,
    ) {
    }
}
