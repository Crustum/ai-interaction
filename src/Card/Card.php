<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

use Cake\Collection\CollectionInterface;

/**
 * Portable card.
 *
 * @phpstan-consistent-constructor
 */
class Card
{
    /**
     * Card elements.
     *
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\CardElement>
     */
    protected CollectionInterface $children;

    /**
     * Card subtitle.
     *
     * @var ?string
     */
    protected ?string $subtitle = null;

    /**
     * Explicit fallback text.
     *
     * @var ?string
     */
    protected ?string $fallback = null;

    /**
     * Platform payloads.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $raw = [];

    /**
     * Create a new card.
     *
     * @param ?string $title Card title
     */
    public function __construct(protected ?string $title = null)
    {
        $this->children = collection([]);
    }

    /**
     * Create a new card.
     *
     * @param ?string $title Card title
     * @return static
     */
    public static function new(?string $title = null): static
    {
        return new static($title);
    }

    /**
     * Card title.
     *
     * @return ?string
     */
    public function title(): ?string
    {
        return $this->title;
    }

    /**
     * Card subtitle.
     *
     * @return ?string
     */
    public function subtitle(): ?string
    {
        return $this->subtitle;
    }

    /**
     * Card elements.
     *
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\CardElement>
     */
    public function children(): CollectionInterface
    {
        return $this->children->compile();
    }

    /**
     * Explicit fallback text.
     *
     * @return ?string
     */
    public function fallback(): ?string
    {
        return $this->fallback;
    }

    /**
     * Platform payloads.
     *
     * @return array<string, array<string, mixed>>
     */
    public function raw(): array
    {
        return $this->raw;
    }

    /**
     * Derive a card with the given subtitle.
     *
     * @param string $subtitle Card subtitle
     * @return static
     */
    public function withSubtitle(string $subtitle): static
    {
        $card = clone $this;
        $card->subtitle = $subtitle;

        return $card;
    }

    /**
     * Derive a card with the given elements.
     *
     * @param \Crustum\AiInteraction\Card\CardElement ...$children Card elements
     * @return static
     */
    public function withChildren(CardElement ...$children): static
    {
        /** @var array<int, \Crustum\AiInteraction\Card\CardElement> $list */
        $list = array_values($children);
        $card = clone $this;
        $card->children = collection($list);

        return $card;
    }

    /**
     * Derive a card with an appended element.
     *
     * @param \Crustum\AiInteraction\Card\CardElement $child Card element
     * @return static
     */
    public function add(CardElement $child): static
    {
        return $this->withChildren(...$this->children->append([$child])->toList());
    }

    /**
     * Derive a card with the given fallback text.
     *
     * @param string $fallback Fallback text
     * @return static
     */
    public function withFallback(string $fallback): static
    {
        $card = clone $this;
        $card->fallback = $fallback;

        return $card;
    }

    /**
     * Derive a card with the given platform payload.
     *
     * @param string $platform Platform name
     * @param array<string, mixed> $payload Platform payload
     * @return static
     */
    public function withRaw(string $platform, array $payload): static
    {
        $card = clone $this;
        $card->raw = [...$this->raw, $platform => $payload];

        return $card;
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

        return $this->fallback ?? $this->title ?? $texts->filter(fn(string $text): bool => $text !== '')->first() ?? '';
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        foreach (['title' => $this->title, 'subtitle' => $this->subtitle, 'fallback' => $this->fallback] as $name => $value) {
            if ($value === '') {
                throw new InvalidCardException(__d('crustum/ai_interaction', 'Card [{0}] must not be empty.', $name));
            }
        }

        $this->children->each(function (CardElement $child): void {
            $child->validate();
        });
    }
}
