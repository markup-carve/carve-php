<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * The tables of a tree that the source holds, in order, and the definitions that its texts can meet.
 *
 * @internal
 */
final class TableList
{
    /**
     * The slots with no place in the source.
     *
     * @var array<string>
     */
    private const UNWRITTEN = ['longDescription', 'metadata', 'short'];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Table>
     */
    public array $tables = [];

    /**
     * @var array<\MarkupCarve\Carve\Ast\Node>
     */
    public array $definitions = [];

    /**
     * @var array<string, true>
     */
    private array $lost = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses The reports of the write. A lost extension is written
     *   as its fallback, any other one as its source.
     */
    public function __construct(private readonly NodeRead $read, Node $tree, array $losses = [])
    {
        $this->lost = array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $losses), true);
        $this->find($tree, '');
    }

    private function find(Node $node, string $path): void
    {
        if ($node instanceof Table) {
            $this->tables[$path] = $node;
        }
        $isBlock = $node instanceof BlockExtension;
        if ($node instanceof InlineExtension || $node instanceof IncludeNode || ($isBlock && !isset($this->lost[$path]))) {
            return;
        }
        $only = $isBlock ? 'fallback' : ($node instanceof Table ? 'caption' : null);
        foreach ($this->read->fieldValues($node) as $field => $value) {
            if (($only ?? $field) !== $field || in_array($field, self::UNWRITTEN, true)) {
                continue;
            }
            foreach ($value instanceof Node ? ['' => $value] : $value as $at => $child) {
                if (!$child instanceof Node) {
                    continue;
                }
                if (
                    $child instanceof LinkReferenceDefinition || $child instanceof Footnote || $child instanceof AbbreviationDef
                    || $child instanceof CitationDefinition || $child instanceof SnippetDefinition
                ) {
                    $this->definitions[] = $child;
                }
                if (!$this->read->holdsInlines($child->type())) {
                    $this->find($child, $path . '/' . $field . ($at === '' ? '' : '/' . $at));
                }
            }
        }
    }
}
