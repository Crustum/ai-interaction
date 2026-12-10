<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\RocketChat\Format;

use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Divider;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Image;
use Crustum\AiInteraction\Card\Link;
use Crustum\AiInteraction\Card\Section;
use Crustum\AiInteraction\Card\Table;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\RocketChat\Format\Cards;
use PHPUnit\Framework\TestCase;

/**
 * Rocket.Chat card fallback coverage.
 *
 * New parity test (no Panifex counterpart): tables and field groups render
 * to legacy attachments with an aligned code-block fallback, since the
 * client does not render tables.
 */
final class CardsTest extends TestCase
{
    public function testTableRendersToAttachmentWithCodeBlockFallback(): void
    {
        $table = new Table()->withHeaders(['Table class', 'Database table'])->row(['Model', 'articles']);

        $attachment = Cards::renderTable($table);

        self::assertSame('Table', $attachment['title']);
        self::assertStringContainsString('```', (string)$attachment['text']);
        self::assertStringContainsString('| Table class | Database table |', (string)$attachment['text']);
        self::assertStringContainsString('| Model', (string)$attachment['text']);
    }

    public function testTableKeepsCaptionAsAttachmentTitle(): void
    {
        $table = new Table()->withHeaders(['Name', 'Count'])->row(['tags', '4'])->withCaption('Counts');

        $attachment = Cards::renderTable($table);

        self::assertSame('Counts', $attachment['title']);
    }

    public function testFieldsRenderToAttachmentFields(): void
    {
        $fields = new Fields(new Field('env', 'prod'), new Field('region', 'eu'));

        $attachment = Cards::renderFields($fields);

        self::assertSame('env: prod' . "\n" . 'region: eu', $attachment['text']);
        self::assertSame([
            ['title' => 'env', 'value' => 'prod', 'short' => true],
            ['title' => 'region', 'value' => 'eu', 'short' => true],
        ], $attachment['fields']);
    }

    public function testCardRenderKeepsEveryChildWithoutLoss(): void
    {
        $card = Card::new('Deploy')
            ->withChildren(
                new Text('Pick a target'),
                new Table()->withHeaders(['Name', 'Count'])->row(['tags', '4']),
                new Fields(new Field('env', 'prod')),
            );

        $rendered = Cards::render($card);

        self::assertStringContainsString('Deploy', $rendered['text']);
        self::assertStringContainsString('Pick a target', $rendered['text']);
        self::assertStringContainsString('tags', $rendered['text']);
        self::assertStringContainsString('env: prod', $rendered['text']);
        self::assertCount(2, $rendered['attachments']);
    }

    public function testBlocksRenderStaticContentNatively(): void
    {
        $card = Card::new('Deploy')
            ->withChildren(
                new Text('Pick a target'),
                new Fields(new Field('env', 'prod')),
                new Divider(),
                new Image('https://example.com/shot.png', 'Screenshot'),
            );

        $blocks = Cards::renderBlocks($card);

        self::assertSame('section', $blocks[0]['type']);
        self::assertStringContainsString('Deploy', (string)$blocks[0]['text']['text']);
        self::assertSame('section', $blocks[1]['type']);
        self::assertSame('section', $blocks[2]['type']);
        self::assertSame('divider', $blocks[3]['type']);
        self::assertSame('image', $blocks[4]['type']);
        self::assertSame('https://example.com/shot.png', $blocks[4]['imageUrl']);
    }

    public function testBlocksRenderTableAsFencedFallback(): void
    {
        $card = Card::new()->withChildren(
            new Table()->withHeaders(['Name', 'Count'])->row(['tags', '4']),
        );

        $blocks = Cards::renderBlocks($card);

        self::assertCount(1, $blocks);
        self::assertSame('section', $blocks[0]['type']);
        self::assertStringContainsString('```', (string)$blocks[0]['text']['text']);
        self::assertStringContainsString('| Name | Count |', (string)$blocks[0]['text']['text']);
    }

    public function testBlocksRenderSubtitleAsContext(): void
    {
        $card = Card::new('Deploy')->withSubtitle('Pick one');

        $blocks = Cards::renderBlocks($card);

        self::assertSame('context', $blocks[1]['type']);
        self::assertSame('Pick one', $blocks[1]['elements'][0]['text']);
    }

    public function testBlocksSkipInteractiveControls(): void
    {
        $card = Card::new('Pick')->withChildren(
            new Section(new Link('Docs', 'https://example.com/docs')),
        );

        $blocks = Cards::renderBlocks($card);

        self::assertNotEmpty($blocks);
        self::assertSame('section', $blocks[1]['type']);
    }

    public function testActionsRenderAsNumberedReplyList(): void
    {
        $card = Card::new('Tools')->withChildren(
            Actions::new(Button::new('info')->withLabel('Get channel info'), Button::new('users')->withLabel('List users')),
        );

        $rendered = Cards::render($card);

        self::assertStringContainsString('Reply with a number:', $rendered['text']);
        self::assertStringContainsString('1. Get channel info', $rendered['text']);
        self::assertStringContainsString('2. List users', $rendered['text']);

        $blocks = Cards::renderBlocks($card);

        self::assertStringContainsString('1. Get channel info', (string)$blocks[1]['text']['text']);
    }
}
