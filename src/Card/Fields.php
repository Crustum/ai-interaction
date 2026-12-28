<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

use Cake\Collection\CollectionInterface;

/**
 * Portable card field group.
 *
 * @phpstan-consistent-constructor
 */
class Fields implements CardElement
{
    /**
     * Maximum fields per group.
     *
     * @var int
     */
    public const int MAX_FIELDS = 25;

    /**
     * Group fields.
     *
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\Field>
     */
    protected CollectionInterface $children;

    /**
     * Create a new field group.
     *
     * @param \Crustum\AiInteraction\Card\Field ...$fields Field elements
     */
    public function __construct(Field ...$fields)
    {
        /** @var array<int, \Crustum\AiInteraction\Card\Field> $list */
        $list = array_values($fields);
        $this->children = collection($list);
        $this->validate();
    }

    /**
     * Create a new field group.
     *
     * @param \Crustum\AiInteraction\Card\Field ...$fields Field elements
     * @return static
     */
    public static function new(Field ...$fields): static
    {
        return new static(...$fields);
    }

    /**
     * Group fields.
     *
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\Field>
     */
    public function children(): CollectionInterface
    {
        return $this->children->compile();
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        /** @var \Cake\Collection\CollectionInterface<int, string> $texts */
        $texts = $this->children->map(fn(Field $field): string => $field->fallbackText());

        return implode("\n", $texts->toList());
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->children->isEmpty() || $this->children->count() > static::MAX_FIELDS) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable card field groups require between 1 and {0} fields.', static::MAX_FIELDS));
        }

        $this->children->each(function (Field $field): void {
            $field->validate();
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
        return $renderer->renderFields($this);
    }
}
