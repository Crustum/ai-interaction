<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram\Format;

use Crustum\AiInteraction\Card\ActionRenderer;
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\ButtonStyle;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\CardElement;
use Crustum\AiInteraction\Card\CardRenderer;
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
 * Telegram keyboard renderer.
 *
 * Ported from AiDialog Telegram KeyboardRenderer. Renders cards with
 * already-prepared action values — callback preparation stays in AiDialog,
 * shared code only enforces the `|` separator and 64 byte callback limit.
 *
 * @implements \Crustum\AiInteraction\Card\CardRenderer<string>
 * @implements \Crustum\AiInteraction\Card\ActionRenderer<array<int, array<int, array<string, string>>>>
 */
class Keyboard implements ActionRenderer, CardRenderer
{
    /**
     * Buttons per row.
     *
     * @var int
     */
    protected const int BUTTONS_PER_ROW = 8;

    /**
     * Button rows.
     *
     * @var array<int, array<int, array<string, string>>>
     */
    protected array $buttons = [];

    /**
     * Render the message payload.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return array<string, mixed>
     */
    public function render(Card $card): array
    {
        return $card->raw()['telegram'] ?? $this->payload($card);
    }

    /**
     * Message payload.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return array<string, mixed>
     */
    protected function payload(Card $card): array
    {
        $html = $this->html($card);

        $length = static::length($html);

        if ($length === 0 || $length > 4096) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Telegram card text must contain between 1 and 4096 characters.'));
        }

        return ['text' => $html, 'parse_mode' => 'HTML', ...$this->keyboard()];
    }

    /**
     * Card HTML.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return string
     */
    protected function html(Card $card): string
    {
        $this->buttons = [];

        /** @var array<int, string> $parts */
        $parts = collection([
            $card->title() === null ? '' : $this->heading($card->title()),
            $card->subtitle() === null ? '' : $this->caption($card->subtitle()),
        ])->append($card->children()->map(fn(CardElement $child): string => $child->renderWith($this))->toList())->toList();

        $html = $this->join($parts);

        return $html === '' ? static::escape($card->fallbackText()) : $html;
    }

    /**
     * Keyboard payload.
     *
     * @return array{reply_markup?: array{inline_keyboard: array<int, array<int, array<string, string>>>}}
     */
    protected function keyboard(): array
    {
        return $this->buttons === [] ? [] : ['reply_markup' => ['inline_keyboard' => $this->buttons]];
    }

    /**
     * Join the parts.
     *
     * @param array<int, string> $parts Text parts
     * @return string
     */
    protected function join(array $parts): string
    {
        /** @var array<int, string> $lines */
        $lines = collection($parts)->filter(fn(string $part): bool => $part !== '')->toList();

        return implode($this->separator(), $lines);
    }

    /**
     * Part separator.
     *
     * @return string
     */
    protected function separator(): string
    {
        return "\n\n";
    }

    /**
     * Heading HTML.
     *
     * @param string $title Card title
     * @return string
     */
    protected function heading(string $title): string
    {
        return '<b>' . static::escape($title) . '</b>';
    }

    /**
     * Caption HTML.
     *
     * @param string $subtitle Card subtitle
     * @return string
     */
    protected function caption(string $subtitle): string
    {
        return '<i>' . static::escape($subtitle) . '</i>';
    }

    /**
     * Render the text.
     *
     * @param \Crustum\AiInteraction\Card\Text $text Text element
     * @return string
     */
    public function renderText(Text $text): string
    {
        return static::format($text->text());
    }

    /**
     * Render the image.
     *
     * @param \Crustum\AiInteraction\Card\Image $image Image element
     * @return string
     */
    public function renderImage(Image $image): string
    {
        return static::escape($image->fallbackText());
    }

    /**
     * Render the divider.
     *
     * @param \Crustum\AiInteraction\Card\Divider $divider Divider element
     * @return string
     */
    public function renderDivider(Divider $divider): string
    {
        return '———';
    }

    /**
     * Render the link.
     *
     * @param \Crustum\AiInteraction\Card\Link $link Link element
     * @return string
     */
    public function renderLink(Link $link): string
    {
        return '<a href="' . static::escape($link->url()) . '">' . static::escape($link->label()) . '</a>';
    }

    /**
     * Render the fields.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Fields element
     * @return string
     */
    public function renderFields(Fields $fields): string
    {
        return $fields->children()->map(fn(Field $field): string => '<b>' . static::escape($field->label()) . "</b>\n" . static::format($field->value()))->implode("\n\n");
    }

    /**
     * Render the table.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Table element
     * @return string
     */
    public function renderTable(Table $table): string
    {
        return '<pre>' . static::escape($table->fallbackText()) . '</pre>';
    }

    /**
     * Render the section.
     *
     * @param \Crustum\AiInteraction\Card\Section $section Section element
     * @return string
     */
    public function renderSection(Section $section): string
    {
        /** @var array<int, string> $parts */
        $parts = $section->children()->map(fn(CardElement $child): string => $child->renderWith($this))->toList();

        return $this->join($parts);
    }

    /**
     * Render the actions.
     *
     * @param \Crustum\AiInteraction\Card\Actions $actions Actions element
     * @return string
     */
    public function renderActions(Actions $actions): string
    {
        $row = [];

        foreach ($actions->children() as $action) {
            $rows = $action->renderWith($this);

            if ($action instanceof Button || $action instanceof LinkButton) {
                $row[] = $rows[0][0];

                continue;
            }

            array_push($this->buttons, ...static::rows($row), ...$rows);

            $row = [];
        }

        array_push($this->buttons, ...static::rows($row));

        return '';
    }

    /**
     * Button rows.
     *
     * @param array<int, array<string, string>> $buttons Row buttons
     * @return array<int, array<int, array<string, string>>>
     */
    protected static function rows(array $buttons): array
    {
        /** @var array<int, array<int, array<string, string>>> $rows */
        $rows = collection($buttons)->chunk(static::BUTTONS_PER_ROW)->map(fn(array $row): array => array_values($row))->toList();

        return $rows;
    }

    /**
     * Render the button.
     *
     * @param \Crustum\AiInteraction\Card\Button $button Button element
     * @return array<int, array<int, array<string, string>>>
     */
    public function renderButton(Button $button): array
    {
        return [[[
            'text' => $button->label(),
            'callback_data' => static::callback($button->id(), $button->value()),
            ...match ($button->style()) {
                ButtonStyle::Primary => ['style' => 'success'],
                ButtonStyle::Danger => ['style' => 'danger'],
                ButtonStyle::Default => [],
            },
        ]]];
    }

    /**
     * Render the link button.
     *
     * @param \Crustum\AiInteraction\Card\LinkButton $button Link button element
     * @return array<int, array<int, array<string, string>>>
     */
    public function renderLinkButton(LinkButton $button): array
    {
        return [[['text' => $button->label(), 'url' => $button->url()]]];
    }

    /**
     * Render the select.
     *
     * @param \Crustum\AiInteraction\Card\Select $select Select element
     * @return array<int, array<int, array<string, string>>>
     */
    public function renderSelect(Select $select): array
    {
        /** @var array<int, array<int, array<string, string>>> $options */
        $options = $select->options()->map(fn(Option $option): array => [['text' => $option->label(), 'callback_data' => static::callback($select->id(), $option->value())]])->toList();

        return $options;
    }

    /**
     * Render the radio select.
     *
     * @param \Crustum\AiInteraction\Card\RadioSelect $select Radio select element
     * @return array<int, array<int, array<string, string>>>
     */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->renderSelect($select);
    }

    /**
     * Callback data.
     *
     * @param string $id Action id
     * @param ?string $value Action value
     * @return string
     */
    protected static function callback(string $id, ?string $value): string
    {
        if (str_contains($id, '|')) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Telegram card action [{0}] may not contain [|].', $id));
        }

        $callback = $id . ($value === null ? '' : '|' . $value);

        if (strlen($callback) > 64) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Telegram card action [{0}] exceeds the 64 byte callback data limit.', $id));
        }

        return $callback;
    }

    /**
     * Format the text.
     *
     * @param string $text Plain text
     * @return string
     */
    protected static function format(string $text): string
    {
        return PlaceholderTokens::protect(
            PlaceholderTokens::strip($text),
            [
                PlaceholderTokens::FENCE => fn(array $match): string => static::pre($match[3], $match[2]),
                '/`([^`\n]*)`/' => fn(array $match): string => '<code>' . static::escape($match[1]) . '</code>',
            ],
            fn(string $text): string => preg_replace(
                [PlaceholderTokens::BOLD, PlaceholderTokens::STRIKE, '/(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)/s'],
                ['<b>$1</b>', '<s>$1</s>', '<i>$1</i>'],
                static::escape($text),
            ) ?? static::escape($text),
        );
    }

    /**
     * Text length.
     *
     * @param string $html HTML text
     * @return int
     */
    protected static function length(string $html): int
    {
        return mb_strlen(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Code block.
     *
     * @param string $code Code contents
     * @param string $language Code language
     * @return string
     */
    protected static function pre(string $code, string $language): string
    {
        return '<pre><code' . ($language === '' ? '' : ' class="language-' . static::escape($language) . '"') . '>' . static::escape($code) . '</code></pre>';
    }

    /**
     * Escape the text.
     *
     * @param string $text Plain text
     * @return string
     */
    protected static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
