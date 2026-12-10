<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Teams\Format;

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
 * Teams Adaptive Card renderer.
 *
 * Cards arrive with their action values already prepared; the shared layer
 * never sees a callback registry. Callers holding platform-agnostic cards
 * pass a prepare callable when the card still needs one last pass before
 * it renders.
 *
 * @implements \Crustum\AiInteraction\Card\CardRenderer<array<int, array<string, mixed>>>
 * @implements \Crustum\AiInteraction\Card\ActionRenderer<array{input: array<string, mixed>|null, action: array<string, mixed>}>
 */
class AdaptiveCard implements ActionRenderer, CardRenderer
{
    /**
     * Adaptive Card content type.
     *
     * @var string
     */
    public const string CONTENT_TYPE = 'application/vnd.microsoft.card.adaptive';

    /**
     * Submit action key.
     *
     * @var string
     */
    public const string ACTION_KEY = 'converse_action';

    /**
     * Submit value key.
     *
     * @var string
     */
    public const string VALUE_KEY = 'converse_value';

    /**
     * Submit select key.
     *
     * @var string
     */
    public const string SELECT_KEY = 'converse_select';

    /**
     * Code block languages.
     *
     * @var array<string, string>
     */
    protected const array LANGUAGES = [
        'bash' => 'Bash',
        'sh' => 'Bash',
        'shell' => 'Bash',
        'c' => 'C',
        'cpp' => 'C++',
        'csharp' => 'C#',
        'cs' => 'C#',
        'css' => 'CSS',
        'go' => 'Go',
        'graphql' => 'GraphQL',
        'html' => 'HTML',
        'java' => 'Java',
        'javascript' => 'JavaScript',
        'js' => 'JavaScript',
        'json' => 'JSON',
        'perl' => 'Perl',
        'php' => 'PHP',
        'powershell' => 'PowerShell',
        'python' => 'Python',
        'py' => 'Python',
        'sql' => 'SQL',
        'typescript' => 'TypeScript',
        'ts' => 'TypeScript',
        'xml' => 'XML',
    ];

    /**
     * Create a new Adaptive Card renderer.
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

        $card->validate();

        if (array_key_exists('teams', $card->raw())) {
            return $card->raw()['teams'];
        }

        $body = [];

        if ($card->title() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->title(), 'size' => 'Large', 'weight' => 'Bolder', 'wrap' => true];
        }

        if ($card->subtitle() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->subtitle(), 'isSubtle' => true, 'spacing' => 'None', 'wrap' => true];
        }

        return [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type' => 'AdaptiveCard',
            'version' => '1.5',
            'body' => [...$body, ...new static()->elements($card->children())],
            'msteams' => ['width' => 'Full'],
        ];
    }

    /**
     * Render the card payload without a prepare pass.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card
     * @return array<string, mixed>
     */
    public static function renderCard(Card $card): array
    {
        return new static()->render($card);
    }

    /**
     * Render the text.
     *
     * @param \Crustum\AiInteraction\Card\Text $text Text element
     * @return array<int, array<string, mixed>>
     */
    public function renderText(Text $text): array
    {
        $elements = [];
        $content = PlaceholderTokens::strip($text->text());
        $offset = 0;

        preg_match_all(PlaceholderTokens::FENCE, $content, $fences, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($fences as $fence) {
            $elements[] = $this->textBlock(substr($content, $offset, $fence[0][1] - $offset));
            $elements[] = [
                'type' => 'CodeBlock',
                'codeSnippet' => $fence[3][0],
                'language' => static::LANGUAGES[strtolower($fence[2][0])] ?? 'PlainText',
            ];
            $offset = $fence[0][1] + strlen($fence[0][0]);
        }

        $elements[] = $this->textBlock(substr($content, $offset));

        return array_values(array_filter($elements));
    }

    /**
     * Text block for the text.
     *
     * @param string $text Block text
     * @return array<string, mixed>|null
     */
    protected function textBlock(string $text): ?array
    {
        $text = trim($text);

        return $text === '' ? null : ['type' => 'TextBlock', 'text' => $text, 'wrap' => true];
    }

    /**
     * Render the image.
     *
     * @param \Crustum\AiInteraction\Card\Image $image Image element
     * @return array<int, array<string, mixed>>
     */
    public function renderImage(Image $image): array
    {
        return [['type' => 'Image', 'url' => $image->url(), 'altText' => $image->alt() ?? 'Card image']];
    }

    /**
     * Render the divider.
     *
     * @param \Crustum\AiInteraction\Card\Divider $divider Divider element
     * @return array<int, array<string, mixed>>
     */
    public function renderDivider(Divider $divider): array
    {
        return [['type' => 'Container', 'separator' => true, 'spacing' => 'Medium', 'items' => []]];
    }

    /**
     * Render the link.
     *
     * @param \Crustum\AiInteraction\Card\Link $link Link element
     * @return array<int, array<string, mixed>>
     */
    public function renderLink(Link $link): array
    {
        return [['type' => 'TextBlock', 'text' => '[' . $link->label() . '](' . $link->url() . ')', 'wrap' => true]];
    }

    /**
     * Render the fields.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Fields element
     * @return array<int, array<string, mixed>>
     */
    public function renderFields(Fields $fields): array
    {
        return [[
            'type' => 'FactSet',
            'facts' => $fields->children()->map(fn(Field $field): array => ['title' => $field->label(), 'value' => $field->value()])->toList(),
        ]];
    }

    /**
     * Render the table.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Table element
     * @return array<int, array<string, mixed>>
     */
    public function renderTable(Table $table): array
    {
        $cell = fn(string $value): array => ['type' => 'TableCell', 'items' => [['type' => 'TextBlock', 'text' => $value, 'wrap' => true]]];

        return [
            ...($table->caption() === null ? [] : [['type' => 'TextBlock', 'text' => $table->caption(), 'weight' => 'Bolder', 'wrap' => true]]),
            [
                'type' => 'Table',
                'firstRowAsHeader' => true,
                'columns' => array_fill(0, count($table->headers()), ['width' => 1]),
                'rows' => $table->rows()->prependItem($table->headers())
                    ->map(fn(array $row): array => ['type' => 'TableRow', 'cells' => array_map($cell, $row)])
                    ->toList(),
            ],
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
        return [['type' => 'Container', 'items' => $this->elements($section->children())]];
    }

    /**
     * Render the actions.
     *
     * @param \Crustum\AiInteraction\Card\Actions $actions Actions element
     * @return array<int, array<string, mixed>>
     */
    public function renderActions(Actions $actions): array
    {
        /** @var \Cake\Collection\CollectionInterface<int, array{input: array<string, mixed>|null, action: array<string, mixed>}> $rendered */
        $rendered = $actions->children()->map(fn(ActionElement $action): array => $action->renderWith($this));

        return [
            ...$rendered->map(fn(array $item): mixed => $item['input'])->filter()->toList(),
            ['type' => 'ActionSet', 'actions' => $rendered->map(fn(array $item): mixed => $item['action'])->toList()],
        ];
    }

    /**
     * Render the button.
     *
     * @param \Crustum\AiInteraction\Card\Button $button Button element
     * @return array{input: null, action: array<string, mixed>}
     */
    public function renderButton(Button $button): array
    {
        return ['input' => null, 'action' => [
            'type' => 'Action.Submit',
            'title' => $button->label(),
            'data' => [static::ACTION_KEY => $button->id(), static::VALUE_KEY => $button->value()],
            ...match ($button->style()) {
                ButtonStyle::Primary => ['style' => 'positive'],
                ButtonStyle::Danger => ['style' => 'destructive'],
                ButtonStyle::Default => [],
            },
        ]];
    }

    /**
     * Render the link button.
     *
     * @param \Crustum\AiInteraction\Card\LinkButton $button Link button element
     * @return array{input: null, action: array<string, mixed>}
     */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['input' => null, 'action' => ['type' => 'Action.OpenUrl', 'title' => $button->label(), 'url' => $button->url()]];
    }

    /**
     * Render the select.
     *
     * @param \Crustum\AiInteraction\Card\Select $select Select element
     * @return array{input: array<string, mixed>, action: array<string, mixed>}
     */
    public function renderSelect(Select $select): array
    {
        return [
            'input' => [
                'type' => 'Input.ChoiceSet',
                'id' => $select->id(),
                'style' => $select instanceof RadioSelect ? 'expanded' : 'compact',
                'choices' => $select->options()->map(fn(Option $option): array => ['title' => $option->label(), 'value' => $option->value()])->toList(),
                ...($select->label() === null ? [] : ['label' => $select->label()]),
                ...($select->placeholder() === null ? [] : ['placeholder' => $select->placeholder()]),
            ],
            'action' => [
                'type' => 'Action.Submit',
                'title' => __d('crustum/ai_interaction', 'Submit'),
                'data' => [static::ACTION_KEY => $select->id(), static::SELECT_KEY => $select->id()],
            ],
        ];
    }

    /**
     * Render the radio select.
     *
     * @param \Crustum\AiInteraction\Card\RadioSelect $select Radio select element
     * @return array{input: array<string, mixed>, action: array<string, mixed>}
     */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->renderSelect($select);
    }

    /**
     * Render the elements.
     *
     * @param \Cake\Collection\CollectionInterface<int, \Crustum\AiInteraction\Card\CardElement> $elements Card elements
     * @return array<int, array<string, mixed>>
     */
    protected function elements(CollectionInterface $elements): array
    {
        /** @var array<int, array<string, mixed>> $rendered */
        $rendered = $elements->unfold(fn(CardElement $element): array => $element->renderWith($this))->toList();

        return $rendered;
    }
}
