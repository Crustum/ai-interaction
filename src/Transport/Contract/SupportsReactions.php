<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport reaction capability.
 *
 * Platforms without reactions simply do not implement it.
 */
interface SupportsReactions
{
    /**
     * Add a reaction to a message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $emoji Reaction emoji.
     * @return void
     */
    public function addReaction(Target $target, string $messageId, string $emoji): void;

    /**
     * Remove a reaction from a message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param string $emoji Reaction emoji.
     * @return void
     */
    public function removeReaction(Target $target, string $messageId, string $emoji): void;
}
