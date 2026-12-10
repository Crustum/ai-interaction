<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Minimal host contract for bots without an agent.
 *
 * Everything `Commands::run` needs plus everything stateless commands
 * (`/help`) need: admission gate, outcome hook, registry listing, and
 * human-facing notices. No agent, no store, no participant, no
 * selection/task/stop — a plain bot implements these four methods
 * honestly instead of faking a full adapter with a dummy agent.
 *
 * @template-covariant TOutput
 */
interface BotAdapterInterface extends NotifierInterface, DispatchLifecycleInterface
{
}
