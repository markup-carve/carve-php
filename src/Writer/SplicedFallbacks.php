<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-X-023: a fallback is written as core content, so its text is escaped and read back together with the content
 * around it. This gives the tree with the fallback in the place of each lost extension and without the nodes that are
 * written as nothing, and maps its paths back.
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
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> The losses of the replaced nodes, by path.
     */
    private array $replaced = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node> What the fallbacks that write nothing hold, by path. The loss of a
     * pair around one covers it in the spliced tree (C2-W-117).
     */
    private array $held = [];

    /**
     * @var array<string, bool> Whether an extension name stands in the tree beside its replaced nodes.
     */
    private array $names = [];

    /**
     * Whether the replaced nodes are those of `OmittedNodes`, which have no source form.
     */
    private bool $omits = false;

    /**
     * @var array<string, true> The replaced nodes that hold other nodes of `OmittedNodes`, by path.
     */
    private array $nests = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\CoreSources|null $cores Gives the fallbacks of the core nodes, which hold none.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly Document $tree,
        private readonly ?CoreSources $cores = null,
    ) {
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

        return $this->spliced($lost);
    }

    /**
     * The tree with the fallbacks of the core extensions at the paths of `$unread`, null where none has one.
     *
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $unread The loss of each, by path.
     */
    public function withoutUnread(array $unread): ?Document
    {
        return $unread === [] ? null : $this->spliced($unread);
    }

    /**
     * The tree without the nodes that no source holds, null where there is none or a parent cannot hold a fallback.
     *
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $omitted The loss of each, by path.
     */
    public function omitting(array $omitted): ?Document
    {
        $this->omits = true;
        $outer = null;
        // The losses are in document order, so one inside a node comes right behind it.
        foreach ($omitted as $path => $_) {
            if ($outer !== null && str_starts_with($path, $outer . '/')) {
                $this->nests[$outer] = true;
            }
            $outer = $path;
        }

        return $omitted === [] ? null : $this->spliced($omitted);
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $lost
     */
    private function spliced(array $lost): ?Document
    {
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
        $entries = array_values(array_filter($this->replaced));
        $paths = new SuppliedPaths(
            fn (string $supplied, string $at, string $step): ?string => $this->supplied[$at][(int)$step] ?? null,
        );
        foreach ($spliced->diagnostics as $entry) {
            $entries[] = $entry->path === null ? $entry : new Diagnostic(
                $entry->code,
                $entry->severity,
                $entry->channel,
                $entry->message,
                $paths->of($entry->path),
                $entry->range,
                $entry->file,
                $entry->foreignType,
                $entry->includedBy,
                $entry->sourceLine,
                $entry->fidelity,
                $entry->confidence,
            );
        }

        $known = array_column($entries, null, 'path');
        $state = new State([], false, false);
        foreach (array_diff_key($this->held, $known) as $path => $node) {
            $state->lose($path, $node->type()->value, null);
        }

        return new WriteResult($spliced->source, EntryOrder::sort($this->tree, [...$entries, ...$state->losses]));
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
            $lost = !isset($this->moved[$supplied]) && ($lost || array_key_exists($supplied, $this->replaced));
            $spliced = $this->moved[$supplied] ?? $spliced . '/' . $segment;
        }

        return $lost ? null : $spliced;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path The path in the supplied tree.
     * @param string $at The path in the spliced tree.
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $lost
     */
    private function node(Node $node, string $path, string $at, array $lost): Node
    {
        if ($node instanceof InlineExtension || $node instanceof BlockExtension) {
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
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $lost
     *
     * @return array<DecodedValue>
     */
    private function nodes(array $nodes, string $path, string $at, array $lost): array
    {
        $out = [];
        $supplied = [];
        foreach ($nodes as $key => $node) {
            $from = $path . '/' . $key;
            $fallback = $node instanceof Node && array_key_exists($from, $lost) ? $this->fallback($node) : null;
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
            if (!$this->omits && $node instanceof InlineExtension && $this->read->holdNothing($fallback)) {
                $this->held += (new HeldExtensions($this->read))->in($node, $from);
            }
            $below = $from . ($node instanceof SmallCaps || $node instanceof Section ? '/children' : '/fallback');
            $isNest = isset($this->nests[$from]);
            foreach ($this->unnested($fallback, $below, $lost) as $origin => $child) {
                $out[] = $isNest ? $this->node($child, $origin, $at . '/' . count($out), $lost) : $child;
                $supplied[] = $origin;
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
     * The nodes of a fallback by their supplied paths, with the content of the lost small caps in their place.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $lost
     *
     * @return iterable<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function unnested(array $nodes, string $path, array $lost): iterable
    {
        // A stack and not a generator in a generator, which would pass each node up through every level.
        $open = [[$nodes, $path, 0]];
        while ($open !== []) {
            [$list, $at, $next] = array_pop($open);
            for ($count = count($list); $next < $count; $next++) {
                $from = $at . '/' . $next;
                $node = $list[$next];
                if ($this->omits && ($node instanceof SmallCaps || $node instanceof Section) && array_key_exists($from, $lost)) {
                    $this->replaced[$from] = $lost[$from];
                    array_push($open, [$list, $at, $next + 1], [$this->read->childList($node), $from . '/children', 0]);

                    continue 2;
                }

                yield $from => $node;
            }
        }
    }

    /**
     * Whether nothing stands for the content of a paragraph. The report of its extensions covers it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Paragraph $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $lost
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
     * What stands for a lost node, null where the write reported it with its content in place. The report of an extension
     * covers its attributes.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function fallback(Node $node): ?array
    {
        if (!$node instanceof InlineExtension && !$node instanceof BlockExtension) {
            return $this->omits ? ($node instanceof SmallCaps || $node instanceof Section ? $this->read->childList($node) : []) : null;
        }
        $holder = $node->fallback === null && $node instanceof InlineExtension ? $this->cores?->suppliedOf($node) : $node;
        if ($holder?->fallback === null || (!$this->omits && ($node instanceof BlockExtension || $node->source === null))) {
            return null;
        }
        $this->names[$node->name] ??= false;

        return $this->read->nodes($holder, 'fallback');
    }
}
