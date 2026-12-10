<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Teams\Format;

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
use Crustum\AiInteraction\Test\Unit\Transport\Teams\TeamsTransportTestCase;
use Crustum\AiInteraction\Transport\Teams\Format\AdaptiveCard;

/**
 * Teams Adaptive Card rendering coverage.
 *
 * Ports upstream AdaptiveCardRendererTest. Portable cards render as
 * AdaptiveCard 1.5 with FactSets, Tables, CodeBlocks, and ActionSets.
 */
final class AdaptiveCardTest extends TeamsTransportTestCase
{
    public function testRendersOrderedPortableElementsAsAnAdaptiveCard(): void
    {
        $card = Card::new('Order #1234')
            ->withSubtitle('Awaiting review')
            ->withChildren(
                Text::new('Please review this order.'),
                Fields::new(Field::new('Customer', 'Jane'), Field::new('Total', '$120')),
                new Divider(),
                Image::new('https://example.com/a.png'),
                Link::new('Open order', 'https://example.com/orders/1234'),
                Section::new(Text::new('Nested')),
                Actions::new(
                    Button::new('approve')->withLabel('Approve')->withValue('1234')->primary(),
                    Button::new('reject')->withLabel('Reject')->danger(),
                    Button::new('later')->withLabel('Later'),
                    LinkButton::new('View', 'https://example.com'),
                ),
            );

        $payload = new AdaptiveCard()->render($card);
        $actions = $payload['body'][8]['actions'];

        self::assertSame('AdaptiveCard', $payload['type']);
        self::assertSame('1.5', $payload['version']);
        self::assertSame(['TextBlock', 'TextBlock', 'TextBlock', 'FactSet', 'Container', 'Image', 'TextBlock', 'Container', 'ActionSet'], array_column($payload['body'], 'type'));
        self::assertSame('Order #1234', $payload['body'][0]['text']);
        self::assertTrue($payload['body'][1]['isSubtle']);
        self::assertSame([['title' => 'Customer', 'value' => 'Jane'], ['title' => 'Total', 'value' => '$120']], $payload['body'][3]['facts']);
        self::assertSame('Card image', $payload['body'][5]['altText']);
        self::assertSame('[Open order](https://example.com/orders/1234)', $payload['body'][6]['text']);
        self::assertSame('Nested', $payload['body'][7]['items'][0]['text']);
        self::assertSame(['type' => 'Action.Submit', 'title' => 'Approve', 'data' => ['converse_action' => 'approve', 'converse_value' => '1234'], 'style' => 'positive'], $actions[0]);
        self::assertSame('destructive', $actions[1]['style']);
        self::assertArrayNotHasKey('style', $actions[2]);
        self::assertSame(['type' => 'Action.OpenUrl', 'title' => 'View', 'url' => 'https://example.com'], $actions[3]);
    }

    public function testRendersFencedCodeAsACodeBlockBetweenTextBlocks(): void
    {
        $payload = new AdaptiveCard()->render(Card::new()->add(Text::new("Run this:\n```php\necho 1;\n```\nThen this:\n```\nls\n```")));

        self::assertSame([
            ['type' => 'TextBlock', 'text' => 'Run this:', 'wrap' => true],
            ['type' => 'CodeBlock', 'codeSnippet' => 'echo 1;', 'language' => 'PHP'],
            ['type' => 'TextBlock', 'text' => 'Then this:', 'wrap' => true],
            ['type' => 'CodeBlock', 'codeSnippet' => 'ls', 'language' => 'PlainText'],
        ], $payload['body']);
    }

    public function testRendersSelectsAsChoiceInputsSubmittedWithTheirOwnButton(): void
    {
        $payload = new AdaptiveCard()->render(Card::new('Update')->add(Actions::new(
            Select::new('priority')->withLabel('Priority')->withPlaceholder('Choose priority')->option('High', 'high')->option('Low', 'low'),
            RadioSelect::new('status')->option('Open', 'open'),
        )));

        [, $priority, $status, $set] = $payload['body'];

        self::assertSame([
            'type' => 'Input.ChoiceSet',
            'id' => 'priority',
            'style' => 'compact',
            'choices' => [['title' => 'High', 'value' => 'high'], ['title' => 'Low', 'value' => 'low']],
            'label' => 'Priority',
            'placeholder' => 'Choose priority',
        ], $priority);
        self::assertSame('expanded', $status['style']);
        self::assertSame(['converse_action' => 'priority', 'converse_select' => 'priority'], $set['actions'][0]['data']);
        self::assertSame(['converse_action' => 'status', 'converse_select' => 'status'], $set['actions'][1]['data']);
    }

    public function testRendersTablesWithAHeaderRowAndCaption(): void
    {
        $payload = new AdaptiveCard()->render(Card::new()->add(Table::new()->withCaption('Tasks')->withHeaders(['Name', 'Due'])->row(['Inspect', 'Friday'])));

        [$caption, $table] = $payload['body'];

        self::assertSame('Tasks', $caption['text']);
        self::assertTrue($table['firstRowAsHeader']);
        self::assertCount(2, $table['columns']);
        self::assertSame('Friday', $table['rows'][1]['cells'][1]['items'][0]['text']);
    }

    public function testSendsARawTeamsPayloadInsteadOfThePortableElements(): void
    {
        $raw = ['type' => 'AdaptiveCard', 'version' => '1.6', 'body' => []];

        self::assertSame($raw, new AdaptiveCard()->render(Card::new('Ignored')->withRaw('teams', $raw)));
    }

    public function testAppliesThePreparePassBeforeRendering(): void
    {
        $card = Card::new('Title');

        $payload = new AdaptiveCard(fn(Card $prepared): Card => $prepared->withSubtitle('Prepared'))->render($card);

        self::assertSame('Prepared', $payload['body'][1]['text']);
    }
}
