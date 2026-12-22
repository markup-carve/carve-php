<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-X-023, C2-W-117: without its matcher, the inline source of an extension reads back as the core inline extension of
 * the source name. The writer writes that node, so the read-back comparison finds it lost where the source is text. The
 * node keeps the source record, whose body the writer spells as it stands (C2-X-027) and no comparison reads.
 *
 * @internal
 */
final class CoreSources
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\InlineExtension|null> The core reading of each source text.
     */
    private array $readings = [];

    /**
     * @var array<string, bool> Whether each extension name of the tree stands in it only as core nodes.
     */
    private array $replaced = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\State $state Holds the definitions of the document.
     * @param \MarkupCarve\Carve\Writer\RegisteredMatchers $registered
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly State $state,
        private readonly RegisteredMatchers $registered,
    ) {
    }

    /**
     * Whether comparisons leave out the `source` of the node: a core extension reads back without one.
     */
    public static function hidesSource(InlineExtension $node): bool
    {
        return !str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR);
    }

    /**
     * `$tree` with each such extension as its core node, at the same path.
     */
    public function in(Document $tree): Document
    {
        $this->replaced = [];
        $rewriter = new ChildListRewriter(
            fn (array $nodes): array => array_map($this->core(...), $nodes),
            // A registered transform reads the slots of its node, so they stay as they are.
            enter: fn (Node $node): bool => !$this->isRegistered($node),
        );
        $core = $rewriter->document($tree);
        if ($core === $tree) {
            return $tree;
        }
        // A read-back without the extension has no declaration of it.
        $declared = array_values(array_filter(
            $tree->extensions ?? [],
            fn ($extension): bool => !$this->isReplaced($extension->name),
        ));

        return $core->withExtensions($declared === [] ? null : $declared);
    }

    /**
     * `$tree` with its core extensions as a parse gives them, for a check against the schema.
     */
    public static function withoutRecords(Document $tree): Document
    {
        $read = new NodeRead();

        return (new ChildListRewriter(static fn (array $nodes): array => array_map(
            static fn (Node $node): Node => $node instanceof InlineExtension && $node->source !== null && self::hidesSource($node)
                ? $read->without($node, 'source') : $node,
            $nodes,
        )))->document($tree);
    }

    private function core(Node $node): Node
    {
        if (!$node instanceof InlineExtension && !$node instanceof BlockExtension) {
            return $node;
        }
        $text = $node instanceof InlineExtension && !$this->isRegistered($node) ? $this->read->inlineSourceText($node) : null;
        if ($text !== null && !array_key_exists($text, $this->readings)) {
            $this->readings[$text] = ExtensionSource::coreInline($node, $text, $this->state);
        }
        $reading = $text === null ? null : $this->readings[$text];
        $this->replaced[$node->name] = $reading !== null && ($this->replaced[$node->name] ?? true);
        if ($reading === null) {
            return $node;
        }

        return new InlineExtension(
            children: $reading->children,
            name: $reading->name,
            attrs: $node->attrs,
            data: $node->data,
            pos: $node->pos,
            segments: $node->segments,
            metadata: $node->metadata,
            dir: $node->dir,
            lang: $node->lang,
            source: $node->source,
            id: $node->id,
        );
    }

    private function isReplaced(string $name): bool
    {
        return $this->replaced[$name] ?? false;
    }

    private function isRegistered(Node $node): bool
    {
        return ($node instanceof InlineExtension || $node instanceof BlockExtension) && $this->registered->has($node->name);
    }
}
