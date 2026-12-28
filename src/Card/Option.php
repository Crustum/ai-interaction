<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card select option.
 */
class Option
{
    /**
     * Maximum text length.
     *
     * @var int
     */
    public const int MAX_LENGTH = 75;

    /**
     * Create a new option.
     *
     * @param string $label Option label
     * @param string $value Option value
     * @param ?string $description Option description
     */
    public function __construct(protected string $label, protected string $value, protected ?string $description = null)
    {
        $this->validate();
    }

    /**
     * Option label.
     *
     * @return string
     */
    public function label(): string
    {
        return $this->label;
    }

    /**
     * Option value.
     *
     * @return string
     */
    public function value(): string
    {
        return $this->value;
    }

    /**
     * Option description.
     *
     * @return ?string
     */
    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        if ($this->label === '' || $this->value === '' || $this->description === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable select option labels and values must not be empty.'));
        }

        if (mb_strlen($this->label) > static::MAX_LENGTH || mb_strlen($this->value) > static::MAX_LENGTH || mb_strlen((string)$this->description) > static::MAX_LENGTH) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable select option text must not exceed {0} characters.', static::MAX_LENGTH));
        }
    }
}
