<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\InteractionCommand;

use Crustum\AiInteraction\InteractionCommand\BotAdapterInterface;
use Crustum\AiInteraction\InteractionCommand\CommandExecution;
use Crustum\AiInteraction\InteractionCommand\CommandInterface;
use Crustum\AiInteraction\InteractionCommand\Commands;
use Crustum\AiInteraction\InteractionCommand\HelpCommand;
use Crustum\AiInteraction\InteractionCommand\StatefulCommandInterface;
use PHPUnit\Framework\TestCase;

/**
 * Stateful marker contract: bot-compatible commands keep the stateless path.
 */
final class StatefulCommandTest extends TestCase
{
    public function testStatefulMarkerRunsOnTheMinimalBotAdapter(): void
    {
        $command = new class implements StatefulCommandInterface {
            public function name(): string
            {
                return '/stateful';
            }

            public function describe(): string
            {
                return 'A stateful test command.';
            }

            public function run(BotAdapterInterface $adapter, string $value): void
            {
                $adapter->notify('stateful-ok');
            }
        };
        $commands = new Commands()->addCommand([$command]);
        $adapter = $this->botAdapter($commands);

        $outcome = $commands->run('/stateful', '', $adapter);

        self::assertInstanceOf(CommandExecution::class, $outcome);
        self::assertSame('completed', $outcome->status);
        self::assertSame(['stateful-ok'], $adapter->notices);
    }

    public function testStatelessHelpPathIsUnchanged(): void
    {
        $commands = new Commands()->addCommand([new HelpCommand()]);
        $adapter = $this->botAdapter($commands);

        $outcome = $commands->run('/help', '', $adapter);

        self::assertInstanceOf(CommandExecution::class, $outcome);
        self::assertSame('completed', $outcome->status);
        self::assertSame(['/help — Lists what can be typed here.'], $adapter->notices);
    }

    /**
     * Builds a minimal bot adapter double.
     *
     * @param \Crustum\AiInteraction\InteractionCommand\Commands $mounted Mounted commands.
     * @return object Minimal adapter with collected notices.
     */
    private function botAdapter(Commands $mounted): object
    {
        return new class ($mounted) implements BotAdapterInterface {
            /**
             * Collected notice lines.
             *
             * @var list<string>
             */
            public array $notices = [];

            /**
             * @param \Crustum\AiInteraction\InteractionCommand\Commands $mounted Mounted commands.
             */
            public function __construct(private Commands $mounted)
            {
            }

            public function notify(string $text): void
            {
                $this->notices[] = $text;
            }

            public function warn(string $text): void
            {
            }

            public function error(string $text): void
            {
            }

            public function admit(CommandInterface $command): bool
            {
                return true;
            }

            public function afterExecution(CommandExecution $execution): mixed
            {
                return $execution;
            }

            public function commands(): Commands
            {
                return $this->mounted;
            }
        };
    }
}
