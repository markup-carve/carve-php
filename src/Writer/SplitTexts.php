<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\CitationLocator;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutWrap;

/**
 * C2-A-161, C2-W-091: adjacent texts are written as the one text they equal, at the place of the first of them.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SplitTexts
{
    /**
     * @var array<string, list<int>> The indexes of the texts that joined the one before them, by the path of their list.
     */
    private array $removed = [];

    /**
     * @var array<string, true> The supplied path of the first text of each joined run.
     */
    private array $joined = [];

    /**
     * @var array<string, array{string, int}> The path of the first text and the bytes in front, by the path of each other
     *   text of a joined run.
     */
    private array $places = [];

    /**
     * The path of the children of the last paragraph, heading or term.
     */
    private string $leaf = '';

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, true> $apart The runs that stay split, by the path of their first text.
     */
    public function __construct(private readonly NodeRead $read, private readonly array $apart = [])
    {
    }

    public function join(Document $tree): Document
    {
        $joined = $this->node($tree, '');

        return $joined instanceof Document ? $joined : $tree;
    }

    public function layout(?Layout $layout): ?Layout
    {
        if ($layout === null || $this->places === []) {
            return $layout;
        }
        $nodes = [];
        foreach ($layout->nodes as $entry) {
            $nodes[] = $entry->wraps === null ? $entry : $entry->withWraps(array_map(
                fn (LayoutWrap $wrap): LayoutWrap => $this->wrapAt($wrap, ...$this->places[$wrap->path] ?? [$wrap->path]),
                $entry->wraps,
            ));
        }

        return LineEndBlanks::remapLayout($layout->withNodes($nodes), $this->removed);
    }

    /**
     * `$written` with each loss at its place in the supplied tree.
     */
    public function supplied(WriteResult $written): WriteResult
    {
        return $written->diagnostics === [] || $this->removed === [] ? $written
            : new WriteResult($written->source, (new SuppliedLossPaths($this->removed))->losses($written->diagnostics));
    }

    /**
     * The joined runs that a loss of `supplied()` names.
     *
     * @return array<string, true>
     */
    public function named(WriteResult $written): array
    {
        $named = [];
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $named[$path] = true;
            $named[substr($path, 0, (int)strrpos($path, '/'))] = true;
        }

        return array_intersect_key($this->joined, $named);
    }

    /**
     * The same wrap in another child, that many bytes further.
     */
    private function wrapAt(LayoutWrap $wrap, string $path, int $behind = 0): LayoutWrap
    {
        return new LayoutWrap($wrap->line, $path, $wrap->offset + $behind, $wrap->row, $wrap->col);
    }

    private function node(Node $node, string $path): ?Node
    {
        if ($node instanceof Text) {
            return null;
        }
        $changes = [];
        if ($node instanceof Paragraph || $node instanceof Heading || $node instanceof DefinitionTerm) {
            $this->leaf = $path . '/children';
        }
        foreach ($this->read->fieldValues($node) as $field => $value) {
            $changed = $value instanceof Node
                ? $this->node($value, $path . '/' . $field) : $this->nodes($value, $path . '/' . $field);
            if ($changed !== null) {
                $changes[$field] = $changed;
            }
        }
        if ($node instanceof Citation && $node->locator !== null) {
            /** @var array<int, \MarkupCarve\Carve\Ast\InlineContent>|null $children */
            $children = $this->nodes($node->locator->children, $path . '/locator/children');
            if ($children !== null) {
                $changes['locator'] = new CitationLocator($children, $node->locator->label);
            }
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    /**
     * @param array<DecodedValue> $nodes Nodes, or lists of them.
     * @param string $path
     *
     * @return array<DecodedValue>|null Null where nothing changed.
     */
    private function nodes(array $nodes, string $path): ?array
    {
        $any = false;
        $run = [];
        foreach ($nodes as $at => $node) {
            if ($node instanceof Text && is_int($at) && !$this->read->hasAny($node, LineEndBlanks::KEEPING_FIELDS)) {
                $run[$at] = $node;

                continue;
            }
            $any = $this->joinRun($nodes, $run, $path) || $any;
            $run = [];
            $changed = match (true) {
                $node instanceof Node => $this->node($node, $path . '/' . $at),
                is_array($node) => $this->nodes($node, $path . '/' . $at),
                default => null,
            };
            if ($changed !== null) {
                $nodes[$at] = $changed;
                $any = true;
            }
        }
        $any = $this->joinRun($nodes, $run, $path) || $any;

        return match (true) {
            !$any => null,
            isset($this->removed[$path]) => array_values($nodes),
            default => $nodes,
        };
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Text> $run
     * @param string $path
     */
    private function joinRun(array &$nodes, array $run, string $path): bool
    {
        $before = (int)array_key_first($run) - 1;
        if ($this->leaf === $path && ($before < 0 || ($nodes[$before] ?? null) instanceof SoftBreak)) {
            $run = $this->withoutLeadingBlanks($run);
        }
        if (count($run) < 2) {
            return false;
        }
        $first = array_key_first($run);
        $value = implode('', array_map(static fn (Text $text): string => $text->value, $run));
        $at = $path . '/' . $first;
        // A control character is a loss of its own text.
        if (isset($this->apart[$at]) || preg_match('/\p{Cc}/u', $value) !== 0) {
            return false;
        }
        $nodes[$first] = $this->read->withValue($run[$first], $value);
        $behind = 0;
        foreach ($run as $gone => $text) {
            if ($gone !== $first) {
                unset($nodes[$gone]);
                $this->removed[$path][] = $gone;
                $this->places[$path . '/' . $gone] = [$at, $behind];
            }
            $behind += strlen($text->value);
        }
        $this->joined[$at] = true;

        return true;
    }

    /**
     * C2-W-088: a text of blanks that starts a line counts as absent, so it is no part of the text behind it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Text> $run
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node\Text>
     */
    private function withoutLeadingBlanks(array $run): array
    {
        foreach ($run as $at => $text) {
            if ($text->value === '' || trim($text->value, " \t") !== '') {
                break;
            }
            unset($run[$at]);
        }

        return $run;
    }
}
