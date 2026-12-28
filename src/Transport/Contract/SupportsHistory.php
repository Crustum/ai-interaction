<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport history capability.
 *
 * Yields inbound envelopes newest last; callers paginate with the
 * cursor the platform hands back.
 */
interface SupportsHistory
{
    /**
     * Read history envelopes.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target What to read.
     * @param ?int $limit Maximum envelopes.
     * @param ?string $cursor Pagination cursor.
     * @return iterable<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function listMessages(Target $target, ?int $limit = null, ?string $cursor = null): iterable;
}
