<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Shared transport contract.
 *
 * Send and edit primitives every platform supports. Richer capabilities
 * are optional interfaces so narrow platforms do not lie about coverage.
 */
interface TransportInterface
{
    /**
     * Send a message to a target.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function send(Target $target, OutboundMessage $message): SentRef;

    /**
     * Edit a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Replacement message.
     * @return void
     */
    public function edit(Target $target, string $messageId, OutboundMessage $message): void;

    /**
     * Delete a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @return void
     */
    public function delete(Target $target, string $messageId): void;
}
