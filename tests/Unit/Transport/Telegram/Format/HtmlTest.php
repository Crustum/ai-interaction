<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Telegram\Format;

use Crustum\AiInteraction\Test\Unit\Transport\Telegram\TelegramTestCase;
use Crustum\AiInteraction\Transport\Telegram\Format\Html;

/**
 * Telegram HTML format coverage.
 *
 * Ports Panifex Unit/Remote/Telegram/MarkdownTest as-is: the streaming-safe
 * HTML default the poll transport sends with.
 */
final class HtmlTest extends TelegramTestCase
{
    public function testConvertsBoldInlineCodeAndFencedBlocks(): void
    {
        self::assertSame('The headline is <b>hello</b> now.', Html::toTelegramHtml('The headline is **hello** now.'));
        self::assertSame('Run <code>npm run dev</code> first.', Html::toTelegramHtml('Run `npm run dev` first.'));
        self::assertStringContainsString('<pre><code>$x = 1;</code></pre>', Html::toTelegramHtml("Try:\n```php\n\$x = 1;\n```"));
    }

    public function testEscapesHtmlSoADiffCannotBreakTheMessage(): void
    {
        self::assertSame('changed &lt;h1&gt; to &lt;h2&gt; &amp; saved', Html::toTelegramHtml('changed <h1> to <h2> & saved'));
    }

    public function testEscapesInsideCodeSpansToo(): void
    {
        self::assertSame('<code>&lt;h1 class="x"&gt;</code>', Html::toTelegramHtml('`<h1 class="x">`'));
    }

    public function testLeavesAnUnclosedMarkerAlone(): void
    {
        self::assertSame('the headline is **hello', Html::toTelegramHtml('the headline is **hello'));
    }

    public function testDoesNotItaliciseSnakeCaseOrGlobs(): void
    {
        self::assertSame('found user_id in app/Models/*.php', Html::toTelegramHtml('found user_id in app/Models/*.php'));
    }

    public function testLinksOut(): void
    {
        self::assertSame('see <a href="https://example.com/x">the docs</a>', Html::toTelegramHtml('see [the docs](https://example.com/x)'));
    }

    public function testDoesNotTreatMarkdownInsideACodeBlockAsMarkup(): void
    {
        self::assertStringContainsString('**not bold**', Html::toTelegramHtml("```\n**not bold**\n```"));
    }
}
