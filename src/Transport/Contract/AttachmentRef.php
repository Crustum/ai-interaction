<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Neutral inbound attachment reference.
 *
 * Carries identity only. Byte fetching stays in the platform client.
 */
final readonly class AttachmentRef
{
    /**
     * @param ?string $id Platform file identifier.
     * @param ?string $url Remote URL when the platform exposes one.
     * @param string $mimeType Media type.
     * @param ?string $name File name.
     * @param ?int $size File size in bytes.
     */
    public function __construct(
        public ?string $id = null,
        public ?string $url = null,
        public string $mimeType = 'application/octet-stream',
        public ?string $name = null,
        public ?int $size = null,
    ) {
    }

    /**
     * Attachment data.
     *
     * @return array{id: string|null, url: string|null, mimeType: string, name: string|null, size: int|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'mimeType' => $this->mimeType,
            'name' => $this->name,
            'size' => $this->size,
        ];
    }
}
