<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card action renderer.
 *
 * @template TResult
 */
interface ActionRenderer
{
    /**
     * Render a button.
     *
     * @param \Crustum\AiInteraction\Card\Button $button Button element
     * @return TResult
     */
    public function renderButton(Button $button): mixed;

    /**
     * Render a link button.
     *
     * @param \Crustum\AiInteraction\Card\LinkButton $button Link button element
     * @return TResult
     */
    public function renderLinkButton(LinkButton $button): mixed;

    /**
     * Render a select.
     *
     * @param \Crustum\AiInteraction\Card\Select $select Select element
     * @return TResult
     */
    public function renderSelect(Select $select): mixed;

    /**
     * Render a radio select.
     *
     * @param \Crustum\AiInteraction\Card\RadioSelect $select Radio select element
     * @return TResult
     */
    public function renderRadioSelect(RadioSelect $select): mixed;
}
