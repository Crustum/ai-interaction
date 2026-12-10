<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Git\Format;

use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Github\Format\Markdown as GithubMarkdown;
use Crustum\AiInteraction\Transport\GitLab\Format\Markdown as GitLabMarkdown;

/**
 * Git notes markdown base coverage.
 *
 * Locks shared `Card -> string` behavior and platform deltas.
 */
final class GitNotesMarkdownTest extends TransportTestCase
{
    public function testSharedBlocksRenderIdentically(): void
    {
        $card = Card::new('Release')->add(Text::new('Green'));

        self::assertSame(GithubMarkdown::render($card), GitLabMarkdown::render($card));
    }

    public function testRawBodyKeysArePlatformScoped(): void
    {
        $github = Card::new()->add(Text::new('A'))->withRaw('github', ['body' => 'g']);
        $gitlab = Card::new()->add(Text::new('A'))->withRaw('gitlab', ['body' => 'l']);

        self::assertSame('g', GithubMarkdown::render($github));
        self::assertSame('l', GitLabMarkdown::render($gitlab));
        self::assertNotSame(GithubMarkdown::render($gitlab), 'l');
    }

    public function testMentionEscapingDiffers(): void
    {
        $card = Card::new()->add(Text::new('Ping @janedoe'));

        self::assertStringContainsString('@&#8203;', GithubMarkdown::render($card));
        self::assertStringContainsString('@janedoe', GitLabMarkdown::render($card));
        self::assertStringNotContainsString('@&#8203;', GitLabMarkdown::render($card));
    }

    public function testByteLimitsDiffer(): void
    {
        $big = str_repeat('a', 300000);
        $card = Card::new()->add(Text::new($big));

        self::assertSame($big, GitLabMarkdown::render($card));

        $this->expectExceptionMessage('262144');
        GithubMarkdown::render($card);
    }
}
