<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Neutral user reference.
 *
 * Plain data only, no behavior, no resolvers.
 */
final readonly class UserRef
{
    /**
     * @param string $id Platform user id.
     * @param ?string $username Platform username.
     * @param ?string $name Display name.
     * @param bool $isBot Whether the user is a bot.
     * @param bool $isSelf Whether the user is the bot itself.
     */
    public function __construct(
        public string $id,
        public ?string $username = null,
        public ?string $name = null,
        public bool $isBot = false,
        public bool $isSelf = false,
    ) {
    }

    /**
     * User data.
     *
     * @return array{id: string, username: string|null, name: string|null, isBot: bool, isSelf: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'isBot' => $this->isBot,
            'isSelf' => $this->isSelf,
        ];
    }
}
