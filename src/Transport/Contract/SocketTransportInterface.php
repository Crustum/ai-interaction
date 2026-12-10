<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Socket transport contract.
 *
 * Used by Slack Socket Mode and RocketChat DDP. The connection is opened
 * lazily and reconnected with backoff by the implementation.
 */
interface SocketTransportInterface
{
    /**
     * Wait for inbound envelopes over the socket.
     *
     * Already-acknowledged envelopes only; implementations ack on read
     * before returning, so retries never double-deliver.
     *
     * @param int $timeoutSeconds Seconds to wait for envelopes to arrive.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> Inbound envelopes.
     */
    public function receive(int $timeoutSeconds): array;
}
