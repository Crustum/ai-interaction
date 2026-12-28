<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Card;

use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;
use PHPUnit\Framework\TestCase;

/**
 * Neutral card model smoke coverage.
 *
 * Full element coverage is relocated from AiDialog Unit/Card tests in later waves.
 */
final class CardTest extends TestCase
{
    public function testFallbackTextUsesTitleWhenNoChildren(): void
    {
        self::assertSame('Hello', Card::new('Hello')->fallbackText());
    }

    public function testTableFallbackJoinsCells(): void
    {
        $table = new Table()->withHeaders(['a', 'b'])->row(['1', '2']);

        self::assertSame("a | b\n1 | 2", $table->fallbackText());
        self::assertSame('T', Card::new('T')->add($table)->fallbackText());
    }

    public function testTextElementFallback(): void
    {
        self::assertSame('hi', new Text('hi')->fallbackText());
    }
}
