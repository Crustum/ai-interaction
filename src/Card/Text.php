<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card text block.
 *
 * @phpstan-consistent-constructor
 */
class Text implements CardElement
{
    /**
     * Create a new text block.
     *
     * @param string $text Text content
     * @param bool $raw Whether the text is raw markup
     */
    public function __construct(protected string $text, protected bool $raw = false)
    {
        $this->validate();
    }

    /**
     * Create a new text block.
     *
     * @param string $text Text content
     * @return static
     */
    public static function new(string $text): static
    {
        return new static($text);
    }

    /**
     * Text content.
     *
     * @return string
     */
    public function text(): string
    {
        return $this->text;
    }

    /**
     * Whether the text is raw markup.
     *
     * @return bool
     */
    public function isRaw(): bool
    {
        return $this->raw;
    }

    /**
     * Derive a text block with the given raw flag.
     *
     * @param bool $raw Whether the text is raw markup
     * @return static
     */
    public function asRaw(bool $raw = true): static
    {
        $text = clone $this;
        $text->raw = $raw;

        return $text;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return $this->text;
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->text === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable card text must not be empty.'));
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
        return $renderer->renderText($this);
    }
}
