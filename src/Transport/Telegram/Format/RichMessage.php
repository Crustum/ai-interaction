<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram\Format;

use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Divider;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Image;
use Crustum\AiInteraction\Card\InvalidCardException;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;

/**
 * Telegram rich message renderer.
 *
 * Ported from AiDialog Telegram RichMessageRenderer: the same card model
 * rendered as `rich_message.html` for clients that support it, falling back
 * to {@see \Crustum\AiInteraction\Transport\Telegram\Format\Keyboard} when
 * Telegram reports the method as unsupported.
 */
class RichMessage extends Keyboard
{
    /**
     * Maximum text length.
     *
     * @var int
     */
    protected const int MAX_LENGTH = 32768;

    /**
     * Maximum block count.
     *
     * @var int
     */
    protected const int MAX_BLOCKS = 500;

    /**
     * Message payload.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return array<string, mixed>
     */
    protected function payload(Card $card): array
    {
        $html = $this->html($card);

        if (static::length($html) > static::MAX_LENGTH) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Telegram card text exceeds the {0} character limit.', static::MAX_LENGTH));
        }

        if (preg_match_all('/<(?:p|pre|h1|footer|hr|figure|table)\b/', $html) > static::MAX_BLOCKS) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Telegram card exceeds the {0} block limit.', static::MAX_BLOCKS));
        }

        return ['rich_message' => ['html' => $html], ...$this->keyboard()];
    }

    /**
     * Part separator.
     *
     * @return string
     */
    protected function separator(): string
    {
        return '';
    }

    /**
     * Heading HTML.
     *
     * @param string $title Card title
     * @return string
     */
    protected function heading(string $title): string
    {
        return '<h1>' . static::escape($title) . '</h1>';
    }

    /**
     * Caption HTML.
     *
     * @param string $subtitle Card subtitle
     * @return string
     */
    protected function caption(string $subtitle): string
    {
        return '<footer>' . static::escape($subtitle) . '</footer>';
    }

    /**
     * Render the text.
     *
     * @param \Crustum\AiInteraction\Card\Text $text Text element
     * @return string
     */
    public function renderText(Text $text): string
    {
        $html = '<p>' . static::format($text->text()) . '</p>';

        return str_replace('<p></p>', '', preg_replace('/[\r\n]*(<pre>.*?<\/pre>)[\r\n]*/s', '</p>$1<p>', $html) ?? $html);
    }

    /**
     * Render the image.
     *
     * @param \Crustum\AiInteraction\Card\Image $image Image element
     * @return string
     */
    public function renderImage(Image $image): string
    {
        return '<figure><img src="' . static::escape($image->url()) . '"/>' . ($image->alt() === null ? '' : '<figcaption>' . static::escape($image->alt()) . '</figcaption>') . '</figure>';
    }

    /**
     * Render the divider.
     *
     * @param \Crustum\AiInteraction\Card\Divider $divider Divider element
     * @return string
     */
    public function renderDivider(Divider $divider): string
    {
        return '<hr/>';
    }

    /**
     * Render the fields.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Fields element
     * @return string
     */
    public function renderFields(Fields $fields): string
    {
        /** @var \Cake\Collection\CollectionInterface<int, string> $cells */
        $cells = $fields->children()->map(fn(Field $field): string => '<tr><th>' . static::escape($field->label()) . '</th><td>' . static::format($field->value()) . '</td></tr>');

        return '<table bordered>' . $cells->implode('') . '</table>';
    }

    /**
     * Render the table.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Table element
     * @return string
     */
    public function renderTable(Table $table): string
    {
        $header = '<tr>' . collection($table->headers())->map(fn(string $cell): string => '<th>' . static::escape($cell) . '</th>')->implode('') . '</tr>';

        /** @var \Cake\Collection\CollectionInterface<int, string> $rows */
        $rows = $table->rows()
            ->map(fn(array $row): string => '<tr>' . collection($row)->map(fn(string $cell): string => '<td>' . static::escape($cell) . '</td>')->implode('') . '</tr>');

        return '<table bordered>' . $header . $rows->implode('') . '</table>';
    }
}
