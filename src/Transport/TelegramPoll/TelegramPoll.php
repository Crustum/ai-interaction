<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\TelegramPoll;

use Crustum\AiInteraction\Transport\Contract\PollingTransportInterface;
use Crustum\AiInteraction\Transport\Telegram\TelegramClient;
use Crustum\AiInteraction\Transport\Telegram\TelegramWebhookParser;

/**
 * Telegram long-poll transport.
 *
 * Ported from the Panifex Bot API client's `getUpdates` plus the transport
 * pump's `ingestUpdates`/`isStale`: pulls updates, advances the offset past
 * every update seen, drops updates that predate the session, and parses the
 * rest with the same parser the webhook path uses — so a message arriving by
 * poll and the same message arriving by webhook produce identical envelopes.
 *
 * Allowlist policy, greetings, local commands and streaming stay in the
 * consuming plugin (Panifex); this class only moves protocol bytes into
 * neutral envelopes.
 */
final class TelegramPoll implements PollingTransportInterface
{
    /**
     * Create a new long-poll transport.
     *
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramClient $client Bot API client.
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramWebhookParser $parser Webhook parser reused for poll updates.
     * @param int $offset Offset of the next update.
     * @param int $startedAt Unix timestamp the session started at; older updates are stale.
     */
    public function __construct(
        protected TelegramClient $client,
        protected TelegramWebhookParser $parser,
        protected int $offset = 0,
        protected int $startedAt = 0,
    ) {
    }

    /**
     * Offset of the next update.
     *
     * @return int
     */
    public function offset(): int
    {
        return $this->offset;
    }

    /**
     * Poll for inbound envelopes.
     *
     * @param int $timeoutSeconds Long-poll seconds; 0 returns immediately.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> Inbound envelopes.
     */
    public function receive(int $timeoutSeconds): array
    {
        $envelopes = [];

        foreach ($this->client->getUpdates($this->offset, $timeoutSeconds) as $update) {
            $this->offset = max($this->offset, (int)($update['update_id'] ?? 0) + 1);

            if ($this->isStale($update)) {
                continue;
            }

            array_push($envelopes, ...$this->parser->events($update));
        }

        return $envelopes;
    }

    /**
     * Whether an update was sent before this session started.
     *
     * Telegram holds undelivered updates for 24 hours; without this, starting
     * a session pulls everything said to a quiet bot out of the queue.
     *
     * @param array<string, mixed> $update Raw Telegram update object.
     * @return bool Whether the update predates this session.
     */
    protected function isStale(array $update): bool
    {
        $sentAt = (int)($update['message']['date'] ?? $update['callback_query']['message']['date'] ?? 0);

        return $sentAt > 0 && $sentAt < $this->startedAt;
    }
}
