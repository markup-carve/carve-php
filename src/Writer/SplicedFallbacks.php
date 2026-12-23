<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-X-023: a fallback is written as core content, so its text is escaped and read back together with the content
 * around it. This gives the tree with the fallback in the place of each lost extension, and maps its paths back.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SplicedFallbacks
{
    /**
     * @var array<string, array<int, string>> The supplied path of each node of a changed list, by the path of the list.
     */
    private array $supplied = [];

    /**
     * @var array<string, string> The path in the spliced tree of each node of a changed list, by its supplied path.
     */
    private array $moved = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> The losses of the replaced extensions, by path.
     */
    private array $replaced = [];

    /**
     * @var array<string, bool> Whether an extension name stands in the tree beside its replaced nodes.
     */
    private array $names = [];

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
    }

    /**
     * The tree without the extensions that `$losses` name, null where they name none or a parent cannot hold a
     * fallback.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     */
    public function without(array $losses): ?Document
    {
        $lost = [];
        foreach ($losses as $entry) {
            if ($entry->code->value === 'structure-unspellable' && $entry->path !== null) {
                $lost[$entry->path] = $entry;
            }
        }
        try {
            $spliced = $this->node($this->tree, '', '', $lost);
        } catch (CarveNodeError|InvalidArgumentException) {
            // The parent cannot hold the fallback as its own content.
            return null;
        }
        if ($this->replaced === [] || !$spliced instanceof Document) {
            return null;
        }
        $kept = array_values(array_filter(
            $spliced->extensions ?? [],
            fn ($extension): bool => $this->names[$extension->name] ?? true,
        ));

        return $spliced->withExtensions($kept === [] ? null : $kept);
    }

    /**
     * The result of writing the spliced tree, reported at the paths of the supplied one.
     */
    public function restored(WriteResult $spliced): WriteResult
    {
        $entries = array_values($this->replaced);
        foreach ($spliced->diagnostics as $entry) {
            $entries[] = $entry->path === null ? $entry
                : new Diagnostic($entry->code, $entry->severity, $entry->channel, $entry->message, $this->suppliedPath($entry->path));
        }

        return new WriteResult($spliced->source, EntryOrder::sort($this->tree, $entries));
    }

    private function suppliedPath(string $path): string
    {
        $supplied = '';
        $at = '';
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $supplied = $this->supplied[$at][(int)$segment] ?? $supplied . '/' . $segment;
            $at .= '/' . $segment;
        }

        return $supplied;
    }

    /**
     * The path in the spliced tree, null for a replaced extension.
     */
    public function splicedPath(string $path): ?string
    {
        $supplied = '';
        $spliced = '';
        $lost = false;
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $supplied .= '/' . $segment;
            $lost = !isset($this->moved[$supplied]) && ($lost || isset($this->replaced[$supplied]));
            $spliced = $this->moved[$supplied] ?? $spliced . '/' . $segment;
        }

        return $lost ? null : $spliced;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path The path in the supplied tree.
     * @param string $at The path in the spliced tree.
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $lost
     */
    private function node(Node $node, string $path, string $at, array $lost): Node
    {
        if ($node instanceof InlineExtension) {
            $this->names[$node->name] = true;
        }
        if ($node instanceof Paragraph && $node->attrs === null && $this->isEmptied($node, $path, $lost)) {
            return $node;
        }
        $changes = [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            $below = '/' . $field;
            $changed = $value instanceof Node
                ? $this->node($value, $path . $below, $at . $below, $lost)
                : $this->nodes($value, $path . $below, $at . $below, $lost);
            if ($changed !== $value) {
                $changes[$field] = $changed;
            }
        }

        return $changes === [] ? $node : $this->read->with($node, $changes);
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param string $path
     * @param string $at
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $lost
     *
     * @return array<DecodedValue>
     */
    private function nodes(array $nodes, string $path, string $at, array $lost): array
    {
        $out = [];
        $supplied = [];
        foreach ($nodes as $key => $node) {
            $from = $path . '/' . $key;
            $fallback = $node instanceof Node && isset($lost[$from]) ? $this->fallback($node) : null;
            if ($fallback === null) {
                $to = $at . '/' . (is_int($key) ? count($out) : $key);
                $supplied[] = $from;
                $node = match (true) {
                    $node instanceof Node => $this->node($node, $from, $to, $lost),
                    is_array($node) => $this->nodes($node, $from, $to, $lost),
                    default => $node,
                };
                if (is_int($key)) {
                    $out[] = $node;
                } else {
                    $out[$key] = $node;
                }

                continue;
            }
            $this->replaced[$from] = $lost[$from];
            foreach ($fallback as $index => $child) {
                $below = $from . '/fallback/' . $index;
                $supplied[] = $below;
                $out[] = $this->node($child, $below, $at . '/' . count($out), $lost);
            }
        }
        if (count($out) !== count($nodes) || $out !== $nodes) {
            $this->supplied[$at] = $supplied;
            foreach ($supplied as $index => $from) {
                $this->moved[$from] = $at . '/' . $index;
            }
        }

        return $out;
    }

    /**
     * Whether nothing stands for the content of a paragraph. The report of its extensions covers it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Paragraph $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $lost
     */
    private function isEmptied(Paragraph $node, string $path, array $lost): bool
    {
        foreach ($node->children as $at => $child) {
            if (!isset($lost[$path . '/children/' . $at]) || !$child instanceof InlineExtension || $child->fallback !== []) {
                return false;
            }
        }
        foreach ($node->children as $child) {
            $this->names[$child->name] = true;
        }

        return true;
    }

    /**
     * The fallback that stands for a lost extension with a source form. The report of the extension covers its attributes.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function fallback(Node $node): ?array
    {
        if (!$node instanceof InlineExtension || $node->source === null || $node->fallback === null) {
            return null;
        }
        $this->names[$node->name] ??= false;

        return $this->read->nodes($node, 'fallback');
    }
}
