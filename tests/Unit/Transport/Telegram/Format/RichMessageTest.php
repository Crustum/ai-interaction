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
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Test\Unit\Transport\Telegram\TelegramTestCase;
use Crustum\AiInteraction\Transport\Telegram\Format\Keyboard;
use Crustum\AiInteraction\Transport\Telegram\Format\RichMessage;

/**
 * Telegram rich message format coverage.
 *
 * Ports the RichMessageRenderer cases from AiDialog
 * Unit/Driver/Telegram/KeyboardRendererTest. The plain-keyboard cases live
 * in {@see \Crustum\AiInteraction\Test\Unit\Transport\Telegram\Format\KeyboardTest}.
 */
final class RichMessageTest extends TelegramTestCase
{
    private Keyboard $keyboard;

    private RichMessage $rich;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyboard = new Keyboard();
        $this->rich = new RichMessage();
    }

    public function testRendersFencedCodeAsAPreformattedBlock(): void
    {
        $card = Card::new()->withChildren(Text::new("**items**\n```json\n[\"<b>\"]\n```"));

        self::assertSame(
            "<b>items</b>\n<pre><code class=\"language-json\">[&quot;&lt;b&gt;&quot;]</code></pre>",
            $this->keyboard->render($card)['text'],
        );
        self::assertSame(
            '<p><b>items</b></p><pre><code class="language-json">[&quot;&lt;b&gt;&quot;]</code></pre>',
            $this->rich->render($card)['rich_message']['html'],
        );
    }

    public function testRecognizesFencedCodeWithWindowsLineEndings(): void
    {
        $card = Card::new()->withChildren(Text::new("Before\r\n```json\r\n{}\r\n```\r\nAfter"));

        self::assertSame(
            '<p>Before</p><pre><code class="language-json">{}</code></pre><p>After</p>',
            $this->rich->render($card)['rich_message']['html'],
        );
    }

    public function testKeepsProseAroundFencedCodeInRichMessageParagraphs(): void
    {
        $card = Card::new()->withChildren(Text::new("Before\n```\nx = 1\n```\nAfter"));

        self::assertSame(
            '<p>Before</p><pre><code>x = 1</code></pre><p>After</p>',
            $this->rich->render($card)['rich_message']['html'],
        );
    }

    public function testRendersTablesAsHtmlInRichMessages(): void
    {
        $card = Card::new('Payments')->withChildren(Table::new()
            ->withHeaders(['Name', 'Status', 'Amount'])
            ->row(['Alice', 'Paid', '$100'])
            ->row(['Bob', 'Pending', '$75'])
            ->withCaption('Invoices'));

        $html = $this->rich->render($card)['rich_message']['html'];

        self::assertStringContainsString('<table bordered>', $html);
        self::assertStringContainsString('<th>Name</th>', $html);
        self::assertStringContainsString('<td>Alice</td>', $html);
    }

    public function testRendersImageElementsInRichCards(): void
    {
        $card = Card::new()->withChildren(Image::new('https://example.com/photo.jpg', 'A photo'));

        self::assertSame(
            '<figure><img src="https://example.com/photo.jpg"/><figcaption>A photo</figcaption></figure>',
            $this->rich->render($card)['rich_message']['html'],
        );
    }

    public function testRendersARichMessageBeyondThePlainTextLimit(): void
    {
        $html = $this->rich->render(Card::new()->withChildren(Text::new(str_repeat('a', 5000))))['rich_message']['html'];

        self::assertSame('<p>' . str_repeat('a', 5000) . '</p>', $html);
    }

    public function testRejectsARichMessageBeyondTheTelegramRichTextLimit(): void
    {
        $this->expectExceptionMessage('exceeds the 32768 character limit');

        $this->rich->render(Card::new()->withChildren(Text::new(str_repeat('a', 32769))));
    }

    public function testRejectsARichMessageWithMoreBlocksThanTelegramAllows(): void
    {
        $this->expectExceptionMessage('exceeds the 500 block limit');

        $this->rich->render(Card::new('Approval required')->withChildren(...array_fill(0, 500, Divider::new())));
    }

    public function testDoesNotCountTableRowsAsRichMessageBlocks(): void
    {
        $table = Table::new()->withHeaders(['Order']);

        foreach (range(1, 100) as $row) {
            $table = $table->row(["DEMO-{$row}"]);
        }

        $html = $this->rich->render(Card::new('Orders')->withChildren(...array_fill(0, 5, $table), ...array_fill(0, 490, Divider::new())))['rich_message']['html'];

        self::assertSame(505, substr_count($html, '<tr>'));
    }

    public function testProtectsCodeSpansInRichMessages(): void
    {
        $card = Card::new()->withChildren(Text::new('Run `a **b**` now'));

        self::assertSame('<p>Run <code>a **b**</code> now</p>', $this->rich->render($card)['rich_message']['html']);
    }

    public function testRendersTheSubtitleAndDividersAsRichMessageTags(): void
    {
        $card = Card::new('Deploy')->withSubtitle('Production')->withChildren(Divider::new());

        self::assertSame('<h1>Deploy</h1><footer>Production</footer><hr/>', $this->rich->render($card)['rich_message']['html']);
    }

    public function testEscapesDynamicContentInRichCards(): void
    {
        $card = Card::new('R&D <review>')->withChildren(Fields::new(Field::new('Owner', 'Jane & John')));

        self::assertSame(
            '<h1>R&amp;D &lt;review&gt;</h1><table bordered><tr><th>Owner</th><td>Jane &amp; John</td></tr></table>',
            $this->rich->render($card)['rich_message']['html'],
        );
    }

    public function testRendersButtonsWithoutTextInRichMessages(): void
    {
        $card = Card::new()->withFallback('Nothing to show')->withChildren(Actions::new(Button::new('go')->withLabel('Go')));

        $rendered = $this->rich->render($card);

        self::assertArrayHasKey('reply_markup', $rendered);
        self::assertArrayNotHasKey('text', $rendered);
    }
}
