<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card action element.
 */
interface ActionElement
{
    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string;

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void;

    /**
     * Render the element.
     *
     * @template TResult
     * @param \Crustum\AiInteraction\Card\ActionRenderer<TResult> $renderer Action renderer
     * @return TResult
     */
    public function renderWith(ActionRenderer $renderer): mixed;
}
