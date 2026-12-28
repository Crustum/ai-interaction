<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\GitLab\Format;

use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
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
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\GitLab\Format\Markdown;

/**
 * GitLab markdown format coverage.
 */
final class MarkdownTest extends TransportTestCase
{
    public function testRendersEveryPortableElementAsGitLabFlavoredMarkdown(): void
    {
        $card = Card::new('Release 1.2.0')
            ->withSubtitle('shipped to production')
            ->add(Text::new('Everything is green.'))
            ->add(Divider::new())
            ->add(Image::new('https://example.com/chart.png', 'Queue [depth]'))
            ->add(Link::new('Run log', 'https://example.com/runs/9'))
            ->add(Fields::new(Field::new('Duration', '42s'), Field::new('Author', 'janedoe')))
            ->add(Section::new(Text::new('Nested note.'), Divider::new()));

        self::assertSame(implode("\n\n", [
            '**Release 1.2.0**',
            '_shipped to production_',
            'Everything is green.',
            '---',
            '![Queue \\[depth\\]](https://example.com/chart.png)',
            '[Run log](https://example.com/runs/9)',
            "- **Duration:** 42s\n- **Author:** janedoe",
            "Nested note.\n\n---",
        ]), Markdown::render($card));
    }

    public function testRendersTablesAndKeepsGitLabReferences(): void
    {
        $table = Table::new()
            ->withHeaders(['Job', 'State'])
            ->row(['deploy', 'passed'])
            ->row(['queue | worker', '~label !12 #42 @janedoe']);

        self::assertSame(implode("\n", [
            '| Job | State |',
            '| --- | --- |',
            '| deploy | passed |',
            '| queue \\| worker | ~label !12 #42 @janedoe |',
        ]), Markdown::render(Card::new()->add($table)));
    }

    public function testRendersCardControlsAsLinksOrBoldLabels(): void
    {
        $card = Card::new()->add(Actions::new(
            Button::new('approve')->withLabel('Approve'),
            LinkButton::new('Changelog', 'https://example.com/changelog'),
            Select::new('size')->withLabel('Size')->option('Small', 's')->option('Large', 'l'),
            RadioSelect::new('tier')->option('Free', 'free'),
        ));

        self::assertSame(implode("\n", [
            '- **Approve**',
            '- [Changelog](https://example.com/changelog)',
            '- **Size: Small**',
            '- **Size: Large**',
            '- **Free**',
        ]), Markdown::render($card));
    }

    public function testRendersTheRawGitLabBodyInsteadOfThePortableCard(): void
    {
        $card = Card::new('Release notes')->add(Text::new('Version 2.0 has shipped.'))->withRaw('gitlab', ['body' => 'Version 2.0 has shipped.']);

        self::assertSame('Version 2.0 has shipped.', Markdown::render($card));
    }

    public function testAcceptsACardUpToTheGitLabNoteByteLimit(): void
    {
        self::assertSame(str_repeat('€', 349525), Markdown::render(Card::new()->add(Text::new(str_repeat('€', 349525)))));
    }

    public function testRejectsACardBeyondTheGitLabNoteByteLimit(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 1048576 byte limit');

        Markdown::render(Card::new()->add(Text::new(str_repeat('€', 349526))));
    }

    public function testKeepsMentionsUnescaped(): void
    {
        $card = Card::new()->add(Text::new('Ping @janedoe about <b>now</b>'));

        self::assertSame('Ping @janedoe about &lt;b&gt;now&lt;/b&gt;', Markdown::render($card));
    }
}
