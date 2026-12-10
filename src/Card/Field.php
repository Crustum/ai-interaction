<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card field.
 *
 * @phpstan-consistent-constructor
 */
class Field
{
    /**
     * Create a new field.
     *
     * @param string $label Field label
     * @param string $value Field value
     */
    public function __construct(protected string $label, protected string $value)
    {
        $this->validate();
    }

    /**
     * Create a new field.
     *
     * @param string $label Field label
     * @param string $value Field value
     * @return static
     */
    public static function new(string $label, string $value): static
    {
        return new static($label, $value);
    }

    /**
     * Field label.
     *
     * @return string
     */
    public function label(): string
    {
        return $this->label;
    }

    /**
     * Field value.
     *
     * @return string
     */
    public function value(): string
    {
        return $this->value;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return "{$this->label}: {$this->value}";
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->label === '' || $this->value === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable card field labels and values must not be empty.'));
        }
    }
}
