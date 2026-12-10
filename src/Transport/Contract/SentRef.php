<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Sent message reference.
 *
 * Platform message handle for later edits. No Thread behavior.
 */
final readonly class SentRef
{
    /**
     * @param string $id Platform message id (ts, message_id, _id).
     * @param array<string, mixed> $raw Raw platform response for debugging.
     */
    public function __construct(
        public string $id,
        public array $raw = [],
    ) {
    }
}
