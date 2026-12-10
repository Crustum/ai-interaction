<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Neutral channel reference.
 *
 * Plain data only, no behavior, no resolvers.
 */
final readonly class ChannelRef
{
    /**
     * @param string $id Platform channel id.
     * @param ?string $name Channel name.
     * @param bool $isDirectMessage Whether the channel is a direct message.
     * @param ?int $memberCount Member count, null when unknown or not applicable.
     */
    public function __construct(
        public string $id,
        public ?string $name = null,
        public bool $isDirectMessage = false,
        public ?int $memberCount = null,
    ) {
    }

    /**
     * Channel data.
     *
     * @return array{id: string, name: string|null, isDirectMessage: bool, memberCount: int|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'isDirectMessage' => $this->isDirectMessage,
            'memberCount' => $this->memberCount,
        ];
    }
}
