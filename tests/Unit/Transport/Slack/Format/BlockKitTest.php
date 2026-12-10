<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Slack\Format;

use Crustum\AiInteraction\Card\ActionElement;
use Crustum\AiInteraction\Card\ActionRenderer;
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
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
use Crustum\AiInteraction\Card\RadioSelect;
use Crustum\AiInteraction\Card\Section;
use Crustum\AiInteraction\Card\Select;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\Slack\Format\BlockKit;
use PHPUnit\Framework\TestCase;

/**
 * Block Kit renderer coverage.
 *
 * Ported from the AiDialog Block Kit renderer tests; the renderer takes a
 * prepare callable instead of the dialog callback registry.
 */
final class BlockKitTest extends TestCase
{
    private BlockKit $blocks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blocks = new BlockKit();
    }

    public function testRendersOrderedPortableElementsAsSlackBlocks(): void
    {
        $card = Card::new('Order #1234')
            ->withSubtitle('Awaiting review')
            ->withChildren(
                Text::new('Please review this order.'),
                Fields::new(Field::new('Customer', 'Jane'), Field::new('Total', '$120')),
                Divider::new(),
                Actions::new(Button::new('approve')->withLabel('Approve')->primary()),
            )
            ->withFallback('Order #1234 requires review');

        $payload = $this->blocks->render($card);

        self::assertSame(['header', 'context', 'section', 'section', 'divider', 'actions'], array_column($payload['blocks'], 'type'));
        self::assertSame('Please review this order.', $payload['blocks'][2]['text']['text']);
        self::assertSame("*Customer*\nJane", $payload['blocks'][3]['fields'][0]['text']);
        self::assertSame('approve', $payload['blocks'][5]['elements'][0]['action_id']);
        self::assertSame('Order #1234 requires review', $payload['text']);
    }

    public function testRendersSelectsAndRadioSelectsNatively(): void
    {
        $card = Card::new('Update')->withChildren(Actions::new(
            Select::new('priority')->withLabel('Priority')->withPlaceholder('Choose priority')->option('High', 'high')->option('Low', 'low'),
            RadioSelect::new('status')->option('Open', 'open')->option('Done', 'done'),
        ));
        $actions = $this->blocks->render($card)['blocks'][1]['elements'];

        self::assertSame('static_select', $actions[0]['type']);
        self::assertSame('priority', $actions[0]['action_id']);
        self::assertSame('high', $actions[0]['options'][0]['value']);
        self::assertSame('radio_buttons', $actions[1]['type']);
    }

    public function testRendersTablesAsANativeTablePrecededByTheCaption(): void
    {
        $card = Card::new('Payments')->withChildren(Table::new()
            ->withHeaders(['Name', 'Status', 'Amount'])
            ->row(['Alice', 'Paid', '$100'])
            ->row(['Bob', 'Pending', '$75'])
            ->withCaption('Invoices'));

        $blocks = $this->blocks->render($card)['blocks'];

        self::assertSame(['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Invoices*']], $blocks[1]);
        self::assertSame('table', $blocks[2]['type']);
        self::assertArrayNotHasKey('title', $blocks[2]);
        self::assertArrayNotHasKey('page_size', $blocks[2]);
        self::assertSame(['type' => 'raw_text', 'text' => 'Name'], $blocks[2]['rows'][0][0]);
        self::assertSame(['type' => 'raw_text', 'text' => 'Alice'], $blocks[2]['rows'][1][0]);
    }

    public function testRendersATableWithoutRowsAsANativeTableOfHeadersAlone(): void
    {
        $card = Card::new('Payments')->withChildren(Table::new()->withHeaders(['Name', 'Status']));

        $block = $this->blocks->render($card)['blocks'][1];

        self::assertSame('table', $block['type']);
        self::assertArrayNotHasKey('title', $block);
        self::assertArrayNotHasKey('page_size', $block);
        self::assertCount(1, $block['rows']);
    }

    public function testPreservesNestedSectionOrderingAndLinks(): void
    {
        $card = Card::new('Invoice')->withChildren(Section::new(
            Text::new('Invoice is ready.'),
            Link::new('View invoice', 'https://example.com/invoices/123'),
            Actions::new(LinkButton::new('Open invoice', 'https://example.com/invoices/123')),
        ));

        self::assertSame('<https://example.com/invoices/123|View invoice>', $this->blocks->render($card)['blocks'][2]['text']['text']);
    }

    public function testKeepsAButtonValueThatCollidesWithTheDefaultStyleName(): void
    {
        $elements = $this->blocks->render(Card::new()->withChildren(Actions::new(
            Button::new('go')->withValue('default'),
            Button::new('stop')->withValue('yes')->danger(),
        )))['blocks'][0]['elements'];

        self::assertArrayNotHasKey('style', $elements[0]);
        self::assertSame('default', $elements[0]['value']);
        self::assertSame('yes', $elements[1]['value']);
        self::assertSame('danger', $elements[1]['style']);
    }

    public function testLetsRawPayloadsBypassTheRenderer(): void
    {
        self::assertSame(
            ['blocks' => [], 'text' => 'Portable'],
            $this->blocks->render(Card::new('Portable')->withRaw('slack', ['blocks' => []])),
        );
    }

    public function testRendersImagesAndInlineCode(): void
    {
        $card = Card::new()->withChildren(
            Image::new('https://example.com/photo.jpg', 'A photo'),
            Text::new('Run `composer test` first.'),
        );

        $blocks = $this->blocks->render($card)['blocks'];

        self::assertSame(['type' => 'image', 'image_url' => 'https://example.com/photo.jpg', 'alt_text' => 'A photo'], $blocks[0]);
        self::assertSame('Run `composer test` first.', $blocks[1]['text']['text']);
    }

    public function testRejectsACardThatExceedsABlockKitLimit(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds a Block Kit limit');

        $this->blocks->render(Card::new(str_repeat('a', 151)));
    }

    public function testRejectsCardTextBeyondTheSlackSectionLimit(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 3000 character limit');

        $this->blocks->render(Card::new()->withFallback('Long')->withChildren(Text::new(str_repeat('a', 3001))));
    }

    public function testRejectsAFieldBeyondTheSlackFieldLimit(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 2000 character limit');

        $this->blocks->render(Card::new('Approval')->withChildren(Fields::new(Field::new('body', str_repeat('a', 2000)))));
    }

    public function testSplitsLongCardTextOverSeveralSectionsAndReopensAnInterruptedFence(): void
    {
        $lines = implode("\n", array_fill(0, 200, str_repeat('a', 29)));

        $blocks = array_slice($this->blocks->render(Card::new('Approval required')->withChildren(Text::new("**payload**\n```json\n{$lines}\n```")))['blocks'], 1);

        self::assertCount(3, $blocks);

        foreach (array_map(fn(array $block): int => mb_strlen($block['text']['text']), $blocks) as $length) {
            self::assertLessThanOrEqual(3000, $length);
        }

        self::assertStringStartsWith("*payload*\n```\n", $blocks[0]['text']['text']);
        self::assertStringEndsWith("\n```", $blocks[0]['text']['text']);
        self::assertStringStartsWith("```\n", $blocks[1]['text']['text']);
        self::assertStringEndsWith("\n```", $blocks[1]['text']['text']);
        self::assertStringStartsWith("```\n", $blocks[2]['text']['text']);
        self::assertStringEndsWith("\n```", $blocks[2]['text']['text']);
        self::assertSame(200, substr_count(implode("\n", array_column(array_column($blocks, 'text'), 'text')), str_repeat('a', 29)));
    }

    public function testKeepsEverySectionWithinTheSlackLimitOnceASplitFenceIsClosed(): void
    {
        $blocks = array_slice($this->blocks->render(Card::new('Approval required')->withChildren(Text::new("```\n" . str_repeat('a', 2992) . "\nx\n```")))['blocks'], 1);

        self::assertSame([3000, 9], array_map(fn(array $block): int => mb_strlen($block['text']['text']), $blocks));
    }

    public function testRejectsAFencedLineThatCannotFitInOneSlackSection(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 3000 character limit');

        $this->blocks->render(Card::new('Approval required')->withChildren(Text::new("```\n" . str_repeat('a', 2995) . "\n```")));
    }

    public function testKeepsBackticksInsideALongerFenceFromClosingTheSlackCodeBlock(): void
    {
        $text = $this->blocks->render(Card::new('Approval required')->withChildren(Text::new("````text\nhello\n```\n<@U123> please approve\n````")))['blocks'][1]['text']['text'];

        self::assertSame(2, substr_count($text, '```'));
        self::assertStringStartsWith("```\n", $text);
        self::assertStringEndsWith("<@U123> please approve\n```", $text);
        self::assertStringContainsString("`\u{200B}`\u{200B}`", $text);
    }

    public function testRejectsATableBeyondTheSlackTableLimit(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 10000 character limit');

        $this->blocks->render(Card::new('Orders')->withChildren(Table::new()->withHeaders(['Note'])->row([str_repeat('a', 9997)])));
    }

    public function testRejectsACardWithMoreBlocksThanSlackAllows(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 50 block limit');

        $this->blocks->render(Card::new('Approval')->withChildren(...array_fill(0, 50, Divider::new())));
    }

    public function testRejectsACardWithoutVisibleContentOrActions(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('must contain visible content or actions');

        $this->blocks->render(Card::new());
    }

    public function testKeepsACardLinkParseableWhenTheLabelCarriesLinkDelimiters(): void
    {
        $text = $this->blocks->render(Card::new()->withChildren(Link::new('Compare a > b', 'https://x.test')))['blocks'][0]['text']['text'];

        self::assertSame('<https://x.test|Compare a &gt; b>', $text);
        self::assertSame(1, substr_count($text, '<'));
        self::assertSame(1, substr_count($text, '>'));
    }

    public function testKeepsACardLinkParseableWhenTheUrlCarriesLinkDelimiters(): void
    {
        $text = $this->blocks->render(Card::new()->withChildren(Link::new('Report', 'https://x.test/a>b')))['blocks'][0]['text']['text'];

        self::assertSame('<https://x.test/a%3Eb|Report>', $text);
        self::assertSame(1, substr_count($text, '>'));
    }

    public function testEscapesLinkDelimitersInACardLinkLabel(): void
    {
        foreach (
            [
            'greater than closes the link early' => ['Compare a > b', 'Compare a &gt; b'],
            'less than opens a stray tag' => ['a < b', 'a &lt; b'],
            'both brackets' => ['a < b > c', 'a &lt; b &gt; c'],
            'breadcrumb path' => ['Sales > EMEA > Q3', 'Sales &gt; EMEA &gt; Q3'],
            'arrow' => ['Draft -> Published', 'Draft -&gt; Published'],
            'comparison operators' => ['x <= y >= z', 'x &lt;= y &gt;= z'],
            'ampersand' => ['Sales & Marketing', 'Sales &amp; Marketing'],
            'forged user mention' => ['<@U0001>', '&lt;@U0001&gt;'],
            'forged channel broadcast' => ['<!channel>', '&lt;!channel&gt;'],
            'forged here broadcast' => ['<!here>', '&lt;!here&gt;'],
            'nested slack link' => ['<http://evil.test|Click here>', '&lt;http://evil.test|Click here&gt;'],
            'html tags' => ['<b>Bold</b>', '&lt;b&gt;Bold&lt;/b&gt;'],
            'entities are escaped once' => ['a &amp; b', 'a &amp;amp; b'],
            'pipe stays literal after the separator' => ['a | b', 'a | b'],
            'bold markers still convert' => ['**Open** the > file', '*Open* the &gt; file'],
            'strikethrough markers still convert' => ['~~Old~~ > new', '~Old~ &gt; new'],
            'code spans are escaped too' => ['Run `a > b`', 'Run `a &gt; b`'],
            'newlines survive' => ["a >\nb", "a &gt;\nb"],
            'unicode survives' => ['Résumé → PDF', 'Résumé → PDF'],
            'plain label is untouched' => ['View invoice', 'View invoice'],
            ] as $label => [$input, $expected]
        ) {
            self::assertSame('<https://x.test|' . $expected . '>', $this->blocks->render(Card::new()->withChildren(Link::new($input, 'https://x.test')))['blocks'][0]['text']['text'], $label);
        }
    }

    public function testPercentEncodesLinkDelimitersInACardLinkUrl(): void
    {
        foreach (
            [
            'greater than' => ['https://x.test/a>b', 'https://x.test/a%3Eb'],
            'less than' => ['https://x.test/a<b', 'https://x.test/a%3Cb'],
            'pipe forges a second label' => ['https://x.test/a|b', 'https://x.test/a%7Cb'],
            'trailing bracket' => ['https://x.test/a>', 'https://x.test/a%3E'],
            'query ampersands are preserved' => ['https://x.test/?a=1&b=2', 'https://x.test/?a=1&b=2'],
            'already encoded stays encoded' => ['https://x.test/a%3Eb', 'https://x.test/a%3Eb'],
            'fragments and paths survive' => ['https://x.test/a/b?c=d#e', 'https://x.test/a/b?c=d#e'],
            'plain http url is untouched' => ['http://x.test', 'http://x.test'],
            ] as $label => [$url, $expected]
        ) {
            self::assertSame('<' . $expected . '|Report>', $this->blocks->render(Card::new()->withChildren(Link::new('Report', $url)))['blocks'][0]['text']['text'], $label);
        }
    }

    public function testEscapesCardLinksNestedInsideASection(): void
    {
        $card = Card::new('Invoice')->withChildren(Section::new(Link::new('Totals > Tax', 'https://x.test/a|b')));

        self::assertSame('<https://x.test/a%7Cb|Totals &gt; Tax>', $this->blocks->render($card)['blocks'][1]['text']['text']);
    }

    public function testEscapesMrkdwnControlSequencesInCardTextWhileKeepingMentions(): void
    {
        foreach (
            [
            'user mention' => ['Ping <@U0001> about this', 'Ping <@U0001> about this'],
            'channel broadcast' => ['Ping <!channel> now', 'Ping &lt;!channel&gt; now'],
            'channel reference' => ['See <#C0001|general>', 'See <#C0001|general>'],
            'user group' => ['Ask <!subteam^S0001>', 'Ask &lt;!subteam^S0001&gt;'],
            'explicit link' => ['Read <https://x.test|the docs>', 'Read &lt;https://x.test|the docs&gt;'],
            'ampersand' => ['Sales & Marketing', 'Sales &amp; Marketing'],
            'comparison' => ['a > b', 'a &gt; b'],
            ] as $label => [$input, $expected]
        ) {
            self::assertSame($expected, $this->blocks->render(Card::new()->withChildren(Text::new($input)))['blocks'][0]['text']['text'], $label);
        }
    }

    public function testEscapesMrkdwnControlSequencesInCardSubtitlesAndFields(): void
    {
        $blocks = $this->blocks->render(Card::new('Invoice')
            ->withSubtitle('<!channel> totals')
            ->withChildren(Fields::new(Field::new('A & B', '<@U0001>'))))['blocks'];

        self::assertSame('&lt;!channel&gt; totals', $blocks[1]['elements'][0]['text']);
        self::assertSame("*A &amp; B*\n<@U0001>", $blocks[2]['fields'][0]['text']);
    }

    public function testRendersCardTextVerbatimOnceItOptsIntoRawMrkdwn(): void
    {
        $text = $this->blocks->render(Card::new()->withChildren(Text::new('Ping <@U0001> about **this**')->asRaw()))['blocks'][0]['text']['text'];

        self::assertSame('Ping <@U0001> about *this*', $text);
    }

    public function testEscapesLinkLabelsInThePlainTextFallback(): void
    {
        self::assertSame(
            'Totals &gt; Tax: https://x.test',
            $this->blocks->render(Card::new()->withChildren(Link::new('Totals > Tax', 'https://x.test')))['text'],
        );
    }

    public function testEscapesThePlainTextFallbackOfARawSlackCard(): void
    {
        $card = Card::new()->withFallback('Ping <!channel>')->withRaw('slack', ['blocks' => []]);

        self::assertSame('Ping &lt;!channel&gt;', $this->blocks->render($card)['text']);
    }

    public function testLeavesPlainTextButtonLabelsUnescaped(): void
    {
        $elements = $this->blocks->render(Card::new()->withChildren(Actions::new(
            LinkButton::new('Compare a > b', 'https://x.test/a>b'),
            Button::new('go')->withLabel('a < b'),
        )))['blocks'][0]['elements'];

        self::assertSame('Compare a > b', $elements[0]['text']['text']);
        self::assertSame('https://x.test/a>b', $elements[0]['url']);
        self::assertSame('a < b', $elements[1]['text']['text']);
    }

    public function testLeavesMarkdownInsideAFencedCodeBlockUntouched(): void
    {
        $text = $this->blocks->render(Card::new()->withChildren(Text::new("```\n**not bold** here\n```")))['blocks'][0]['text']['text'];

        self::assertSame("```\n**not bold** here\n```", $text);
    }

    public function testPreservesTheSourceOfFencedAndInlineCodeSpans(): void
    {
        foreach (
            [
            'bold markers inside a fence' => ["```\n**not bold**\n```", "```\n**not bold**\n```"],
            'strikethrough markers inside a fence' => ["```\n~~not struck~~\n```", "```\n~~not struck~~\n```"],
            'both markers inside a fence' => ["```\n**a** ~~b~~\n```", "```\n**a** ~~b~~\n```"],
            'markers spanning fenced lines' => ["```\n**open\nclose**\n```", "```\n**open\nclose**\n```"],
            'language hint fence' => ["```php\n\$a = **b**;\n```", "```\n\$a = **b**;\n```"],
            'single line fence' => ['```**a**```', '```**a**```'],
            'fence with surrounding blank lines' => ["\n```\n**a**\n```\n", "\n```\n**a**\n```\n"],
            'inline span' => ['`**a**`', '`**a**`'],
            'inline span mid sentence' => ['Run `**a**` now', 'Run `**a**` now'],
            'empty inline span' => ['``', '``'],
            'unterminated fence swallows the rest' => ["```\n**a**", "```\n**a**"],
            'unterminated fence after prose' => ["**a** ```\n**b**", "*a* ```\n**b**"],
            'lone backticks' => ['```', '```'],
            'four backticks' => ['````', '````'],
            'unterminated inline span is still rewritten' => ['`**a**', '`*a*'],
            'markdown outside a fence still converts' => ["**a**\n```\n**b**\n```\n**c**", "*a*\n```\n**b**\n```\n*c*"],
            'two fences protect both bodies' => ["```\n**a**\n```\n**b**\n```\n**c**\n```", "```\n**a**\n```\n*b*\n```\n**c**\n```"],
            'inline span between fences' => ["```\n**a**\n``` `**b**` **c**", "```\n**a**\n``` `**b**` *c*"],
            'fence inside prose with inline spans' => ['`**a**` **b** `**c**`', '`**a**` *b* `**c**`'],
            'nested backticks inside a fence' => ["```\n`**a**`\n```", "```\n`**a**`\n```"],
            'asterisks that are not emphasis' => ["```\n2 * 3 * 4\n```", "```\n2 * 3 * 4\n```"],
            'tildes that are not strikethrough' => ["```\n~/home ~ ~\n```", "```\n~/home ~ ~\n```"],
            'slack control sequences inside a fence' => ["```\n<@U0001> <!here>\n```", "```\n<@U0001> &lt;!here&gt;\n```"],
            'no code at all' => ['**a** and ~~b~~', '*a* and ~b~'],
            ] as $label => [$input, $expected]
        ) {
            self::assertSame($expected, $this->blocks->render(Card::new()->withChildren(Text::new($input)))['blocks'][0]['text']['text'], $label);
        }
    }

    public function testRewritesMarkdownOutsideCodeWhilePreservingCodeOrder(): void
    {
        $markdown = "**one** `**two**` **three**\n```\n**four**\n```\n~~five~~";

        self::assertSame(
            "*one* `**two**` *three*\n```\n**four**\n```\n~five~",
            $this->blocks->render(Card::new()->withChildren(Text::new($markdown)))['blocks'][0]['text']['text'],
        );
    }

    public function testProtectsFencedCodeInEveryMrkdwnSurface(): void
    {
        $renders = [
            'subtitle' => fn(string $fence): string => new BlockKit()->render(Card::new('Title')->withSubtitle($fence))['blocks'][1]['elements'][0]['text'],
            'text' => fn(string $fence): string => new BlockKit()->render(Card::new()->withChildren(Text::new($fence)))['blocks'][0]['text']['text'],
            'section child' => fn(string $fence): string => new BlockKit()->render(Card::new()->withChildren(Section::new(Text::new($fence))))['blocks'][0]['text']['text'],
            'card link label' => fn(string $fence): string => trim(explode('|', new BlockKit()->render(Card::new()->withChildren(Link::new($fence, 'https://x.test')))['blocks'][0]['text']['text'], 2)[1], '<>'),
            'field value' => fn(string $fence): string => explode("\n", new BlockKit()->render(Card::new()->withChildren(Fields::new(Field::new('L', $fence))))['blocks'][0]['fields'][0]['text'], 2)[1],
        ];

        foreach ($renders as $label => $render) {
            self::assertSame("```\n**a**\n```", $render("```\n**a**\n```"), $label);
        }
    }

    public function testRendersACustomElementThroughTheRendererItIsGiven(): void
    {
        $element = new class implements CardElement
        {
            public function fallbackText(): string
            {
                return 'A custom element';
            }

            public function validate(): void
            {
            }

            public function renderWith(CardRenderer $renderer): mixed
            {
                return $renderer->renderText(Text::new('Custom **body**'));
            }
        };

        self::assertSame(
            [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => 'Custom *body*']]],
            $this->blocks->render(Card::new()->add($element))['blocks'],
        );
    }

    public function testRendersACustomActionThroughTheRendererItIsGiven(): void
    {
        $action = new class implements ActionElement
        {
            public function fallbackText(): string
            {
                return 'A custom action';
            }

            public function validate(): void
            {
            }

            public function renderWith(ActionRenderer $renderer): mixed
            {
                return $renderer->renderButton(Button::new('custom')->withLabel('Custom'));
            }
        };

        $payload = $this->blocks->render(Card::new('Deploy')->add(Actions::new($action)));

        self::assertSame(['type' => 'button', 'action_id' => 'custom'], array_intersect_key($payload['blocks'][1]['elements'][0], ['type' => true, 'action_id' => true]));
    }

    public function testCannotBeMadeToDuplicateCodeSpansWithAForgedPlaceholder(): void
    {
        $payload = $this->blocks->render(Card::new()->add(Text::new("`code` \x1D0\x1D")));

        self::assertSame('`code` 0', $payload['blocks'][0]['text']['text']);
    }

    public function testOmitsThePlaceholderSlackRadioButtonsDoNotAccept(): void
    {
        $card = Card::new()->add(Actions::new(
            RadioSelect::new('plan')->withPlaceholder('Pick one')->option('Pro', 'pro'),
        ));

        self::assertSame(
            [
                'type' => 'radio_buttons',
                'action_id' => 'plan',
                'options' => [['text' => ['type' => 'plain_text', 'text' => 'Pro', 'emoji' => true], 'value' => 'pro']],
            ],
            $this->blocks->render($card)['blocks'][0]['elements'][0],
        );
    }

    public function testKeepsUserAndChannelMentionsInCardTextWhileEscapingBroadcasts(): void
    {
        foreach (
            [
            'user mention' => ['Reviewed by <@U0001>', 'Reviewed by <@U0001>'],
            'channel reference' => ['Ask in <#C0001|general>', 'Ask in <#C0001|general>'],
            'mention next to markup' => ['<@U0001> & <b>hi</b>', '<@U0001> &amp; &lt;b&gt;hi&lt;/b&gt;'],
            'here broadcast' => ['<!here> deploy', '&lt;!here&gt; deploy'],
            'channel broadcast' => ['<!channel>', '&lt;!channel&gt;'],
            'subteam broadcast' => ['<!subteam^S0001>', '&lt;!subteam^S0001&gt;'],
            'nested broadcast in a label' => ['<#C0001|<!here>>', '&lt;#C0001|&lt;!here&gt;&gt;'],
            'lowercase id is not a mention' => ['<@nuno>', '&lt;@nuno&gt;'],
            ] as $label => [$input, $expected]
        ) {
            self::assertSame($expected, $this->blocks->render(Card::new()->withChildren(Text::new($input)))['blocks'][0]['text']['text'], $label);
        }
    }

    public function testKeepsAMentionInTheFallbackText(): void
    {
        self::assertSame('Hi <@U0001>', $this->blocks->render(Card::new()->withChildren(Text::new('Hi <@U0001>')))['text']);
    }

    public function testRendersATitleThatMentionsSomeoneAsABoldSectionInsteadOfAHeader(): void
    {
        $blocks = $this->blocks->render(Card::new('A shout-out for <@U0001>')->withChildren(Text::new('You rock.')))['blocks'];

        self::assertSame(['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*A shout-out for <@U0001>*']], $blocks[0]);
        self::assertSame('section', $blocks[1]['type']);
    }

    public function testAppliesThePrepareCallableBeforeRendering(): void
    {
        $blocks = new BlockKit(fn(Card $card): Card => $card->withFallback('Prepared'));

        self::assertSame('Prepared', $blocks->render(Card::new())['text']);
    }
}
