<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Git\Format;

use Crustum\AiInteraction\Card\ActionElement;
use Crustum\AiInteraction\Card\ActionRenderer;
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\CardElement;
use Crustum\AiInteraction\Card\CardRenderer as CardRendererContract;
use Crustum\AiInteraction\Card\Divider;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Image;
use Crustum\AiInteraction\Card\InvalidCardException;
use Crustum\AiInteraction\Card\Link;
use Crustum\AiInteraction\Card\LinkButton;
use Crustum\AiInteraction\Card\Option;
use Crustum\AiInteraction\Card\RadioSelect;
use Crustum\AiInteraction\Card\Section;
use Crustum\AiInteraction\Card\Select;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\Format\PlaceholderTokens;

/**
 * Git notes markdown card renderer.
 *
 * Shared by git hosting notes without interactive widgets: buttons and
 * selects degrade to text. Raw cards may carry a verbatim body under
 * `raw[RAW_KEY]['body']`.
 *
 * @implements \Crustum\AiInteraction\Card\CardRenderer<string>
 * @implements \Crustum\AiInteraction\Card\ActionRenderer<string>
 */
abstract class GitNotesMarkdown implements ActionRenderer, CardRendererContract
{
    /**
     * Raw payload key for a verbatim body.
     *
     * @var string
     */
    protected const string RAW_KEY = '';

    /**
     * Maximum body bytes.
     *
     * @var int
     */
    protected const int MAX_BYTES = 262144;

    /**
     * Platform label for limit errors.
     *
     * @var string
     */
    protected const string PLATFORM_LABEL = '';

    /**
     * Render the card body.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return string
     */
    public static function render(Card $card): string
    {
        $card->validate();

        if (is_string($card->raw()[static::RAW_KEY]['body'] ?? null)) {
            return $card->raw()[static::RAW_KEY]['body'];
        }

        $renderer = new static();

        /** @var array<int, string> $blocks */
        $blocks = collection([
            $card->title() === null ? '' : '**' . static::escape($card->title()) . '**',
            $card->subtitle() === null ? '' : '_' . static::escape($card->subtitle()) . '_',
        ])->append($card->children()->map(fn(CardElement $element): string => $element->renderWith($renderer))->toList())
            ->filter(fn(string $block): bool => $block !== '')
            ->toList();

        $body = $blocks === [] ? static::escape($card->fallbackText()) : implode("\n\n", $blocks);

        if (strlen($body) > static::MAX_BYTES) {
            throw new InvalidCardException(__d('crustum/ai_interaction', '{0} card exceeds the {1} byte limit.', static::PLATFORM_LABEL, static::MAX_BYTES));
        }

        return $body;
    }

    /**
     * Render the text.
     *
     * @param \Crustum\AiInteraction\Card\Text $text Text element
     * @return string
     */
    public function renderText(Text $text): string
    {
        return $text->isRaw() ? $text->text() : static::escape($text->text());
    }

    /**
     * Render the image.
     *
     * @param \Crustum\AiInteraction\Card\Image $image Image element
     * @return string
     */
    public function renderImage(Image $image): string
    {
        return '![' . static::label($image->alt() ?? '') . '](' . static::destination($image->url()) . ')';
    }

    /**
     * Render the divider.
     *
     * @param \Crustum\AiInteraction\Card\Divider $divider Divider element
     * @return string
     */
    public function renderDivider(Divider $divider): string
    {
        return '---';
    }

    /**
     * Render the link.
     *
     * @param \Crustum\AiInteraction\Card\Link $link Link element
     * @return string
     */
    public function renderLink(Link $link): string
    {
        return static::link($link->label(), $link->url());
    }

    /**
     * Render the fields.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Fields element
     * @return string
     */
    public function renderFields(Fields $fields): string
    {
        return $fields->children()->map(fn(Field $field): string => '- **' . static::escape($field->label()) . ':** ' . static::escape($field->value()))->implode("\n");
    }

    /**
     * Render the table.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Table element
     * @return string
     */
    public function renderTable(Table $table): string
    {
        /** @var array<int, string> $rows */
        $rows = collection([static::row($table->headers())])
            ->appendItem('|' . str_repeat(' --- |', count($table->headers())))
            ->append($table->rows()->map(static::row(...))->toList())
            ->toList();

        $rows = implode("\n", $rows);

        return $table->caption() === null ? $rows : $rows . "\n\n_" . static::escape($table->caption()) . '_';
    }

    /**
     * Render the section.
     *
     * @param \Crustum\AiInteraction\Card\Section $section Section element
     * @return string
     */
    public function renderSection(Section $section): string
    {
        return $section->children()
            ->map(fn(CardElement $element): string => $element->renderWith($this))
            ->filter(fn(string $block): bool => $block !== '')
            ->implode("\n\n");
    }

    /**
     * Render the actions.
     *
     * @param \Crustum\AiInteraction\Card\Actions $actions Actions element
     * @return string
     */
    public function renderActions(Actions $actions): string
    {
        return $actions->children()->map(fn(ActionElement $action): string => $action->renderWith($this))->implode("\n");
    }

    /**
     * Render the button.
     *
     * @param \Crustum\AiInteraction\Card\Button $button Button element
     * @return string
     */
    public function renderButton(Button $button): string
    {
        return '- **' . static::escape($button->label()) . '**';
    }

    /**
     * Render the link button.
     *
     * @param \Crustum\AiInteraction\Card\LinkButton $button Link button
     * @return string
     */
    public function renderLinkButton(LinkButton $button): string
    {
        return '- ' . static::link($button->label(), $button->url());
    }

    /**
     * Render the select.
     *
     * @param \Crustum\AiInteraction\Card\Select $select Select element
     * @return string
     */
    public function renderSelect(Select $select): string
    {
        $prefix = $select->label() === null ? '' : static::escape($select->label()) . ': ';

        return $select->options()
            ->map(fn(Option $option): string => '- **' . $prefix . static::escape($option->label()) . '**')
            ->implode("\n");
    }

    /**
     * Render the radio select.
     *
     * @param \Crustum\AiInteraction\Card\RadioSelect $select Radio select
     * @return string
     */
    public function renderRadioSelect(RadioSelect $select): string
    {
        return $this->renderSelect($select);
    }

    /**
     * Table row.
     *
     * @param array<int, string> $cells Row cells
     * @return string
     */
    protected static function row(array $cells): string
    {
        /** @var array<int, string> $escaped */
        $escaped = collection($cells)
            ->map(fn(string $cell): string => str_replace(['|', "\n"], ['\\|', ' '], static::escape($cell)))
            ->toList();

        return '| ' . implode(' | ', $escaped) . ' |';
    }

    /**
     * Markdown link.
     *
     * @param string $label Link label
     * @param string $url Link URL
     * @return string
     */
    protected static function link(string $label, string $url): string
    {
        return '[' . static::label($label) . '](' . static::destination($url) . ')';
    }

    /**
     * Link destination.
     *
     * @param string $url Link URL
     * @return string
     */
    protected static function destination(string $url): string
    {
        return strtr($url, [' ' => '%20', '(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E', "\n" => '%0A', "\r" => '%0D']);
    }

    /**
     * Link label.
     *
     * @param string $text Label text
     * @return string
     */
    protected static function label(string $text): string
    {
        return str_replace(['[', ']'], ['\[', '\]'], static::escape($text));
    }

    /**
     * Escape the text.
     *
     * @param string $text Plain text
     * @return string
     */
    protected static function escape(string $text): string
    {
        $verbatim = fn(array $match): string => $match[0];

        return PlaceholderTokens::protect(
            PlaceholderTokens::strip($text),
            [PlaceholderTokens::FENCE => $verbatim, '/```.*?(?:```|$)/s' => $verbatim, '/`[^`\n]*`/' => $verbatim],
            fn(string $text): string => strtr($text, static::escapeMap()),
        );
    }

    /**
     * Escape replacements for plain text.
     *
     * @return array<string, string>
     */
    protected static function escapeMap(): array
    {
        return ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;'];
    }
}
