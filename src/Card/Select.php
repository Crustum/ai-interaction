<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

use Cake\Collection\CollectionInterface;

/**
 * Portable card select.
 *
 * @phpstan-consistent-constructor
 */
class Select implements ActionElement
{
    /**
     * Maximum options per select.
     *
     * @var int
     */
    public const int MAX_OPTIONS = 100;

    /**
     * Select label.
     *
     * @var ?string
     */
    protected ?string $label = null;

    /**
     * Select placeholder.
     *
     * @var ?string
     */
    protected ?string $placeholder = null;

    /**
     * Select options.
     *
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\Option>
     */
    protected CollectionInterface $options;

    /**
     * Create a new select.
     *
     * @param string $id Select identifier
     */
    public function __construct(protected string $id)
    {
        $this->options = collection([]);
        $this->validateId();
    }

    /**
     * Create a new select.
     *
     * @param string $id Select identifier
     * @return static
     */
    public static function new(string $id): static
    {
        return new static($id);
    }

    /**
     * Select identifier.
     *
     * @return string
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Select label.
     *
     * @return ?string
     */
    public function label(): ?string
    {
        return $this->label;
    }

    /**
     * Select placeholder.
     *
     * @return ?string
     */
    public function placeholder(): ?string
    {
        return $this->placeholder;
    }

    /**
     * Select options.
     *
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\Option>
     */
    public function options(): CollectionInterface
    {
        return $this->options->compile();
    }

    /**
     * Derive a select with the given label.
     *
     * @param string $label Select label
     * @return static
     */
    public function withLabel(string $label): static
    {
        $select = clone $this;
        $select->label = $label;

        return $select;
    }

    /**
     * Derive a select with the given placeholder.
     *
     * @param string $placeholder Select placeholder
     * @return static
     */
    public function withPlaceholder(string $placeholder): static
    {
        $select = clone $this;
        $select->placeholder = $placeholder;

        return $select;
    }

    /**
     * Derive a select with an appended option.
     *
     * @param string $label Option label
     * @param string|int $value Option value
     * @param ?string $description Option description
     * @return static
     */
    public function option(string $label, string|int $value, ?string $description = null): static
    {
        /** @var array<int, \Crustum\AiInteraction\Card\Option> $list */
        $list = [...$this->options->toList(), new Option($label, (string)$value, $description)];
        $select = clone $this;
        $select->options = collection($list);

        return $select;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        return $this->label ?? __d('crustum/ai_interaction', 'Choose an option');
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        $this->validateId();

        if ($this->label === '' || $this->placeholder === '' || $this->options->isEmpty() || $this->options->count() > static::MAX_OPTIONS) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable selects require between 1 and {0} options and non-empty presentation text.', static::MAX_OPTIONS));
        }

        $this->options->each(function (Option $option): void {
            $option->validate();
        });
    }

    /**
     * Validate the select identifier.
     *
     * @return void
     */
    protected function validateId(): void
    {
        if ($this->id === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A portable select ID must not be empty.'));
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
        return $renderer->renderSelect($this);
    }
}
