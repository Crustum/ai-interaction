<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport status capability.
 */
interface SupportsStatuses
{
    /**
     * Update the thread status.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Status target.
     * @param ?string $status Status text, null clears it.
     * @return void
     */
    public function updateStatus(Target $target, ?string $status = null): void;
}
