<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat\Format;

use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\CardElement;
use Crustum\AiInteraction\Card\Divider;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Image;
use Crustum\AiInteraction\Card\Link;
use Crustum\AiInteraction\Card\LinkButton;
use Crustum\AiInteraction\Card\Section;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;

/**
 * Portable cards as Rocket.Chat text plus legacy attachments.
 *
 * Rocket.Chat does not render tables, so a table would arrive as raw pipes.
 * Each table becomes one attachment carrying the same aligned code block
 * the markdown renderer uses, and each field group becomes one attachment
 * with title/value fields. Everything else folds into the message text via
 * each element's plain-text fallback, so no card content is lost when the
 * client cannot render widgets.
 */
class Cards
{
    /**
     * Render a card to Rocket.Chat text, attachments and UIKit blocks.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Portable card.
     * @return array{text: string, attachments: list<array<string, mixed>>, blocks: list<array<string, mixed>>} Text, legacy attachments and UIKit blocks.
     */
    public static function render(Card $card): array
    {
        $card->validate();

        $lines = [];

        if ($card->title() !== null && $card->title() !== '') {
            $lines[] = '*' . $card->title() . '*';
        }

        if ($card->subtitle() !== null && $card->subtitle() !== '') {
            $lines[] = $card->subtitle();
        }

        $attachments = [];
        $blocks = self::renderBlocks($card);

        foreach ($card->children()->toList() as $child) {
            if ($child instanceof Table) {
                $child->validate();
                $attachments[] = self::renderTable($child);
                $lines[] = $child->fallbackText();

                continue;
            }

            if ($child instanceof Fields) {
                $child->validate();
                $attachments[] = self::renderFields($child);
                $lines[] = $child->fallbackText();

                continue;
            }

            if ($child instanceof Actions) {
                $child->validate();
                $lines[] = self::renderActionsText($child);

                continue;
            }

            $fallback = $child->fallbackText();

            if ($fallback !== '') {
                $lines[] = $fallback;
            }
        }

        if ($lines === []) {
            $lines[] = $card->fallbackText();
        }

        $text = implode("\n\n", array_values(array_filter($lines, static fn(string $line): bool => $line !== '')));

        return ['text' => $text, 'attachments' => $attachments, 'blocks' => $blocks];
    }

    /**
     * Render a card to native UIKit blocks.
     *
     * Static content maps to `section`/`fields`/`image`/`divider`/`context`.
     * Tables have no native block: they reuse the fenced code-block fallback
     * inside a `section`. Interactive controls (`Actions`) render as a
     * numbered text section, because block button clicks require an
     * Apps-engine handler a plain bot does not have. Reply with the
     * number to run that action; other transports keep native buttons.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Portable card.
     * @return list<array<string, mixed>> UIKit blocks.
     */
    public static function renderBlocks(Card $card): array
    {
        $card->validate();

        $blocks = [];

        if ($card->title() !== null && $card->title() !== '') {
            $blocks[] = self::section('*' . $card->title() . '*');
        }

        if ($card->subtitle() !== null && $card->subtitle() !== '') {
            $blocks[] = [
                'type' => 'context',
                'elements' => [['type' => 'plain_text', 'text' => $card->subtitle()]],
            ];
        }

        foreach ($card->children()->toList() as $child) {
            array_push($blocks, ...self::elementBlocks($child));
        }

        return $blocks;
    }

    /**
     * UIKit blocks for one card element.
     *
     * @param \Crustum\AiInteraction\Card\CardElement $child Card element.
     * @return list<array<string, mixed>> UIKit blocks.
     */
    private static function elementBlocks(CardElement $child): array
    {
        if ($child instanceof Section) {
            $blocks = [];

            foreach ($child->children()->toList() as $nested) {
                array_push($blocks, ...self::elementBlocks($nested));
            }

            return $blocks;
        }

        if ($child instanceof Text) {
            $html = new Markdown()->convert($child->text());

            return $html === '' ? [] : [self::section($html)];
        }

        if ($child instanceof Fields) {
            $child->validate();
            $fields = [];

            foreach ($child->children()->toList() as $field) {
                /** @var \Crustum\AiInteraction\Card\Field $field */
                $fields[] = ['type' => 'mrkdwn', 'text' => '*' . $field->label() . "*\n" . $field->value()];
            }

            return $fields === [] ? [] : [['type' => 'section', 'fields' => $fields]];
        }

        if ($child instanceof Image) {
            return [[
                'type' => 'image',
                'imageUrl' => $child->url(),
                'altText' => $child->alt() ?? $child->fallbackText(),
            ]];
        }

        if ($child instanceof Divider) {
            return [['type' => 'divider']];
        }

        if ($child instanceof Table) {
            $child->validate();
            $rows = [];

            foreach ($child->rows()->toList() as $row) {
                $rows[] = array_values($row);
            }

            return [self::section('```' . "\n" . Markdown::tableToCodeBlock($child->headers(), $rows) . "\n" . '```')];
        }

        if ($child instanceof Link) {
            return [self::section('[' . $child->label() . '](' . $child->url() . ')')];
        }

        if ($child instanceof Actions) {
            $child->validate();

            return [self::section(self::renderActionsText($child))];
        }

        return [];
    }

    /**
     * Section block with mrkdwn text.
     *
     * @param string $text Block text.
     * @return array<string, mixed> Section block.
     */
    private static function section(string $text): array
    {
        return ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]];
    }

    /**
     * Render action buttons as a numbered reply list.
     *
     * Other transports keep native buttons; Rocket.Chat has no
     * Apps-engine callback for a plain bot, so the user replies
     * with the number instead of clicking.
     *
     * @param \Crustum\AiInteraction\Card\Actions $actions Action group.
     * @return string Numbered list with a reply hint.
     */
    public static function renderActionsText(Actions $actions): string
    {
        $actions->validate();

        $lines = [__d('crustum/ai_interaction', 'Reply with a number:')];

        foreach ($actions->children()->toList() as $index => $control) {
            if ($control instanceof Button) {
                $lines[] = ($index + 1) . '. ' . $control->label();
            } elseif ($control instanceof LinkButton) {
                $lines[] = ($index + 1) . '. ' . $control->label() . ': ' . $control->url();
            } else {
                $lines[] = ($index + 1) . '. ' . $control->fallbackText();
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Render a table to one legacy attachment.
     *
     * The attachment text carries the aligned code block fallback so the
     * table reads the same everywhere, and the title carries the caption.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Portable table.
     * @return array<string, mixed> Legacy attachment.
     */
    public static function renderTable(Table $table): array
    {
        $table->validate();

        $rows = [];

        foreach ($table->rows()->toList() as $row) {
            $rows[] = array_values($row);
        }

        return [
            'title' => $table->caption() ?? 'Table',
            'text' => Markdown::tableToCodeBlock($table->headers(), $rows),
        ];
    }

    /**
     * Render a field group to one legacy attachment.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Portable field group.
     * @return array<string, mixed> Legacy attachment with title/value fields.
     */
    public static function renderFields(Fields $fields): array
    {
        $fields->validate();

        $rendered = [];

        foreach ($fields->children()->toList() as $field) {
            /** @var \Crustum\AiInteraction\Card\Field $field */
            $rendered[] = [
                'title' => $field->label(),
                'value' => $field->value(),
                'short' => true,
            ];
        }

        return [
            'text' => $fields->fallbackText(),
            'fields' => $rendered,
        ];
    }

    /**
     * Field fallback without an attachment envelope.
     *
     * @param \Crustum\AiInteraction\Card\Field $field Portable field.
     * @return string Label and value on one line.
     */
    public static function renderField(Field $field): string
    {
        return $field->fallbackText();
    }
}
