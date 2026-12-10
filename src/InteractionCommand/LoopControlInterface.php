<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Host loop control through the adapter.
 */
interface LoopControlInterface
{
    /**
     * Requests the host loop to run task text as the next turn input, then returns immediately.
     *
     * @param string $text Task text for the host loop to run as the next turn input.
     * @param string|null $origin Task origin label shown instead of the text, null runs silently.
     * @return void
     */
    public function requestTask(string $text, ?string $origin = null): void;

    /**
     * Stops the active interaction through this adapter.
     *
     * @return void
     */
    public function stop(): void;
}
