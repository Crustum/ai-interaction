<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

/**
 * Presentation-independent operations and invocation lifecycle supplied by an adapter.
 *
 * Composite of the role interfaces: hosts implement roles, dispatch keeps
 * the full contract. New code typehints the narrowest role it uses.
 * Plain bots without an agent implement `BotAdapterInterface` instead.
 *
 * @template-covariant TOutput
 * @extends \Crustum\AiInteraction\InteractionCommand\BotAdapterInterface<TOutput>
 */
interface CommandAdapterInterface extends BotAdapterInterface, ConversationScopeInterface, SelectionInterface, AgentFlowInterface, LoopControlInterface, PreferencesInterface
{
}
