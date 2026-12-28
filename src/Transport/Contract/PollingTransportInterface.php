<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Long-poll transport contract.
 *
 * Used by Telegram getUpdates and Github REST poll. Returns neutral
 * envelopes; offset handling stays with the caller.
 */
interface PollingTransportInterface
{
    /**
     * Poll for inbound envelopes.
     *
     * @param int $timeoutSeconds Long-poll seconds; 0 returns immediately.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> Inbound envelopes.
     */
    public function receive(int $timeoutSeconds): array;
}
