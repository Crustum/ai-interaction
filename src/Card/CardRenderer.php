<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Portable card renderer.
 *
 * @template TResult
 */
interface CardRenderer
{
    /**
     * Render a text block.
     *
     * @param \Crustum\AiInteraction\Card\Text $text Text element
     * @return TResult
     */
    public function renderText(Text $text): mixed;

    /**
     * Render an image.
     *
     * @param \Crustum\AiInteraction\Card\Image $image Image element
     * @return TResult
     */
    public function renderImage(Image $image): mixed;

    /**
     * Render a divider.
     *
     * @param \Crustum\AiInteraction\Card\Divider $divider Divider element
     * @return TResult
     */
    public function renderDivider(Divider $divider): mixed;

    /**
     * Render a link.
     *
     * @param \Crustum\AiInteraction\Card\Link $link Link element
     * @return TResult
     */
    public function renderLink(Link $link): mixed;

    /**
     * Render a field group.
     *
     * @param \Crustum\AiInteraction\Card\Fields $fields Fields element
     * @return TResult
     */
    public function renderFields(Fields $fields): mixed;

    /**
     * Render a table.
     *
     * @param \Crustum\AiInteraction\Card\Table $table Table element
     * @return TResult
     */
    public function renderTable(Table $table): mixed;

    /**
     * Render a section.
     *
     * @param \Crustum\AiInteraction\Card\Section $section Section element
     * @return TResult
     */
    public function renderSection(Section $section): mixed;

    /**
     * Render an action group.
     *
     * @param \Crustum\AiInteraction\Card\Actions $actions Actions element
     * @return TResult
     */
    public function renderActions(Actions $actions): mixed;
}
