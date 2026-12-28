<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card element.
 */
interface CardElement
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
     * @param \Crustum\AiInteraction\Card\CardRenderer<TResult> $renderer Card renderer
     * @return TResult
     */
    public function renderWith(CardRenderer $renderer): mixed;
}
