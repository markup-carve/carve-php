<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use WeakMap;

/**
 * C2-X-023: the source form of a block extension reads back as its core block. For a comparison of the document, that block
 * stands for the extension; `ExtensionSource` checks and reports the source form itself.
 *
 * @internal
 */
final class ReadExtensions
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node> The block read for each extension.
     */
    private WeakMap $blocks;

    /**
     * @var list<array{\MarkupCarve\Carve\Ast\Node, int}> Each named block of the read-back in document order, with the index
     *   behind the blocks in it.
     */
    private array $named = [];

    /**
     * @var array<string, list<int>> The indexes in `$named` by name.
     */
    private array $places = [];

    /**
     * @var array<string, int> The first place of each name that is not passed.
     */
    private array $passed = [];

    private int $next = 0;

    /**
     * @var array<string, true> The paths of the nodes that the write reports as lost.
     */
    private array $lost = [];

    private ?State $probe = null;

    public function __construct(private readonly NodeRead $read)
    {
        $this->blocks = new WeakMap();
    }

    /**
     * `$tree` with the block that `$back` holds for each extension with a source. An extension without one, or one that is
     * written as its fallback, stays, and so compares as lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Ast\Node $back
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports of the write.
     */
    public function in(Document $tree, Node $back, array $entries): Document
    {
        foreach ($entries as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
        $this->collect($back);
        $this->pair($tree, '');

        return count($this->blocks) === 0 ? $tree
            : (new ChildListRewriter($this->replaced(...), enter: static fn (Node $node): bool => !$node instanceof BlockExtension))
                ->document($tree);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function replaced(array $nodes): array
    {
        return array_map(fn (Node $node): Node => $this->blocks[$node] ?? $node, $nodes);
    }

    private function collect(Node $node): void
    {
        $name = $this->name($node);
        $at = count($this->named);
        if ($name !== null) {
            $this->named[] = [$node, 0];
            $this->places[$name][] = $at;
        }
        foreach ($this->read->childList($node) as $child) {
            $this->collect($child);
        }
        if ($name !== null) {
            $this->named[$at][1] = count($this->named);
        }
    }

    private function pair(Node $node, string $path): void
    {
        if ($node instanceof BlockExtension && $this->isRefused($node, $path)) {
            foreach ($this->read->nodes($node, 'fallback') ?? [] as $at => $block) {
                $this->pair($block, "{$path}/fallback/{$at}");
            }

            return;
        }
        $name = $this->name($node);
        $found = $name === null ? null : $this->find($name);
        if ($found !== null) {
            [$block, $behind] = $this->named[$found];
            $this->next = $found + 1;
            if ($node instanceof BlockExtension) {
                $this->blocks[$node] = $block;
                $this->next = $behind;
            }
        }
        if ($node instanceof BlockExtension) {
            return;
        }
        foreach ($this->read->childList($node) as $at => $child) {
            $this->pair($child, "{$path}/children/{$at}");
        }
    }

    /**
     * Whether the source form of an extension does not read back (C2-X-023). A report alone can also name an extension that
     * another lost block moved.
     */
    private function isRefused(BlockExtension $node, string $path): bool
    {
        if (!isset($this->lost[$path])) {
            return false;
        }
        $text = new TextWriteContext();
        $this->probe ??= new State([], false, false, $text, new CompareSession($text));
        (new Blocks($this->probe))->blocks([$node], $path, '');
        foreach ($this->probe->losses as $entry) {
            if ($entry->code->value === 'structure-unspellable' && $entry->path === $path . '/0') {
                return true;
            }
        }

        return false;
    }

    private function find(string $name): ?int
    {
        $places = $this->places[$name] ?? [];
        $at = $this->passed[$name] ?? 0;
        while (isset($places[$at]) && $places[$at] < $this->next) {
            $at++;
        }
        $this->passed[$name] = $at;

        return $places[$at] ?? null;
    }

    /**
     * The name that the source of a block gives, null for a block without one.
     */
    private function name(Node $node): ?string
    {
        return match (true) {
            $node instanceof BlockExtension => $node->source?->name,
            $node instanceof CodeBlock => $node->syntax,
            $node instanceof LeafExtension => $node->name,
            $node instanceof Admonition, $node instanceof Directive => $node->kind->value,
            $node instanceof Div => $this->read->classes($node)[0] ?? null,
            default => null,
        };
    }
}
