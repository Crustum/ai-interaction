<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\RocketChat\Format;

use Crustum\AiInteraction\Transport\RocketChat\Format\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * Rocket.Chat markdown dialect coverage.
 *
 * Ported from Panifex `RocketChatMarkdownTest`: pipe tables become aligned
 * code blocks, everything else passes through.
 */
final class MarkdownTest extends TestCase
{
    public function testWrapsPipeTableIntoAlignedCodeBlock(): void
    {
        $converted = Markdown::toRocketChat("Tables:\n| Table class | Database table |\n|---|---|\n| Model | articles |\n| Migration | cake_migrations |");

        self::assertSame(
            "Tables:\n\n```\n"
            . "| Table class | Database table  |\n"
            . "| ----------- | --------------- |\n"
            . "| Model       | articles        |\n"
            . "| Migration   | cake_migrations |\n"
            . '```',
            $converted,
        );
    }

    public function testKeepsDelimiterAlignmentColons(): void
    {
        $converted = Markdown::toRocketChat("| Name | Count |\n|:---|---:|\n| tags | 4 |");

        self::assertStringContainsString('| Name | Count |', $converted);
        self::assertStringContainsString(':---', $converted);
        self::assertStringContainsString('---:', $converted);
    }

    public function testLeavesLonePipeLineAlone(): void
    {
        self::assertSame('| not a table, just a line', Markdown::toRocketChat('| not a table, just a line'));
    }

    public function testLeavesHeaderWithoutDelimiterAlone(): void
    {
        self::assertSame('| Table class | Database table |', Markdown::toRocketChat('| Table class | Database table |'));
    }

    public function testFencingIsIdempotent(): void
    {
        $once = Markdown::toRocketChat("| A | B |\n|---|---|\n| 1 | 2 |");

        self::assertSame($once, Markdown::toRocketChat($once));
    }

    public function testParseStripsMentionsAndDecodesEntities(): void
    {
        self::assertSame('change <h1>', Markdown::fromRocketChat('<@bot1> change &lt;h1&gt;'));
    }
}
