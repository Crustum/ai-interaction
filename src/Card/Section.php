<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

use Cake\Collection\CollectionInterface;

/**
 * Portable card section.
 *
 * @phpstan-consistent-constructor
 */
class Section implements CardElement
{
    /**
     * Section elements.
     *
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\CardElement>
     */
    protected CollectionInterface $children;

    /**
     * Create a new section.
     *
     * @param \Crustum\AiInteraction\Card\CardElement ...$children Section elements
     */
    public function __construct(CardElement ...$children)
    {
        /** @var array<int, \Crustum\AiInteraction\Card\CardElement> $list */
        $list = array_values($children);
        $this->children = collection($list);
    }

    /**
     * Create a new section.
     *
     * @param \Crustum\AiInteraction\Card\CardElement ...$children Section elements
     * @return static
     */
    public static function new(CardElement ...$children): static
    {
        return new static(...$children);
    }

    /**
     * Section elements.
     *
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\CardElement>
     */
    public function children(): CollectionInterface
    {
        return $this->children->compile();
    }

    /**
     * Derive a section with the given elements.
     *
     * @param \Crustum\AiInteraction\Card\CardElement ...$children Section elements
     * @return static
     */
    public function withChildren(CardElement ...$children): static
    {
        /** @var array<int, \Crustum\AiInteraction\Card\CardElement> $list */
        $list = array_values($children);
        $section = clone $this;
        $section->children = collection($list);

        return $section;
    }

    /**
     * Derive a section with an appended element.
     *
     * @param \Crustum\AiInteraction\Card\CardElement $child Section element
     * @return static
     */
    public function add(CardElement $child): static
    {
        return $this->withChildren(...$this->children->append([$child])->toList());
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        /** @var \Cake\Collection\CollectionInterface<int, string> $texts */
        $texts = $this->children->map(fn(CardElement $child): string => $child->fallbackText());

        return implode("\n", $texts->filter(fn(string $text): bool => $text !== '')->toList());
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        $this->children->each(function (CardElement $child): void {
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
        return $renderer->renderSection($this);
    }
}
