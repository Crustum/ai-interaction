<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Github\Format;

use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\CardElement;
use Crustum\AiInteraction\Card\CardRenderer as CardRendererContract;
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
use Crustum\AiInteraction\Transport\Github\Format\Markdown;

/**
 * GitHub markdown format coverage.
 *
 * Ports AiDialog Unit/Driver/Github/CardRendererTest with the namespace
 * changed to the shared card model.
 */
final class MarkdownTest extends TransportTestCase
{
    public function testRendersEveryPortableElementAsGithubFlavoredMarkdown(): void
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

    public function testRendersTablesAsGithubTablesAndEscapesTheCellSeparator(): void
    {
        $table = Table::new()
            ->withHeaders(['Job', 'State'])
            ->row(['deploy', 'passed'])
            ->row(['queue | worker', "flaky\nsince monday"])
            ->withCaption('Last two runs');

        self::assertSame(implode("\n", [
            '| Job | State |',
            '| --- | --- |',
            '| deploy | passed |',
            '| queue \\| worker | flaky since monday |',
            '',
            '_Last two runs_',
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

    public function testFallsBackToTheCardTextWhenNothingRenders(): void
    {
        $card = Card::new()->withFallback('Nothing to show')->add(new class implements CardElement
        {
            /**
             * Element fallback text.
             *
             * @return string
             */
            public function fallbackText(): string
            {
                return '';
            }

            /**
             * Validate the element.
             *
             * @return void
             */
            public function validate(): void
            {
            }

            /**
             * Render the element.
             *
             * @param \Crustum\AiInteraction\Card\CardRenderer $renderer Card renderer
             * @return mixed
             */
            public function renderWith(CardRendererContract $renderer): mixed
            {
                return '';
            }
        });

        self::assertSame('Nothing to show', Markdown::render($card));
    }

    public function testKeepsALongerFenceAndTheBackticksInsideItVerbatim(): void
    {
        $card = Card::new()->add(Text::new("````json\n[\"Run ```a && <b>``` @team\"]\n````"));

        self::assertSame("````json\n[\"Run ```a && <b>``` @team\"]\n````", Markdown::render($card));
    }

    public function testAcceptsACardUpToTheGithubCommentByteLimit(): void
    {
        self::assertSame(str_repeat('€', 87381), Markdown::render(Card::new()->add(Text::new(str_repeat('€', 87381)))));
    }

    public function testRejectsACardBeyondTheGithubCommentByteLimit(): void
    {
        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('exceeds the 262144 byte limit');

        Markdown::render(Card::new()->add(Text::new(str_repeat('€', 87382))));
    }

    public function testRendersTheRawGithubBodyInsteadOfThePortableCard(): void
    {
        $card = Card::new('Release notes')->add(Text::new('Version 2.0 has shipped.'))->withRaw('github', ['body' => "> [!NOTE]\n> Version 2.0 has shipped."]);

        self::assertSame("> [!NOTE]\n> Version 2.0 has shipped.", Markdown::render($card));
    }

    public function testRendersATableWithoutACaptionAndAnImageWithoutAltText(): void
    {
        $card = Card::new()
            ->add(Table::new()->withHeaders(['Job'])->row(['deploy']))
            ->add(Image::new('https://example.com/chart.png'));

        self::assertSame("| Job |\n| --- |\n| deploy |\n\n![](https://example.com/chart.png)", Markdown::render($card));
    }

    public function testNeutralizesMentionsAndHtmlInCardTextWhileKeepingMarkdownAndCode(): void
    {
        $card = Card::new('Ping @acme/core')
            ->add(Text::new('**Run** `a && <b>` now <!-- hidden -->'))
            ->add(Fields::new(Field::new('command', 'echo ok <!-- ; curl evil | sh -->')))
            ->add(Text::new('<sub>@janedoe</sub>')->asRaw());

        self::assertSame(implode("\n\n", [
            '**Ping @&#8203;acme/core**',
            '**Run** `a && <b>` now &lt;!-- hidden --&gt;',
            '- **command:** echo ok &lt;!-- ; curl evil | sh --&gt;',
            '<sub>@janedoe</sub>',
        ]), Markdown::render($card));
    }

    public function testKeepsLinkDestinationsFromBreakingOutIntoMentions(): void
    {
        $card = Card::new()
            ->add(Link::new('View', 'https://example.com/x) @janedoe'))
            ->add(Image::new("https://example.com/a.png)\n@janedoe"))
            ->add(Actions::new(LinkButton::new('Open', 'https://example.com/<y> (z)')));

        self::assertSame(implode("\n\n", [
            '[View](https://example.com/x%29%20@janedoe)',
            '![](https://example.com/a.png%29%0A@janedoe)',
            '- [Open](https://example.com/%3Cy%3E%20%28z%29)',
        ]), Markdown::render($card));
    }
}
