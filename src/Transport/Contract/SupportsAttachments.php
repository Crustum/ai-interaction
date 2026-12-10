<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport attachment capability.
 */
interface SupportsAttachments
{
    /**
     * Download attachment bytes.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\AttachmentRef $file Attachment reference.
     * @param int $maxBytes Maximum response size in bytes.
     * @param int $timeout Request timeout in seconds.
     * @return string Attachment bytes.
     */
    public function downloadAttachment(AttachmentRef $file, int $maxBytes, int $timeout): string;

    /**
     * Send an attachment.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundAttachment $file Attachment payload.
     * @param ?string $caption Caption text.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function sendAttachment(Target $target, OutboundAttachment $file, ?string $caption = null): SentRef;
}
