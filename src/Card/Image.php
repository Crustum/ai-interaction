<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card image.
 *
 * @phpstan-consistent-constructor
 */
class Image implements CardElement
{
    /**
     * Create a new image.
     *
     * @param string $url Image URL
     * @param ?string $alt Alternative text
     */
    public function __construct(protected string $url, protected ?string $alt = null)
    {
        $this->validate();
    }

    /**
     * Create a new image.
     *
     * @param string $url Image URL
     * @param ?string $alt Alternative text
     * @return static
     */
    public static function new(string $url, ?string $alt = null): static
    {
        return new static($url, $alt);
    }

    /**
     * Image URL.
     *
     * @return string
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * Alternative text.
     *
     * @return ?string
     */
    public function alt(): ?string
    {
        return $this->alt;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return $this->alt ?? $this->url;
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if (!str_starts_with($this->url, 'http://') && !str_starts_with($this->url, 'https://')) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable card image URL must be an absolute HTTP URL.'));
        }

        if ($this->alt === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable card image alt text must not be empty.'));
        }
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
        return $renderer->renderImage($this);
    }
}
