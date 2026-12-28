<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card divider.
 *
 * @phpstan-consistent-constructor
 */
class Divider implements CardElement
{
    /**
     * Create a new divider.
     *
     * @return static
     */
    public static function new(): static
    {
        return new static();
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return '';
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
    }

    /**
     * Render the element.
     *
     * @template TResult
     * @param \Crustum\AiInteraction\Card\CardRenderer<TResult> $renderer Card renderer
     * @return TResult
     */
    public function renderWith(CardRenderer $renderer): mixed
    {
        return $renderer->renderDivider($this);
    }
}
