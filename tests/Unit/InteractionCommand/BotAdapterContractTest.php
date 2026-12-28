<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\InteractionCommand;

use Crustum\AiInteraction\InteractionCommand\BotAdapterInterface;
use Crustum\AiInteraction\InteractionCommand\ClearCommand;
use Crustum\AiInteraction\InteractionCommand\CommandExecution;
use Crustum\AiInteraction\InteractionCommand\CommandInterface;
use Crustum\AiInteraction\InteractionCommand\Commands;
use Crustum\AiInteraction\InteractionCommand\HelpCommand;
use PHPUnit\Framework\TestCase;

/**
 * Bot-adapter contract: plain bots without an agent run stateless commands.
 *
 * The double implements only `BotAdapterInterface` (no agent, no store) —
 * `/help` must complete with notices while stateful `/clear` reports a
 * failed execution instead of leaking a TypeError.
 */
final class BotAdapterContractTest extends TestCase
{
    public function testBotAdapterRunsHelpAndReportsStatefulCommandsAsFailed(): void
    {
        $commands = new Commands()->addCommand([new HelpCommand(), new ClearCommand()]);
        $adapter = new class ($commands) implements BotAdapterInterface {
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

        $help = $commands->run('/help', '', $adapter);
        self::assertInstanceOf(CommandExecution::class, $help);
        self::assertSame('completed', $help->status);
        self::assertSame(
            ['/help — Lists what can be typed here.', '/clear — Starts a new conversation, leaving the current one stored.'],
            $adapter->notices,
        );

        $clear = $commands->run('/clear', '', $adapter);
        self::assertInstanceOf(CommandExecution::class, $clear);
        self::assertSame('failed', $clear->status);
        self::assertStringContainsString('full CommandAdapterInterface', (string)$clear->exception?->getMessage());

        $unknown = $commands->run('/missing', '', $adapter);
        self::assertInstanceOf(CommandExecution::class, $unknown);
        self::assertSame('unknown', $unknown->status);
    }
}
