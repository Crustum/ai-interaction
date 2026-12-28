<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Slack\Format;

use Crustum\AiInteraction\Transport\Slack\Format\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * Slack mrkdwn dialect coverage.
 *
 * Ported from the Panifex Slack markdown tests.
 */
final class MarkdownTest extends TestCase
{
    public function testConvertsBoldInlineCodeAndFencedBlocks(): void
    {
        self::assertSame('The headline is *hello* now.', Markdown::toMrkdwn('The headline is **hello** now.'));
        self::assertSame('Run `npm run dev` first.', Markdown::toMrkdwn('Run `npm run dev` first.'));
        self::assertSame("Try:\n```\n\$x = 1;\n```", Markdown::toMrkdwn("Try:\n```php\n\$x = 1;\n```"));
    }

    public function testEscapesTheThreeCharactersSlackRequires(): void
    {
        self::assertSame('changed &lt;h1&gt; to &lt;h2&gt; &amp; saved', Markdown::toMrkdwn('changed <h1> to <h2> & saved'));
    }

    public function testEscapesInsideCodeSpansToo(): void
    {
        self::assertSame('`&lt;h1 class="x"&gt;`', Markdown::toMrkdwn('`<h1 class="x">`'));
    }

    public function testLeavesAnUnclosedMarkerAlone(): void
    {
        self::assertSame('the headline is **hello', Markdown::toMrkdwn('the headline is **hello'));
    }

    public function testDoesNotItaliciseSnakeCaseOrGlobs(): void
    {
        self::assertSame('found user_id in app/Models/*.php', Markdown::toMrkdwn('found user_id in app/Models/*.php'));
    }

    public function testLinksOutInTheFormSlackUnderstands(): void
    {
        self::assertSame('see <https://example.com/x|the docs>', Markdown::toMrkdwn('see [the docs](https://example.com/x)'));
    }

    public function testTurnsHeadingsIntoBoldSinceSlackHasNone(): void
    {
        self::assertSame("*What changed*\n\ntext", Markdown::toMrkdwn("## What changed\n\ntext"));
    }

    public function testTurnsDashesIntoBullets(): void
    {
        self::assertSame("• one\n• two\n  • nested", Markdown::toMrkdwn("- one\n- two\n  - nested"));
    }

    public function testDoesNotTreatMarkdownInsideACodeBlockAsMarkup(): void
    {
        $converted = Markdown::toMrkdwn("```\n**not bold**\n- not a bullet\n```");

        self::assertStringContainsString('**not bold**', $converted);
        self::assertStringContainsString('- not a bullet', $converted);
    }

    public function testTurnsWhatSlackSendsBackIntoWhatThePersonTyped(): void
    {
        self::assertSame(
            'fix <h1> in https://example.com/x & deploy',
            Markdown::fromMrkdwn('<@U0BOT> fix &lt;h1&gt; in <https://example.com/x|the page> &amp; deploy'),
        );
    }
}
