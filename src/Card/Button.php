<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card button.
 *
 * @phpstan-consistent-constructor
 */
class Button implements ActionElement
{
    /**
     * Button label.
     *
     * @var string
     */
    protected string $label;

    /**
     * Button value.
     *
     * @var ?string
     */
    protected ?string $value = null;

    /**
     * Action callback URL.
     *
     * @var ?string
     */
    protected ?string $callbackUrl = null;

    /**
     * Button style.
     *
     * @var \Crustum\AiInteraction\Card\ButtonStyle
     */
    protected ButtonStyle $style = ButtonStyle::Default;

    /**
     * Whether the button fires once.
     *
     * @var bool
     */
    protected bool $once = false;

    /**
     * Create a new button.
     *
     * @param string $id Button identifier
     */
    public function __construct(protected string $id)
    {
        $this->label = $id;
        $this->validate();
    }

    /**
     * Create a new button.
     *
     * @param string $id Button identifier
     * @return static
     */
    public static function new(string $id): static
    {
        return new static($id);
    }

    /**
     * Button identifier.
     *
     * @return string
     */
    public function id(): string
    {
        return $this->id;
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
     * Button value.
     *
     * @return ?string
     */
    public function value(): ?string
    {
        return $this->value;
    }

    /**
     * Action callback URL.
     *
     * @return ?string
     */
    public function callbackUrl(): ?string
    {
        return $this->callbackUrl;
    }

    /**
     * Button style.
     *
     * @return \Crustum\AiInteraction\Card\ButtonStyle
     */
    public function style(): ButtonStyle
    {
        return $this->style;
    }

    /**
     * Whether the button fires once.
     *
     * @return bool
     */
    public function isOnce(): bool
    {
        return $this->once;
    }

    /**
     * Derive a button with the given label.
     *
     * @param string $label Button label
     * @return static
     */
    public function withLabel(string $label): static
    {
        $button = clone $this;
        $button->label = $label;

        return $button;
    }

    /**
     * Derive a button with the given value.
     *
     * @param string|int $value Button value
     * @return static
     */
    public function withValue(string|int $value): static
    {
        $button = clone $this;
        $button->value = (string)$value;

        return $button;
    }

    /**
     * Derive a button with the given callback URL.
     *
     * @param string $url Callback URL
     * @return static
     */
    public function withCallbackUrl(string $url): static
    {
        $button = clone $this;
        $button->callbackUrl = $url;
        $button->validate();

        return $button;
    }

    /**
     * Derive a button that fires once.
     *
     * @param bool $once Whether the button fires once
     * @return static
     */
    public function once(bool $once = true): static
    {
        $button = clone $this;
        $button->once = $once;

        return $button;
    }

    /**
     * Derive a primary button.
     *
     * @return static
     */
    public function primary(): static
    {
        return $this->withStyle(ButtonStyle::Primary);
    }

    /**
     * Derive a danger button.
     *
     * @return static
     */
    public function danger(): static
    {
        return $this->withStyle(ButtonStyle::Danger);
    }

    /**
     * Derive a button with the given style.
     *
     * @param \Crustum\AiInteraction\Card\ButtonStyle $style Button style
     * @return static
     */
    protected function withStyle(ButtonStyle $style): static
    {
        $button = clone $this;
        $button->style = $style;

        return $button;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return $this->label;
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->id === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable card action ID must not be empty.'));
        }

        if ($this->label === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable card action label must not be empty.'));
        }

        if ($this->callbackUrl !== null && !str_starts_with($this->callbackUrl, 'https://')) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable card callback URL must be an absolute HTTPS URL.'));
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
        return $renderer->renderButton($this);
    }
}
