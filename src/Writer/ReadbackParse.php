<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Options;

/**
 * The parse of a source the writer reads back: the typed parse, or the engine parse where extensions are registered,
 * which the typed claim pass does not read for the writer yet.
 *
 * @internal
 */
final class ReadbackParse
{
    /**
     * @param array<mixed> $extensions The writer's `extensions` option.
     */
    public function __construct(private readonly array $extensions = [])
    {
    }

    public function tree(string $source, bool $positions = false): Document
    {
        if ($this->extensions !== []) {
            return TypedTree::fromInternal(
                Engine::parse($source, ['extensions' => $this->extensions], $positions),
                $positions ? $source : null,
            );
        }

        return (new TypedParse(Options::from([], ['parse', 'resolve'])))->parse($source, $positions)->tree;
    }

    /**
     * The source-layout record of the read-back (C2-L-001).
     */
    public function layout(string $source): Layout
    {
        if ($this->extensions !== []) {
            return (new LayoutDecoder())->layout(Engine::parseWithLayout($source, ['extensions' => $this->extensions])->layout);
        }

        return (new TypedParse(Options::from([], ['parse', 'resolve'])))->withLayout($source)->layout;
    }
}
