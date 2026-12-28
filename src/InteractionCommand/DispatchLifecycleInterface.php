<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Dispatch lifecycle owned by the bus side.
 *
 * Admission gate, outcome hook, and the mounted command registry:
 * everything `Commands::run` needs before and after the command body.
 */
interface DispatchLifecycleInterface
{
    /**
     * Decides whether a command may run.
     *
     * Refusal returns control to the caller without dispatch or completion.
     *
     * @param \Crustum\AiInteraction\InteractionCommand\CommandInterface $command Command asking for admission.
     * @return bool True when the command may run.
     */
    public function admit(CommandInterface $command): bool;

    /**
     * Receives the technical dispatch outcome.
     *
     * @param \Crustum\AiInteraction\InteractionCommand\CommandExecution $execution Dispatch outcome.
     * @return mixed Template output.
     */
    public function afterExecution(CommandExecution $execution): mixed;

    /**
     * Returns mounted commands in mounting order.
     *
     * @return \Crustum\AiInteraction\InteractionCommand\Commands Mounted commands.
     */
    public function commands(): Commands;
}
