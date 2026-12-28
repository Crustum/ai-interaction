<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

use Cake\Collection\CollectionInterface;

/**
 * Portable card action group.
 *
 * @phpstan-consistent-constructor
 */
class Actions implements CardElement
{
    /**
     * Maximum controls per group.
     *
     * @var int
     */
    public const int MAX_CONTROLS = 25;

    /**
     * Group controls.
     *
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\ActionElement>
     */
    protected CollectionInterface $children;

    /**
     * Create a new action group.
     *
     * @param \Crustum\AiInteraction\Card\ActionElement ...$children Action controls
     */
    public function __construct(ActionElement ...$children)
    {
        /** @var array<int, \Crustum\AiInteraction\Card\ActionElement> $list */
        $list = array_values($children);
        $this->children = collection($list);
        $this->validate();
    }

    /**
     * Create a new action group.
     *
     * @param \Crustum\AiInteraction\Card\ActionElement ...$children Action controls
     * @return static
     */
    public static function new(ActionElement ...$children): static
    {
        return new static(...$children);
    }

    /**
     * Group controls.
     *
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\ActionElement>
     */
    public function children(): CollectionInterface
    {
        return $this->children->compile();
    }

    /**
     * Derive a group with the given controls.
     *
     * @param \Crustum\AiInteraction\Card\ActionElement ...$children Action controls
     * @return static
     */
    public function withChildren(ActionElement ...$children): static
    {
        /** @var array<int, \Crustum\AiInteraction\Card\ActionElement> $list */
        $list = array_values($children);
        $actions = clone $this;
        $actions->children = collection($list);
        $actions->validate();

        return $actions;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return __d('crustum/ai_interaction', 'Choose an action');
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->children->isEmpty() || $this->children->count() > static::MAX_CONTROLS) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable card action groups require between 1 and {0} controls.', static::MAX_CONTROLS));
        }

        $this->children->each(function (ActionElement $child): void {
            $child->validate();
        });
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
        return $renderer->renderActions($this);
    }
}
