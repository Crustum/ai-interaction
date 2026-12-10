<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Telegram\Format;

use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Divider;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Image;
use Crustum\AiInteraction\Card\Link;
use Crustum\AiInteraction\Card\LinkButton;
use Crustum\AiInteraction\Card\RadioSelect;
use Crustum\AiInteraction\Card\Section;
use Crustum\AiInteraction\Card\Select;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Test\Unit\Transport\Telegram\TelegramTestCase;
use Crustum\AiInteraction\Transport\Telegram\Format\Keyboard;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Telegram keyboard format coverage.
 *
 * Ports AiDialog Unit/Driver/Telegram/KeyboardRendererTest keyboard cases.
 * Rich-message cases live in {@see \Crustum\AiInteraction\Test\Unit\Transport\Telegram\Format\RichMessageTest}.
 * Action values arrive prepared; callback preparation stays in AiDialog.
 */
final class KeyboardTest extends TelegramTestCase
{
    private Keyboard $keyboard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyboard = new Keyboard();
    }

    public function testFallsSelectsBackToNormalizedCallbacks(): void
    {
        $card = Card::new('Priority')->withChildren(Actions::new(
            Select::new('priority')->option('High', 'high')->option('Low', 'low'),
        ));

        self::assertSame(
            [[['text' => 'High', 'callback_data' => 'priority|high']], [['text' => 'Low', 'callback_data' => 'priority|low']]],
            $this->keyboard->render($card)['reply_markup']['inline_keyboard'],
        );
    }

    public function testSendsButtonStyles(): void
    {
        $card = Card::new('Approval required')->withChildren(Actions::new(
            Button::new('approve')->withLabel('Approve')->primary(),
            Button::new('reject')->withLabel('Reject')->danger(),
            Button::new('later')->withLabel('Later'),
        ));

        self::assertSame(
            [[
                ['text' => 'Approve', 'callback_data' => 'approve', 'style' => 'success'],
                ['text' => 'Reject', 'callback_data' => 'reject', 'style' => 'danger'],
                ['text' => 'Later', 'callback_data' => 'later'],
            ]],
            $this->keyboard->render($card)['reply_markup']['inline_keyboard'],
        );
    }

    public function testPutsTheButtonsOfAnActionRowSideBySide(): void
    {
        $card = Card::new('Approval required')->withChildren(Actions::new(
            Button::new('approve')->withLabel('Approve'),
            LinkButton::new('Docs', 'https://example.com/docs'),
            Select::new('priority')->option('High', 'high'),
            Button::new('later')->withLabel('Later'),
        ));

        self::assertSame(
            [
                [['text' => 'Approve', 'callback_data' => 'approve'], ['text' => 'Docs', 'url' => 'https://example.com/docs']],
                [['text' => 'High', 'callback_data' => 'priority|high']],
                [['text' => 'Later', 'callback_data' => 'later']],
            ],
            $this->keyboard->render($card)['reply_markup']['inline_keyboard'],
        );
    }

    public function testWrapsAnActionRowAfterEightButtons(): void
    {
        $card = Card::new('Pick')->withChildren(Actions::new(
            ...array_map(fn(int $i): Button => Button::new("b{$i}")->withLabel("B{$i}"), range(1, 10)),
        ));

        self::assertSame([8, 2], array_map(count(...), $this->keyboard->render($card)['reply_markup']['inline_keyboard']));
    }

    public function testRendersFencedCodeAsAPreformattedBlock(): void
    {
        $card = Card::new()->withChildren(Text::new("**items**\n```json\n[\"<b>\"]\n```"));

        self::assertSame(
            "<b>items</b>\n<pre><code class=\"language-json\">[&quot;&lt;b&gt;&quot;]</code></pre>",
            $this->keyboard->render($card)['text'],
        );
    }

    public function testPreservesNestedSectionOrderingAndLinks(): void
    {
        $card = Card::new('Invoice')->withChildren(Section::new(
            Text::new('Invoice is ready.'),
            Link::new('View invoice', 'https://example.com/invoices/123'),
            Actions::new(LinkButton::new('Open invoice', 'https://example.com/invoices/123')),
        ));

        self::assertStringContainsString('<a href="https://example.com/invoices/123">View invoice</a>', $this->keyboard->render($card)['text']);
    }

    public function testLetsRawPayloadsBypassTheRenderer(): void
    {
        self::assertSame(['text' => 'Native'], $this->keyboard->render(Card::new('Portable')->withRaw('telegram', ['text' => 'Native'])));
    }

    public function testRendersSubtitlesDividersFieldsAndTablesAsPlainText(): void
    {
        $card = Card::new('Invoice')
            ->withSubtitle('Awaiting review')
            ->withChildren(
                Divider::new(),
                Fields::new(Field::new('Customer', 'Jane')),
                Table::new()->withHeaders(['Name'])->row(['Alice']),
            );

        $text = $this->keyboard->render($card)['text'];

        self::assertStringContainsString('<i>Awaiting review</i>', $text);
        self::assertStringContainsString('———', $text);
        self::assertStringContainsString("<b>Customer</b>\nJane", $text);
        self::assertStringContainsString('<pre>', $text);
    }

    public function testFallsBackToTheCardFallbackTextWhenOnlyActionsRender(): void
    {
        $card = Card::new()->withFallback('Nothing to show')->withChildren(Actions::new(Button::new('go')->withLabel('Go')));

        self::assertSame('Nothing to show', $this->keyboard->render($card)['text']);
    }

    public function testRejectsCardTextBeyondTheTelegramLengthLimit(): void
    {
        $this->expectExceptionMessage('between 1 and 4096 characters');

        $this->keyboard->render(Card::new()->withChildren(Text::new(str_repeat('a', 4097))));
    }

    public function testRejectsCallbackDataBeyondTheTelegramByteLimit(): void
    {
        $this->expectExceptionMessage('exceeds the 64 byte callback data limit');

        $this->keyboard->render(Card::new('Priority')->withChildren(Actions::new(
            Select::new(str_repeat('p', 60))->option('High', 'high'),
        )));
    }

    public function testRejectsAnActionIdContainingTheCallbackSeparator(): void
    {
        $this->expectExceptionMessage('may not contain [|]');

        $this->keyboard->render(Card::new('Priority')->withChildren(Actions::new(Button::new('approve|now')->withLabel('Approve'))));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function protectedCodeSpans(): array
    {
        return [
            'bold markers inside code' => ['Run `git commit **-m**` now', 'Run <code>git commit **-m**</code> now'],
            'italic markers inside code' => ['Use `a _b_ c` please', 'Use <code>a _b_ c</code> please'],
            'strikethrough markers inside code' => ['Try `a ~~b~~ c` first', 'Try <code>a ~~b~~ c</code> first'],
            'dunder identifiers inside code' => ['Override `__init__` here', 'Override <code>__init__</code> here'],
            'emphasis outside code still renders' => ['**Deploy** the `main` branch', '<b>Deploy</b> the <code>main</code> branch'],
            'every code span is protected' => ['`a **x**` then `b _y_`', '<code>a **x**</code> then <code>b _y_</code>'],
            'code spans nest inside emphasis' => ['**Run `x` now**', '<b>Run <code>x</code> now</b>'],
            'code adjacent to emphasis' => ['`a`_b_', '<code>a</code><i>b</i>'],
            'html inside code is escaped' => ['`<b>hi</b>`', '<code>&lt;b&gt;hi&lt;/b&gt;</code>'],
            'ampersands inside code are escaped' => ['`a && b`', '<code>a &amp;&amp; b</code>'],
            'quotes inside code are escaped' => ['`say "hi"`', '<code>say &quot;hi&quot;</code>'],
            'html outside code is escaped' => ['5 < 6 & 7 > 2', '5 &lt; 6 &amp; 7 &gt; 2'],
            'all three emphases render' => ['**b** ~~s~~ _i_', '<b>b</b> <s>s</s> <i>i</i>'],
            'emphasis spans newlines' => ["**a\nb**", "<b>a\nb</b>"],
            'unterminated backticks stay literal' => ['a ` b', 'a ` b'],
            'backticks across newlines are not code' => ["a `b\nc` d", "a `b\nc` d"],
            'underscores inside words are not italics' => ['snake_case_name', 'snake_case_name'],
            'plain text passes through' => ['Nothing to format', 'Nothing to format'],
        ];
    }

    #[DataProvider('protectedCodeSpans')]
    public function testProtectsCodeSpansFromInlineEmphasis(string $text, string $expected): void
    {
        self::assertSame($expected, $this->keyboard->render(Card::new()->withChildren(Text::new($text)))['text']);
    }

    public function testProtectsCodeSpansInFieldValues(): void
    {
        $card = Card::new()->withChildren(Fields::new(Field::new('Command', 'Run `git **push**`')));

        self::assertSame("<b>Command</b>\nRun <code>git **push**</code>", $this->keyboard->render($card)['text']);
    }

    public function testKeepsACardElementWhoseTextIsTheStringZero(): void
    {
        $card = Card::new()->withChildren(Text::new('0'), Text::new('Deployed'));

        self::assertSame("0\n\nDeployed", $this->keyboard->render($card)['text']);
    }

    public function testKeepsASectionElementWhoseTextIsTheStringZero(): void
    {
        $card = Card::new()->withChildren(Section::new(Text::new('0'), Text::new('Deployed')));

        self::assertSame("0\n\nDeployed", $this->keyboard->render($card)['text']);
    }

    public function testCannotBeMadeToDuplicateCodeSpansWithAForgedPlaceholder(): void
    {
        $card = Card::new()->withChildren(Text::new("`code` \x1D0\x1D"));

        self::assertSame('<code>code</code> 0', $this->keyboard->render($card)['text']);
    }

    public function testRendersAnImageAsItsAltTextAndRadioOptionsAsCallbacks(): void
    {
        $card = Card::new()->withChildren(
            Image::new('https://example.com/photo.jpg', 'A photo'),
            Actions::new(RadioSelect::new('size')->option('Large', 'lg')),
        );

        $rendered = $this->keyboard->render($card);

        self::assertSame('A photo', $rendered['text']);
        self::assertSame([[['text' => 'Large', 'callback_data' => 'size|lg']]], $rendered['reply_markup']['inline_keyboard']);
    }
}
