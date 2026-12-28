<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-006, C2-X-023: the extension sources (`CoreSources`) that the written text does not give back where they stand. A
 * comparison of the trees does not name them, since such a source can take the text behind it.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class UnreadSources
{
    /**
     * @var array<string, int> How often the text gives back each content.
     */
    private array $read = [];

    /**
     * @var array<string, int> How often the tree holds each content.
     */
    private array $wanted = [];

    /**
     * @var array<string, array{string, string}> The content and the leaf path of each source, by its path.
     */
    private array $sources = [];

    private readonly ReadonlyInput $input;

    public function __construct(private readonly NodeRead $nodes)
    {
        $this->input = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
    }

    /**
     * The loss of the first such source of each leaf, by path: it can take the text of those behind it.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function in(Document $tree, WriteResult $written, Document $readBack): array
    {
        $this->read = [];
        $this->wanted = [];
        $this->sources = [];
        $this->node($tree, '', '', false, true);
        if ($this->sources === []) {
            return [];
        }
        $this->node($readBack, '', '', false, false);

        $losses = [];
        foreach ($this->firstOfEachLeaf($written) as $path) {
            $losses[$path] = $this->loss($path);
        }

        return $losses;
    }

    public function loss(string $path): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('structure-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell an inline_extension node here',
            $path,
        );
    }

    /**
     * Another source with the content of a reported one can hide it, and a loss behind it follows from it. So a leaf with an
     * absent source gives the first of both.
     *
     * @return array<string, string>
     */
    private function firstOfEachLeaf(WriteResult $written): array
    {
        $absent = array_fill_keys($this->absent(), true);
        $reported = array_fill_keys($this->reported($written), true);
        $leaves = [];
        foreach ($absent ?: $reported as $path => $_) {
            $leaves[$this->sources[$path][1]] = true;
        }
        $first = [];
        foreach ($this->sources as $path => [, $leaf]) {
            if (isset($leaves[$leaf]) && (isset($absent[$path]) || isset($reported[$path]))) {
                $first[$leaf] ??= $path;
            }
        }

        return $first;
    }

    /**
     * The sources of the leaves with an unread one whose content the text gives back too few times, by leaf path.
     *
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $unread The result of `in()`.
     *
     * @return array<string, list<string>>
     */
    public function missing(array $unread): array
    {
        $missing = [];
        foreach ($unread as $path => $_) {
            $missing[$this->sources[$path][1]] = [];
        }
        foreach ($this->sources as $path => [$content, $leaf]) {
            if (isset($missing[$leaf]) && ($this->read[$content] ?? 0) < $this->wanted[$content]) {
                $missing[$leaf][] = $path;
            }
        }

        return $missing;
    }

    /**
     * @return array<string>
     */
    private function absent(): array
    {
        $paths = [];
        foreach ($this->sources as $path => [$content]) {
            if (!isset($this->read[$content])) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * The reported sources that the text gives back too few times. A lost sibling shifts the comparison, so a report
     * alone proves nothing.
     *
     * @return array<string>
     */
    private function reported(WriteResult $written): array
    {
        $paths = [];
        foreach ($written->diagnostics as $entry) {
            $content = $entry->code->value === 'structure-unspellable' ? $this->sources[$entry->path ?? ''][0] ?? null : null;
            if ($content !== null && ($this->read[$content] ?? 0) < $this->wanted[$content]) {
                $paths[] = (string)$entry->path;
            }
        }

        return $paths;
    }

    private function node(Node $node, string $path, string $leaf, bool $inCell, bool $supplied): void
    {
        $inCell = $inCell || $node instanceof TableCell;
        if ($node instanceof InlineExtension) {
            $this->count($node, $path, $leaf, $inCell, $supplied);
        }
        $isExtension = $node instanceof InlineExtension || $node instanceof BlockExtension;
        if ($isExtension && $node->source !== null) {
            return;
        }
        $fields = $this->nodes->fieldValues($node);
        unset($fields['extensions']);
        if ($isExtension && isset($fields['fallback'])) {
            $fields = ['fallback' => $fields['fallback']];
        }
        $leaf = $node instanceof InlineContent ? $leaf : $path;
        foreach ($fields as $field => $value) {
            $this->value($value, $path . '/' . $field, $leaf, $inCell, $supplied);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     * @param string $path
     * @param string $leaf
     * @param bool $inCell
     * @param bool $supplied
     */
    private function value(Node|array $value, string $path, string $leaf, bool $inCell, bool $supplied): void
    {
        if ($value instanceof Node) {
            $this->node($value, $path, $leaf, $inCell, $supplied);

            return;
        }
        foreach ($value as $at => $inner) {
            if ($inner instanceof Node || is_array($inner)) {
                $this->value($inner, $path . '/' . $at, $leaf, $inCell, $supplied);
            }
        }
    }

    /**
     * The attributes are written apart from the source, so they are no part of the content. The same content in a cell
     * has another spelling (C2-W-098). A name with a dot needs a fallback and a version (C2-A-122), so it gets the same ones
     * on both sides.
     */
    private function count(InlineExtension $node, string $path, string $leaf, bool $inCell, bool $supplied): void
    {
        $isNamespaced = str_contains($node->name, '.');
        $bare = $this->nodes->with($node, [
            ...array_fill_keys(['attrs', 'lang', 'dir', 'source'], null),
            'fallback' => $isNamespaced ? [] : null,
            'version' => $isNamespaced ? '1' : null,
        ]);
        $content = ($inCell ? 'cell ' : '') . TreeEquality::fingerprint($this->input->subtree($bare));
        if ($supplied) {
            $this->wanted[$content] = ($this->wanted[$content] ?? 0) + 1;
            if ($this->nodes->isCoreSource($node)) {
                $this->sources[$path] = [$content, $leaf];
            }
        } else {
            $this->read[$content] = ($this->read[$content] ?? 0) + 1;
        }
    }
}
