<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport channel directory capability.
 */
interface SupportsChannels
{
    /**
     * Channel by id.
     *
     * @param string $id Channel id.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null Channel reference, null when unknown.
     */
    public function getChannel(string $id): ?ChannelRef;

    /**
     * Find a channel by name.
     *
     * @param string $name Channel name.
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null Channel reference, null when unknown.
     */
    public function findChannel(string $name): ?ChannelRef;
}
