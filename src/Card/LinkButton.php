<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card link button.
 *
 * @phpstan-consistent-constructor
 */
class LinkButton implements ActionElement
{
    /**
     * Create a new link button.
     *
     * @param string $label Button label
     * @param string $url Button URL
     */
    public function __construct(protected string $label, protected string $url)
    {
        $this->validate();
    }

    /**
     * Create a new link button.
     *
     * @param string $label Button label
     * @param string $url Button URL
     * @return static
     */
    public static function new(string $label, string $url): static
    {
        return new static($label, $url);
    }

    /**
     * Button label.
     *
     * @return string
     */
    public function label(): string
    {
        return $this->label;
    }

    /**
     * Button URL.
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
        if ($this->label === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable link button label must not be empty.'));
        }

        if (!str_starts_with($this->url, 'http://') && !str_starts_with($this->url, 'https://')) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable link button URL must be an absolute HTTP URL.'));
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
        return $renderer->renderLinkButton($this);
    }
}
