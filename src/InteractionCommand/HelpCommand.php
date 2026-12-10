<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Lists the mounted commands through the adapter.
 *
 * Stateless: runs on the minimal bot adapter, so plain bots without an
 * agent list their commands with no dummy wiring.
 */
final readonly class HelpCommand implements ConcurrentCommandInterface, BotCommandInterface
{
    /**
     * Presentation-neutral identifier.
     *
     * @var string
     */
    private string $name;

    /**
     * Creates a help command.
     *
     * @param string $name Name it answers to, including the leading slash.
     */
    public function __construct(string $name = '/help')
    {
        $this->name = $name;
    }

    /**
     * Returns the slash-prefixed identifier it answers to.
     *
     * @return string Slash-prefixed command name.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Returns one line for a listing of what can be typed here.
     *
     * @return string Command description.
     */
    public function describe(): string
    {
        return __d('crustum/ai_interaction', 'Lists what can be typed here.');
    }

    /**
     * Notifies every mounted command name with its description.
     *
     * Widened to the minimal bot adapter (supertype acceptance): full
     * adapters stay valid callers, plain-bot adapters work with no dummy
     * agent. Satisfies `CommandInterface` by contravariance.
     *
     * @param \Crustum\AiInteraction\InteractionCommand\BotAdapterInterface<mixed> $adapter Active adapter.
     * @param string $value Raw text supplied by the adapter, preserved by dispatch.
     * @return void
     */
    public function run(BotAdapterInterface $adapter, string $value): void
    {
        foreach ($adapter->commands()->all() as $command) {
            $adapter->notify($command->name() . ' — ' . $command->describe());
        }
    }
}
