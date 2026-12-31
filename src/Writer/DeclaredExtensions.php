<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\NodeData;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-117: the extension list of a supplied document has no spelling. A declaration that a node or `data` of the tree
 * uses is no loss of its own: a parse with that extension declares it again, or the user has its own report (CC-8780). A
 * parse declares only such extensions, so the write of a parsed tree reports no list.
 *
 * @internal
 */
final class DeclaredExtensions
{
    private NodeRead $read;

    /**
     * The names whose `data` the writer leaves out without a report (`WriteLossAudit::rootDocumentLosses()`).
     *
     * @var list<string>
     */
    private const STANDARD = ['carve.source', 'carve.style', 'carve.annotation', 'carve.identity'];

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * `$written` with the loss of the list, where `$tree` has one.
     */
    public function with(Document $tree, WriteResult $written): WriteResult
    {
        return $this->isLost($tree)
            ? new WriteResult($written->source, EntryOrder::sort($tree, [$this->loss(), ...$written->diagnostics]))
            : $written;
    }

    /**
     * Whether `$tree` declares an extension that nothing in it uses.
     */
    public function isLost(Document $tree): bool
    {
        $open = [];
        foreach ($tree->extensions ?? [] as $declared) {
            // Only version 1 of `carve.range` is the standard one (C2-A-214).
            if ($declared->name !== 'carve.range' || $declared->version !== '1') {
                $open[$declared->name] = true;
            }
        }
        $open = array_diff_key($open, array_flip(self::STANDARD), $tree->data->items ?? []);
        if ($open === []) {
            return false;
        }
        // With the list the walk refuses a slot that no declaration names.
        foreach ((new NodeWalker($tree->withExtensions(null)))->all() as $node) {
            $open = array_diff_key($open, $this->used($node));
            if ($open === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int|string, true> The extension names that `$node` uses, as keys.
     */
    private function used(Node $node): array
    {
        $data = $this->read->field($node, 'data');
        $names = $data instanceof NodeData ? array_fill_keys(array_keys($data->items), true) : [];
        if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
            $names[$node->name] = true;
        }

        return $names;
    }

    private function loss(): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('field-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell the extensions field of a document node here',
            '/extensions',
        );
    }
}
