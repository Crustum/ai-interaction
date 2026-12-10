<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport direct message capability.
 */
interface SupportsDirectMessages
{
    /**
     * Open a direct message channel with a user.
     *
     * @param string $userId User id.
     * @return string Direct message channel id.
     */
    public function openDirectMessage(string $userId): string;
}
