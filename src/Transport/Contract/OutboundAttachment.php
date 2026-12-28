<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Neutral outbound attachment.
 *
 * Either carries bytes or points at them. The client decides how to upload.
 */
final readonly class OutboundAttachment
{
    /**
     * @param string $name File name.
     * @param string $mimeType Media type.
     * @param ?string $contents In-memory bytes.
     * @param ?string $path Local path when bytes live on disk.
     * @param ?string $url Remote URL when the file is already hosted.
     */
    public function __construct(
        public string $name,
        public string $mimeType = 'application/octet-stream',
        public ?string $contents = null,
        public ?string $path = null,
        public ?string $url = null,
    ) {
    }
}
