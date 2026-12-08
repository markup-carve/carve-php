<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * The engine side of a `RenderHost`: each render path implements it over its own state.
 *
 * @internal
 */
interface HostServices
{
    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function plainText(array $nodes): string;

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $block
     * @param bool $bare
     * @param string|null $style
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public function attributes(Node $node, bool $block, bool $bare, ?string $style): array;

    /**
     * @param string $prefix
     * @param array<string>|null $writtenSuffixes
     */
    public function nextId(string $prefix, ?array $writtenSuffixes): string;
}
