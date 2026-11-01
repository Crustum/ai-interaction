<?php
declare(strict_types=1);

namespace Crustum\AiInteraction;

use Cake\Console\CommandCollection;
use Cake\Core\BasePlugin;
use Crustum\AiInteraction\Command\AiChatCommand;
use Override;

/**
 * Plugin for Crustum/AiInteraction
 */
class AiInteractionPlugin extends BasePlugin
{
    /**
     * Registers plugin console commands.
     *
     * @param \Cake\Console\CommandCollection $commands Command collection.
     * @return \Cake\Console\CommandCollection Command collection.
     */
    #[Override]
    public function console(CommandCollection $commands): CommandCollection
    {
        return $commands->add(AiChatCommand::defaultName(), AiChatCommand::class);
    }
}
