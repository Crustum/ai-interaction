<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

use Cake\Collection\CollectionInterface;

/**
 * Portable card table.
 *
 * @phpstan-consistent-constructor
 */
class Table implements CardElement
{
    /**
     * Maximum columns per table.
     *
     * @var int
     */
    public const int MAX_COLUMNS = 20;

    /**
     * Maximum rows per table.
     *
     * @var int
     */
    public const int MAX_ROWS = 100;

    /**
     * Table headers.
     *
     * @var array<int, string>
     */
    protected array $headers = [];

    /**
     * Table rows.
     *
     * @var \Cake\Collection\CollectionInterface<int, array<int, string>>
     */
    protected CollectionInterface $rows;

    /**
     * Table caption.
     *
     * @var ?string
     */
    protected ?string $caption = null;

    /**
     * Create a new table.
     */
    public function __construct()
    {
        $this->rows = collection([]);
    }

    /**
     * Create a new table.
     *
     * @return static
     */
    public static function new(): static
    {
        return new static();
    }

    /**
     * Table headers.
     *
     * @return array<int, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Table rows.
     *
     * @return \Cake\Collection\CollectionInterface<int, array<int, string>>
     */
    public function rows(): CollectionInterface
    {
        return $this->rows->compile();
    }

    /**
     * Table caption.
     *
     * @return ?string
     */
    public function caption(): ?string
    {
        return $this->caption;
    }

    /**
     * Derive a table with the given headers.
     *
     * @param array<int, string> $headers Table headers
     * @return static
     */
    public function withHeaders(array $headers): static
    {
        $table = clone $this;
        $table->headers = array_values($headers);

        return $table;
    }

    /**
     * Derive a table with an appended row.
     *
     * @param array<int, string> $row Table row
     * @return static
     */
    public function row(array $row): static
    {
        /** @var array<int, array<int, string>> $list */
        $list = [...$this->rows->toList(), array_values($row)];
        $table = clone $this;
        $table->rows = collection($list);

        return $table;
    }

    /**
     * Derive a table with the given caption.
     *
     * @param string $caption Table caption
     * @return static
     */
    public function withCaption(string $caption): static
    {
        $table = clone $this;
        $table->caption = $caption;

        return $table;
    }

    /**
     * Plain text fallback.
     *
     * @return string
     */
    public function fallbackText(): string
    {
        /** @var \Cake\Collection\CollectionInterface<int, string> $texts */
        $texts = $this->rows()->prependItem($this->headers)->map(fn(array $row): string => implode(' | ', $row));

        return implode("\n", $texts->toList());
    }

    /**
     * Validate the element.
     *
     * @return void
     */
    public function validate(): void
    {
        $columns = count($this->headers);

        if ($columns === 0 || $columns > static::MAX_COLUMNS || $this->rows->count() > static::MAX_ROWS || in_array('', $this->headers, true)) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable tables require between 1 and {0} non-empty headers and at most {1} rows.', static::MAX_COLUMNS, static::MAX_ROWS));
        }

        if (!$this->rows->filter(fn(array $row): bool => count($row) !== $columns)->isEmpty()) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Every portable table row must match the header column count.'));
        }

        if ($this->caption === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Portable table captions must not be empty.'));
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
        return $renderer->renderTable($this);
    }
}
