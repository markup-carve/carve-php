<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Output\Content;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\UrlPolicy;

/**
 * C2-X-033: what an extension renderer receives beside its node. The engine builds it for each call; a renderer returns
 * structured output (C2-X-083) and never HTML.
 */
final readonly class RenderHost
{
    /**
     * @internal The engine builds the host.
     *
     * @param \MarkupCarve\Carve\Extension\HostServices $services
     * @param \MarkupCarve\Carve\Option\Labels $labels The `labels` render option with its defaults (C2-H-125).
     * @param \MarkupCarve\Carve\Option\RenderProfile $profile
     * @param \MarkupCarve\Carve\Option\UrlPolicy $urlPolicy
     * @param \MarkupCarve\Carve\Option\RenderMode $mode C2-H-122.
     * @param bool $sourceLines The effective `sourceLines` render option.
     * @param int $blockDepth The indent of the current block in two-space units (C2-H-042).
     * @param bool $captioned The host writes the output inside the figure of a claimed code block's caption (C2-X-082).
     */
    public function __construct(
        private HostServices $services,
        public Labels $labels,
        public RenderProfile $profile,
        public UrlPolicy $urlPolicy,
        public RenderMode $mode,
        public bool $sourceLines,
        public int $blockDepth,
        public bool $captioned,
    ) {
    }

    /**
     * A block child list the core renders at `$depth` with all of its checks.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     * @param int $depth
     *
     * @return \MarkupCarve\Carve\Extension\Output\Content
     */
    public function blocks(array $nodes, int $depth = 0): Content
    {
        $this->refuseOther($nodes, BlockContent::class, 'blocks');

        return new Content($nodes, true, $depth);
    }

    /**
     * An inline child list the core renders with all of its checks.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return \MarkupCarve\Carve\Extension\Output\Content
     */
    public function inlines(array $nodes): Content
    {
        $this->refuseOther($nodes, InlineContent::class, 'inlines');

        return new Content($nodes, false);
    }

    /**
     * A host may hand any list despite the documented type; a node of the other kind is refused, not dropped.
     *
     * @param array<object> $nodes
     * @param class-string $kind
     * @param string $call
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function refuseOther(array $nodes, string $kind, string $call): void
    {
        foreach ($nodes as $at => $node) {
            if (!is_a($node, $kind)) {
                $type = $node instanceof Node ? $node->type()->value : $node::class;

                throw new CarveOptionError($call, sprintf('a %s node cannot render in %s()', $type, $call), below: '/' . $at);
            }
        }
    }

    /**
     * The plain text of nodes as C2-H-143 reads it.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return string
     */
    public function plainText(array $nodes): string
    {
        return $this->services->plainText($nodes);
    }

    /**
     * The attributes of an element for a node, in core writer order and filtered (C2-H-161, C2-H-162). `$mode` adds the
     * generated `data-source-line` of a block or gives only that line (C2-X-033); `$style` is a generated style
     * declaration merged with an authored `style`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\AttributeMode $mode
     * @param string|null $style
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public function attributes(Node $node, AttributeMode $mode = AttributeMode::Inline, ?string $style = null): array
    {
        return $this->services->attributes($node, $mode !== AttributeMode::Inline, $mode === AttributeMode::Bare, $style);
    }

    /**
     * C2-X-044: a generated id `<prefix>-<n>` that no id in use takes. With `$writtenSuffixes`, no id in use is the
     * returned id followed by any of them, and those ids are reserved too.
     *
     * @param string $prefix
     * @param array<string>|null $writtenSuffixes
     *
     * @return string
     */
    public function nextId(string $prefix, ?array $writtenSuffixes = null): string
    {
        return $this->services->nextId($prefix, $writtenSuffixes);
    }
}
