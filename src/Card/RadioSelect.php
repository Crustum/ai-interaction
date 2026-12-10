<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card radio select.
 *
 * @phpstan-consistent-constructor
 */
class RadioSelect extends Select
{
    /**
     * Maximum options per radio select.
     *
     * @var int
     */
    public const int MAX_RADIO_OPTIONS = 10;

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        parent::validate();

        if ($this->options->count() > static::MAX_RADIO_OPTIONS) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable radio selects support at most {0} options.', static::MAX_RADIO_OPTIONS));
        }
    }

    /**
     * Render the element.
     *
     * @template TResult
     * @param \Crustum\AiInteraction\Card\ActionRenderer<TResult> $renderer Action renderer
     * @return TResult
     */
    public function renderWith(ActionRenderer $renderer): mixed
    {
        return $renderer->renderRadioSelect($this);
    }
}
