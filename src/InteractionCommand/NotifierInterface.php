<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Human-facing notices through the adapter.
 */
interface NotifierInterface
{
    /**
     * Communicates information to the person through this adapter.
     *
     * @param string $text Information text.
     * @return void
     */
    public function notify(string $text): void;

    /**
     * Communicates a warning to the person through this adapter.
     *
     * @param string $text Warning text.
     * @return void
     */
    public function warn(string $text): void;

    /**
     * Communicates an expected failure to the person.
     *
     * This does not interrupt the command or change execution status.
     *
     * @param string $text Failure text.
     * @return void
     */
    public function error(string $text): void;
}
