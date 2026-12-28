<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card link.
 *
 * @phpstan-consistent-constructor
 */
class Link implements CardElement
{
    /**
     * Create a new link.
     *
     * @param string $label Link label
     * @param string $url Link URL
     */
    public function __construct(protected string $label, protected string $url)
    {
        $this->validate();
    }

    /**
     * Create a new link.
     *
     * @param string $label Link label
     * @param string $url Link URL
     * @return static
     */
    public static function new(string $label, string $url): static
    {
        return new static($label, $url);
    }

    /**
     * Link label.
     *
     * @return string
     */
    public function label(): string
    {
        return $this->label;
    }

    /**
     * Link URL.
     *
     * @return string
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return "{$this->label}: {$this->url}";
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->label === '' || (!str_starts_with($this->url, 'http://') && !str_starts_with($this->url, 'https://'))) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable card link requires a label and an absolute HTTP URL.'));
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
        return $renderer->renderLink($this);
    }
}
