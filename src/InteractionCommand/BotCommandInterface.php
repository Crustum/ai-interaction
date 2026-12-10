<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * A command runnable on a plain bot without an agent.
 *
 * Extends the named operation with a run entry widened to the minimal
 * bot adapter: accepting the supertype is a wider acceptance set, so one
 * method body satisfies both this and `CommandInterface` (contravariance,
 * runtime-verified). Stateful dialog commands opt in through
 * `StatefulCommandInterface`: they keep this signature and run on the
 * dialog stateful adapter. Harnesses needing the full
 * `CommandAdapterInterface` stay on `CommandInterface` directly and are
 * not mountable on bot adapters — `Commands::run` reports those as a
 * failed execution, never a TypeError leak.
 */
interface BotCommandInterface extends CommandInterface
{
    /**
     * Runs the command with adapter-supplied raw text.
     *
     * @param \Crustum\AiInteraction\InteractionCommand\BotAdapterInterface<mixed> $adapter Active adapter.
     * @param string $value Raw text supplied by the adapter, preserved by dispatch.
     * @return void
     */
    public function run(BotAdapterInterface $adapter, string $value): void;
}
