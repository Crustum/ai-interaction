<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\SlackSocket;

use Crustum\AiInteraction\Transport\SlackSocket\SlackSocketConnection;

/**
 * In-memory Socket Mode connection for tests.
 */
final class FakeSlackSocketConnection implements SlackSocketConnection
{
    /**
     * @var list<string|null>
     */
    private array $queued;

    /**
     * @var list<string>
     */
    public array $sent = [];

    public bool $closed = false;

    /**
     * @param list<string|null> $queued Queued inbound messages.
     */
    public function __construct(array $queued = [])
    {
        $this->queued = $queued;
    }

    public function receive(float $timeout): ?string
    {
        return array_shift($this->queued);
    }

    public function send(string $payload): void
    {
        $this->sent[] = $payload;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
