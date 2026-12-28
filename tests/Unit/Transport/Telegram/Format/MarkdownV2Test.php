<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Telegram\Format;

use Crustum\AiInteraction\Test\Unit\Transport\Telegram\TelegramTestCase;
use Crustum\AiInteraction\Transport\Telegram\Format\MarkdownV2;

/**
 * Telegram MarkdownV2 format coverage.
 *
 * Ports AiDialog Unit/Driver/Telegram/MarkdownRendererTest as-is.
 */
final class MarkdownV2Test extends TelegramTestCase
{
    public function testConvertsCommonMarkdownToTelegramMarkdownV2(): void
    {
        self::assertSame('*Important*: use `php artisan`\!', MarkdownV2::render('**Important**: use `php artisan`!'));
    }

    public function testEscapesTelegramMarkdownV2ControlCharactersInPlainText(): void
    {
        self::assertSame('Version 1\.2 \- ready', MarkdownV2::render('Version 1.2 - ready'));
    }

    public function testLeavesALinkTargetUnescapedWhileEscapingTheTextAroundIt(): void
    {
        self::assertSame(
            'See [the docs](https://example.com/a-b_c) for 1\.2',
            MarkdownV2::render('See [the docs](https://example.com/a-b_c) for 1.2'),
        );
    }

    public function testEscapesBackticksAndBackslashesInsideCode(): void
    {
        self::assertSame('Run `echo \\\\` now\\`', MarkdownV2::render('Run `echo \\` now`'));
    }

    public function testCannotBeMadeToDuplicateCodeSpansWithAForgedPlaceholder(): void
    {
        self::assertSame('`code` 0', MarkdownV2::render("`code` \x1D0\x1D"));
    }

    public function testRendersCodeNestedInsideBoldTextAndLinkLabels(): void
    {
        self::assertSame(
            '*use `code` here* and [a `b`](https://example.com)',
            MarkdownV2::render('**use `code` here** and [a `b`](https://example.com)'),
        );
    }
}
