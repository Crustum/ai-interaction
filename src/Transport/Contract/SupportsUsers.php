<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport user directory capability.
 */
interface SupportsUsers
{
    /**
     * User by id.
     *
     * @param string $id User id.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null User reference, null when unknown.
     */
    public function getUser(string $id): ?UserRef;

    /**
     * Find a user by name.
     *
     * @param string $name Username.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null User reference, null when unknown.
     */
    public function findUser(string $name): ?UserRef;
}
