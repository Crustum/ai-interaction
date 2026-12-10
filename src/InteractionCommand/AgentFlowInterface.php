<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Messages\UserMessage;

/**
 * Agent flow owned by the adapter.
 */
interface AgentFlowInterface
{
    /**
     * Returns the answering agent.
     *
     * @return \Crustum\Ai\Contracts\Agent Answering agent.
     */
    public function agent(): Agent;

    /**
     * Replaces the answering agent within the current conversation.
     *
     * @param \Crustum\Ai\Contracts\Agent $agent Replacement agent.
     * @return void
     */
    public function useAgent(Agent $agent): void;

    /**
     * Submits a prompt to the adapter agent flow without receiving its answer.
     *
     * @param \Crustum\Ai\Messages\UserMessage $prompt Generated agent prompt.
     * @return void
     */
    public function promptAgent(UserMessage $prompt): void;
}
