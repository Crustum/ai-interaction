<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack\Format;

use Cake\Collection\CollectionInterface;
use Crustum\AiInteraction\Card\ActionElement;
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
 * Slack Block Kit renderer.
 *
 * Cards arrive with their action values already prepared; the shared layer
 * never sees a callback registry. Callers holding platform-agnostic cards
 * pass a prepare callable when the card still needs one last pass before
 * it renders.
 *
 * @implements \Crustum\AiInteraction\Card\CardRenderer<array<int, array<string, mixed>>>
 * @implements \Crustum\AiInteraction\Card\ActionRenderer<array<string, mixed>>
 */
class BlockKit implements ActionRenderer, CardRenderer
{
    /**
     * Fields per section.
     *
     * @var int
     */
    protected const int FIELDS_PER_SECTION = 10;

    /**
     * Maximum blocks.
     *
     * @var int
     */
    protected const int MAX_BLOCKS = 50;

    /**
     * Maximum field length.
     *
     * @var int
     */
    protected const int MAX_FIELD_LENGTH = 2000;

    /**
     * Maximum text length.
     *
     * @var int
     */
    protected const int MAX_TEXT_LENGTH = 3000;

    /**
     * Maximum table length.
     *
     * @var int
     */
    protected const int MAX_TABLE_LENGTH = 10000;

    /**
     * Link action id prefix.
     *
     * Actions carrying this prefix open a URL instead of answering, so
     * inbound handling skips them.
     *
     * @var string
     */
    public const string LINK_ACTION_PREFIX = 'link_';

    /**
     * Mention pattern.
     *
     * @var string
     */
    protected const string MENTION = '/<[@#][A-Z0-9]+(?:\|[^<>|]*)?>/';

    /**
     * Email pattern.
     *
     * @var string
     */
    protected const string EMAIL = '/(?<![\w.+\-\/:@])[\w.+-]+@[\w-]+(?:\.[\w-]+)+(?<![-_])(?![\w-])/';

    /**
     * Create a new Block Kit renderer.
     *
     * @param callable(\Crustum\AiInteraction\Card\Card): \Crustum\AiInteraction\Card\Card|null $prepare Card prepare pass, if any
     */
    public function __construct(private readonly mixed $prepare = null)
    {
    }

    /**
     * Render the card payload.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return array<string, mixed>
     */
    public function render(Card $card): array
    {
        if (is_callable($this->prepare)) {
            $card = ($this->prepare)($card);
        }

        $fallback = static::escape($card->fallbackText());

        if (array_key_exists('slack', $card->raw())) {
            return $card->raw()['slack'] + ['text' => $fallback];
        }

        if (mb_strlen($card->title() ?? '') > 150 || mb_strlen(static::mrkdwn($card->subtitle() ?? '')) > 3000 || mb_strlen($fallback) > 4000) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Slack card content exceeds a Block Kit limit.'));
        }

        $blocks = [];

        if ($card->title() !== null) {
            $blocks[] = preg_match(static::MENTION, $card->title()) === 1
                ? ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*' . static::mrkdwn($card->title()) . '*']]
                : ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $card->title(), 'emoji' => true]];
        }

        if ($card->subtitle() !== null) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => static::mrkdwn($card->subtitle())]]];
        }

        $blocks = [...$blocks, ...$this->blocks($card->children())];

        if (count($blocks) > static::MAX_BLOCKS) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Slack card exceeds the {0} block limit.', static::MAX_BLOCKS));
        }

        if ($blocks === [] && $card->fallbackText() === '') {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'A Slack card must contain visible content or actions.'));
        }

        return ['blocks' => $blocks, 'text' => $fallback];
    }

    /**
     * Render the text.
     *
     * @param \Crustum\AiInteraction\Card\Text $text Text element
     * @return array<int, array<string, mixed>>
     */
    public function renderText(Text $text): array
    {
        /** @var array<int, array<string, mixed>> $blocks */
        $blocks = collection(static::sections(static::mrkdwn($text->text(), $text->isRaw())))
            ->map(fn(string $section): array => ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $section]])
            ->toList();

        return $blocks;
    }

    /**
     * Split the text into sections.
     *
     * @param string $mrkdwn Markdown text
     * @return array<int, string>
     */
    protected static function sections(string $mrkdwn): array
    {
        $sections = [];
        $section = null;
        $fenced = false;

        foreach (explode("\n", $mrkdwn) as $line) {
            $reopen = $fenced ? "```\n" : '';
            $closeBefore = $fenced ? "\n```" : '';

            if (substr_count($line, '```') % 2 === 1) {
                $fenced = !$fenced;
            }

            $closeAfter = $fenced ? "\n```" : '';
            $candidate = $section === null ? $line : $section . "\n" . $line;

            if ($section !== null && mb_strlen($candidate . $closeAfter) > static::MAX_TEXT_LENGTH) {
                $sections[] = $section . $closeBefore;
                $candidate = $reopen . $line;
            }

            if (mb_strlen($candidate . $closeAfter) > static::MAX_TEXT_LENGTH) {
                throw new InvalidCardException(__d('crustum/ai_interaction', 'Slack card text exceeds the {0} character limit.', static::MAX_TEXT_LENGTH));
            }

            $section = $candidate;
        }

        return [...$sections, $section];
    }

    /**
     * Render the image.
     *
     * @param \Crustum\AiInteraction\Card\Image $image Image element
     * @return array<int, array<string, mixed>>
     */
    public function renderImage(Image $image): array
    {
        return [['type' => 'image', 'image_url' => $image->url(), 'alt_text' => $image->alt() ?? __d('crustum/ai_interaction', 'Card image')]];
    }

    /**
     * Render the divider.
     *
     * @param \Crustum\AiInteraction\Card\Divider $divider Divider element
     * @return array<int, array<string, mixed>>
     */
    public function renderDivider(Divider $divider): array
    {
        return [['type' => 'divider']];
    }

    /**
     * Render the link.
     *
     * @param \Crustum\AiInteraction\Card\Link $link Link element
     * @return array<int, array<string, mixed>>
     */
    public function renderLink(Link $link): array
    {
        return [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => static::link($link->url(), static::mrkdwn($link->label()))]]];
    }

    /**
     * Render the fields.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Fields element
     * @return array<int, array<string, mixed>>
     */
    public function renderFields(Fields $fields): array
    {
        /** @var array<int, array<string, mixed>> $blocks */
        $blocks = $fields->children()
            ->chunk(static::FIELDS_PER_SECTION)
            ->map(fn(array $chunk): array => [
                'type' => 'section',
                'fields' => collection($chunk)->map(fn(Field $field): array => ['type' => 'mrkdwn', 'text' => static::field($field)])->toList(),
            ])
            ->toList();

        return $blocks;
    }

    /**
     * Render the field.
     *
     * @param \Crustum\AiInteraction\Card\Field $field Field element
     * @return string
     */
    protected static function field(Field $field): string
    {
        $text = '*' . static::mrkdwn($field->label()) . "*\n" . static::mrkdwn($field->value());

        if (mb_strlen($text) > static::MAX_FIELD_LENGTH) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Slack card field exceeds the {0} character limit.', static::MAX_FIELD_LENGTH));
        }

        return $text;
    }

    /**
     * Render the table.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Table element
     * @return array<int, array<string, mixed>>
     */
    public function renderTable(Table $table): array
    {
        $cells = $table->rows()->prependItem($table->headers());

        /** @var list<int> $lengths */
        $lengths = $cells->unfold()->map(fn(string $value): int => mb_strlen($value))->toList();
        $length = array_sum($lengths);

        if ($length > static::MAX_TABLE_LENGTH) {
            throw new InvalidCardException(__d('crustum/ai_interaction', 'Slack card table exceeds the {0} character limit.', static::MAX_TABLE_LENGTH));
        }

        /** @var array<int, array<int, array<string, string>>> $rows */
        $rows = $cells->map(fn(array $row): array => collection($row)->map(fn(string $value): array => ['type' => 'raw_text', 'text' => $value])->toList())->toList();

        return [
            ...($table->caption() === null ? [] : [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*' . static::mrkdwn($table->caption()) . '*']]]),
            ['type' => 'table', 'rows' => $rows],
        ];
    }

    /**
     * Render the section.
     *
     * @param \Crustum\AiInteraction\Card\Section $section Section element
     * @return array<int, array<string, mixed>>
     */
    public function renderSection(Section $section): array
    {
        return $this->blocks($section->children());
    }

    /**
     * Render the actions.
     *
     * @param \Crustum\AiInteraction\Card\Actions $actions Actions element
     * @return array<int, array<string, mixed>>
     */
    public function renderActions(Actions $actions): array
    {
        /** @var array<int, array<string, mixed>> $elements */
        $elements = $actions->children()->map(fn(ActionElement $action): array => $action->renderWith($this))->toList();

        return [['type' => 'actions', 'elements' => $elements]];
    }

    /**
     * Render the button.
     *
     * @param \Crustum\AiInteraction\Card\Button $button Button element
     * @return array<string, mixed>
     */
    public function renderButton(Button $button): array
    {
        return [
            'type' => 'button',
            'action_id' => $button->id(),
            'text' => ['type' => 'plain_text', 'text' => $button->label(), 'emoji' => true],
            ...($button->value() === null ? [] : ['value' => $button->value()]),
            ...($button->style() === ButtonStyle::Default ? [] : ['style' => $button->style()->value]),
        ];
    }

    /**
     * Render the link button.
     *
     * @param \Crustum\AiInteraction\Card\LinkButton $button Link button element
     * @return array<string, mixed>
     */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['type' => 'button', 'action_id' => static::LINK_ACTION_PREFIX . substr(hash('sha256', $button->url()), 0, 24), 'text' => ['type' => 'plain_text', 'text' => $button->label(), 'emoji' => true], 'url' => $button->url()];
    }

    /**
     * Render the select.
     *
     * @param \Crustum\AiInteraction\Card\Select $select Select element
     * @return array<string, mixed>
     */
    public function renderSelect(Select $select): array
    {
        return [
            'type' => 'static_select',
            'action_id' => $select->id(),
            ...($select->placeholder() === null ? [] : ['placeholder' => ['type' => 'plain_text', 'text' => $select->placeholder(), 'emoji' => true]]),
            'options' => $this->options($select),
        ];
    }

    /**
     * Render the radio select.
     *
     * @param \Crustum\AiInteraction\Card\RadioSelect $select Radio select element
     * @return array<string, mixed>
     */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return ['type' => 'radio_buttons', 'action_id' => $select->id(), 'options' => $this->options($select)];
    }

    /**
     * Select options.
     *
     * @param \Crustum\AiInteraction\Card\Select $select Select element
     * @return array<int, array<string, mixed>>
     */
    protected function options(Select $select): array
    {
        /** @var array<int, array<string, mixed>> $options */
        $options = $select->options()->map(fn(Option $option): array => [
            'text' => ['type' => 'plain_text', 'text' => $option->label(), 'emoji' => true],
            'value' => $option->value(),
            ...($option->description() === null ? [] : ['description' => ['type' => 'plain_text', 'text' => $option->description(), 'emoji' => true]]),
        ])->toList();

        return $options;
    }

    /**
     * Render the elements.
     *
     * @param \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\CardElement> $elements Card elements
     * @return array<int, array<string, mixed>>
     */
    protected function blocks(CollectionInterface $elements): array
    {
        /** @var array<int, array<string, mixed>> $blocks */
        $blocks = $elements->unfold(fn(CardElement $element): array => $element->renderWith($this))->toList();

        return $blocks;
    }

    /**
     * Slack link.
     *
     * @param string $url Link URL
     * @param string $label Link label
     * @return string
     */
    protected static function link(string $url, string $label): string
    {
        return '<' . strtr($url, ['<' => '%3C', '>' => '%3E', '|' => '%7C']) . '|' . strtr($label, ['<' => '&lt;', '>' => '&gt;']) . '>';
    }

    /**
     * Escape the text.
     *
     * @param string $text Plain text
     * @return string
     */
    public static function escape(string $text): string
    {
        return PlaceholderTokens::protect(
            PlaceholderTokens::strip($text),
            [static::MENTION => fn(array $match): string => $match[0]],
            fn(string $text): string => strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']),
        );
    }

    /**
     * Slack markdown.
     *
     * Labels bare email addresses as mailto links, so Slack does not show
     * the mailto link it would otherwise attach to the address.
     *
     * @param string $markdown Markdown source
     * @return string
     */
    public static function markdown(string $markdown): string
    {
        $verbatim = fn(array $match): string => $match[0];

        return PlaceholderTokens::protect(
            PlaceholderTokens::strip($markdown),
            [
                '/```.*?(?:```|$)/s' => $verbatim,
                '/`[^`\n]*`/' => $verbatim,
                '/\[[^\]]*\]\([^)]*\)/' => $verbatim,
                '/<(?:mailto:)?([^<>|\s:\/@]+@[^<>|\s:\/@]+)>/' => fn(array $match): string => static::emailLink($match[1]),
                '/<[^<>]*>/' => $verbatim,
            ],
            fn(string $text): string => preg_replace_callback(static::EMAIL, fn(array $match): string => static::emailLink($match[0]), $text) ?? $text,
        );
    }

    /**
     * Email link.
     *
     * @param string $email Email address
     * @return string
     */
    protected static function emailLink(string $email): string
    {
        return "[{$email}](mailto:{$email})";
    }

    /**
     * Slack mrkdwn.
     *
     * @param string $text Plain text
     * @param bool $raw Whether the text is raw
     * @return string
     */
    protected static function mrkdwn(string $text, bool $raw = false): string
    {
        $verbatim = fn(array $match): string => $match[0];

        return PlaceholderTokens::protect(
            PlaceholderTokens::strip($raw ? $text : static::escape($text)),
            [
                PlaceholderTokens::FENCE => fn(array $match): string => "```\n" . preg_replace('/`(?=`)/', "`\u{200B}", $match[3]) . "\n```",
                '/```.*?(?:```|$)/s' => $verbatim,
                '/`[^`\n]*`/' => $verbatim,
            ],
            fn(string $text): string => preg_replace([PlaceholderTokens::BOLD, PlaceholderTokens::STRIKE], ['*$1*', '~$1~'], $text) ?? $text,
        );
    }
}
