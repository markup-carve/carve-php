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

    /**
     * C2-H-143: the plain text of inlines as the render writes it, with the source of smart punctuation while
     * `smartTypography` is off.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function writtenText(array $nodes): string;

    /**
     * C2-H-215: whether the node is the element of a snippet copy under `roundtrip`, or the span that
     * holds a copy for the language of its definition.
     */
    public function holdsSnippet(Node $node): bool;

    /**
     * Reports that the renderer of `$name` writes the core output of its node, for the reason at `$at`.
     */
    public function reportCoreOutput(string $name, Node $at, string $message): void;
}
