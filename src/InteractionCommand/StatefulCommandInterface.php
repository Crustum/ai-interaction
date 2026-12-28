<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * A bot command needing dialog state beyond the minimal adapter.
 *
 * Marker only: the run signature stays `BotCommandInterface`, so the
 * stateless dispatch path is untouched. Dialog routers spotting this
 * marker build the stateful adapter (thread scope plus locks) instead
 * of the minimal one; every other host keeps passing its own bot
 * adapter through unchanged.
 */
interface StatefulCommandInterface extends BotCommandInterface
{
}
