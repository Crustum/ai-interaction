<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Deferred answers the host loop collects after dispatch.
 */
interface SelectionInterface
{
    /**
     * Requests a later invocation with the chosen value, then returns immediately.
     *
     * @param \Crustum\AiInteraction\InteractionCommand\Selection $request Pending selection request.
     * @return void
     */
    public function requestSelection(Selection $request): void;
}
