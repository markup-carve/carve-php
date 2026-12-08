<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteReferenceAndAttributeChecks
{
    /**
     * The fields the attribute line-feed scan does not walk into.
     *
     * @var array<string, true>
     */
    private const UNSCANNED_FIELDS = ['attrs' => true, 'metadata' => true, 'data' => true, 'pos' => true, 'segments' => true];

    /**
     * C2-W-075: a temporary form can lose a reference node, so its read-back layout has no reference span. Align the
     * authored ranges with the candidate before testing verbatim texts in that case; a trial is kept only if the whole
     * tree reads back. Alignment has its own bounded edit distance (C2-W-133).
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, array{string, bool}> $verbatim
     * @param string $treePrint
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function alignedVerbatimReferences(
        WriteResult $written,
        array $verbatim,
        string $treePrint,
        ?Layout $layout,
        array $options,
    ): ?WriteResult {
        if (!$this->onlyRefused($written)) {
            return null;
        }
        $authored = $layout?->bytes();
        if ($authored === null) {
            return null;
        }
        [$ranges, $texts] = $this->authoredReferenceRanges($authored, $layout, $verbatim);
        if ($ranges === []) {
            return null;
        }
        $aligned = RepairAlignment::onto([
            'source' => $authored,
            'text' => [],
            'paths' => [],
            'nodes' => [],
            'ranges' => $ranges,
        ], $written->source);
        if ($aligned['ranges'] === []) {
            return null;
        }
        $spans = [];
        foreach ($aligned['ranges'] as $path => [$start, $end]) {
            if ($end <= $start || $end > strlen($written->source) || !isset($texts[$path])) {
                continue;
            }
            $spans[] = [$start, $end, $texts[$path], -1];
        }
        usort($spans, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        if ($spans === []) {
            return null;
        }
        $trial = $this->spliced($written->source, $spans);

        return $this->readsBack($trial, $treePrint, $options) ? new WriteResult($trial, []) : null;
    }

    /**
     * The contiguous authored reference ranges, including those a temporary form's parse cannot find.
     *
     * @param string $authored
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, array{string, bool}> $verbatim
     *
     * @return array{array<string, array{int, int}>, array<string, string>}
     */
    private function authoredReferenceRanges(string $authored, ?Layout $layout, array $verbatim): array
    {
        $ranges = [];
        $texts = [];
        foreach ($layout === null ? [] : $layout->nodes as $entry) {
            $path = $entry->path;
            $raw = $entry->rawRef;
            if (!isset($verbatim[$path]) || $raw === null || $entry->startByte === null) {
                continue;
            }
            $start = $entry->startByte + ($verbatim[$path][1] ? 1 : 0);
            if (substr($authored, $start, strlen($raw)) !== $raw) {
                continue;
            }
            $ranges[$path] = [$start, $start + strlen($raw)];
            $texts[$path] = $verbatim[$path][0];
        }

        return [$ranges, $texts];
    }

    /**
     * The verbatim texts each top-level block takes, by rounds that each parse the whole source once: all of a block's
     * texts where the block read back with them in `$read`, else one by one in document order.
     *
     * @param string $source
     * @param array<int, array{int, int, string, int}> $spans
     * @param array<mixed> $read The read-back with every verbatim text.
     * @param array<string, mixed> $trimmed
     * @param array<string, mixed> $options
     *
     * @return array<int, array{int, int, string, int}>
     */
    private function verbatimByBlock(string $source, array $spans, array $read, Node|array $trimmed, array $options): array
    {
        $children = $this->nodeRead->childList($trimmed);
        $reads = function (array $read, int $block) use ($children): bool {
            $readChildren = $this->nodeRead->childList($read);

            return count($readChildren) === count($children) && isset($readChildren[$block], $children[$block])
                && $this->nodeRead->equal($readChildren[$block], $children[$block]);
        };
        $byBlock = [];
        foreach ($spans as $span) {
            $byBlock[$span[3]][] = $span;
        }
        $taken = [];
        $open = [];
        foreach ($byBlock as $block => $list) {
            $together = $reads($read, $block);
            $taken[$block] = $together ? $list : [];
            if (!$together && count($list) > 1) {
                $open[$block] = 0;
            }
        }
        while ($open !== []) {
            $trial = $taken;
            foreach ($open as $block => $at) {
                $trial[$block][] = $byBlock[$block][$at];
            }
            $read = $this->readTree($this->spliced($source, array_merge(...array_values($trial))), $options);
            foreach ($open as $block => $at) {
                if ($reads($read, $block)) {
                    $taken[$block] = $trial[$block];
                }
                $open[$block] = $at + 1;
                if ($at + 1 >= min(count($byBlock[$block]), self::MAX_VERBATIM_TRIALS)) {
                    unset($open[$block]);
                }
            }
        }

        return array_merge(...array_values($taken));
    }

    /**
     * The trials of `withVerbatimReferences()` on the whole document, for an output whose blocks do not decide alone.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<int, array{int, int, string, int}> $spans
     * @param string $treePrint
     * @param array<string, mixed> $options
     */
    private function verbatimOneByOne(WriteResult $written, array $spans, string $treePrint, array $options): WriteResult
    {
        $taken = [];
        foreach (array_slice($spans, 0, self::MAX_VERBATIM_TRIALS) as $span) {
            $trial = [...$taken, $span];
            if ($this->readsBack($this->spliced($written->source, $trial), $treePrint, $options)) {
                $taken = $trial;
            }
        }

        return $taken === [] ? $written : new WriteResult($this->spliced($written->source, $taken), []);
    }

    /**
     * The tree `readsBack()` compares.
     *
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function readTree(string $source, array $options): array
    {
        return $this->compare->tree($this->compare->memoActive() && !isset($options['extensions'])
            ? $this->compare->read($source, $options)
            : $this->compare->unpositioned($source, $options));
    }

    /**
     * The byte span of each reference in the written source whose verbatim text differs from its spelling there, with
     * that text and the index of the top-level block that holds it, in document order. Inside a container a written line
     * carries its prefixes, so each later line of the verbatim text takes the prefix the spelling's line took.
     *
     * @param string $source
     * @param array<string, array{string, bool}> $verbatim
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     *
     * @return array<int, array{int, int, string, int}>
     */
    private function verbatimSpans(string $source, array $verbatim, Node|array $tree, ?Layout $layout, array $options): array
    {
        $found = $this->writtenReferences($source, $verbatim, $options);
        // A label break has no line in a one-line spelling, so it takes the continuation of the leaf (C2-W-024).
        $wrapped = array_keys(array_filter(
            $found,
            fn (array $at, string $path): bool => str_contains($verbatim[$path][0], "\n")
                && !str_contains(substr($source, $at[0], $at[1] - $at[0]), "\n"),
            ARRAY_FILTER_USE_BOTH,
        ));
        $continuations = $wrapped === [] ? [] : $this->continuations($tree, $layout, $options, $wrapped);
        $spans = [];
        foreach ($found as $path => [$start, $end, $spelled]) {
            $written = substr($source, $start, $end - $start);
            $out = $this->prefixedLike($verbatim[$path][0], $written, $spelled, $continuations[$path] ?? '');
            if ($out !== null && $out !== $written) {
                $spans[] = [$start, $end, $out, preg_match('#^/children/(\d+)#', $path, $block) === 1 ? (int)$block[1] : -1];
            }
        }
        usort($spans, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $spans;
    }

    /**
     * The byte span and the spelling without container prefixes of each reference with a verbatim text, by path.
     *
     * @param string $source
     * @param array<string, array{string, bool}> $verbatim
     * @param array<string, mixed> $options
     *
     * @return array<string, array{int, int, string}>
     */
    private function writtenReferences(string $source, array $verbatim, array $options): array
    {
        $parseOptions = isset($options['extensions']) ? ['extensions' => $options['extensions']] : [];
        $found = [];
        $entries = Engine::parseWithLayout($source, $parseOptions)->layout['nodes'] ?? null;
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $path = $entry['path'] ?? null;
            $spelled = $entry['rawRef'] ?? null;
            $start = $entry['startByte'] ?? null;
            $end = $entry['endByte'] ?? null;
            if (!is_string($path) || !isset($verbatim[$path]) || !is_string($spelled) || !is_int($start) || !is_int($end)) {
                continue;
            }
            $textStart = $start + ($verbatim[$path][1] ? 1 : 0);
            // A node span also includes attributes after the reference. Only its `rawRef` belongs to the verbatim
            // trial; leaving the attributes outside the splice keeps their canonical spelling (C2-W-075).
            $textEnd = $this->writtenReferenceEnd($source, $textStart, $end, $spelled);
            if ($textEnd !== null) {
                $found[$path] = [$textStart, $textEnd, $spelled];
            }
        }

        return $found;
    }

    /**
     * The end of `rawRef` inside a parsed node span, skipping prefixes on its later lines.
     */
    private function writtenReferenceEnd(string $source, int $start, int $end, string $raw): ?int
    {
        if (!str_contains($raw, "\n")) {
            $length = strlen($raw);

            return $start + $length <= $end && substr_compare($source, $raw, $start, $length) === 0
                ? $start + $length : null;
        }
        $at = $start;
        $lines = explode("\n", $raw);
        foreach ($lines as $index => $line) {
            if ($index > 0) {
                if (($source[$at] ?? null) !== "\n") {
                    return null;
                }
                $at++;
                $lineEnd = strpos($source, "\n", $at);
                $lineEnd = $lineEnd === false ? $end : min($lineEnd, $end);
                $found = strpos($source, $line, $at);
                if (
                    $found === false || $found + strlen($line) > $lineEnd
                    || preg_match('/^[ \t>]*$/D', substr($source, $at, $found - $at)) !== 1
                ) {
                    return null;
                }
                $at = $found;
            }
            $length = strlen($line);
            if ($at + $length > $end || substr($source, $at, $length) !== $line) {
                return null;
            }
            $at += $length;
        }

        return $at;
    }

    /**
     * The prefix the writer gives a later line of the leaf that holds each reference at `$paths`: a probe write of the
     * tree with a line break in each of those references' text, read off at the line behind that break.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string> $paths
     *
     * @return array<string, string>
     */
    private function continuations(Node|array $tree, ?Layout $layout, array $options, array $paths): array
    {
        $removed = [];
        $probe = LineEndBlanks::trimmed($tree, $this->tableFormats($layout, $options), $removed);
        $probeLayout = $this->withoutRawRefs($removed === [] ? $layout : LineEndBlanks::remapLayout($layout, $removed));
        $moved = $this->probeBlocks($probe, $probeLayout, $paths);
        // A mark that no text of the probe holds, so only the inserted one is found.
        $held = (string)json_encode($probe, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $base = 'qzx';
        while (str_contains($held, $base)) {
            $base .= 'q';
        }
        $marks = [];
        foreach ($paths as $at => $path) {
            $mark = $base . $at . 'x';
            $target = $moved($path);
            $probed = $target === null ? null : $this->probeAt($probe, explode('/', trim($target, '/')), $mark);
            if (is_array($probed)) {
                $probe = $probed;
                $marks[$path] = $mark;
            }
        }
        if ($marks === []) {
            return [];
        }
        // The prefix does not depend on escapes, so one plain write without the read-back rounds serves.
        $root = [];
        foreach ($probe as $name => $value) {
            if (is_string($name)) {
                $root[$name] = $value;
            }
        }
        $out = $this->writeInternal($root, $probeLayout, $options, null)->source;
        $prefixes = [];
        foreach ($marks as $path => $mark) {
            $at = strpos($out, $mark);
            if ($at === false) {
                continue;
            }
            $lineStart = strrpos(substr($out, 0, $at), "\n");
            $lineStart = $lineStart === false ? 0 : $lineStart + 1;
            $prefixes[$path] = substr($out, $lineStart, $at - $lineStart);
        }

        return $prefixes;
    }

    /**
     * Keeps only the top-level blocks that hold a path of `$paths`, so the probe stays small, and renumbers the layout to
     * match. The closure maps a path of the full tree to the probe, null for a dropped block.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $probe
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string> $paths
     *
     * @return \Closure(string): ?string
     */
    private function probeBlocks(Node|array &$probe, ?Layout &$layout, array $paths): Closure
    {
        $blocks = [];
        foreach ($paths as $path) {
            if (preg_match('#^/children/(\d+)/#', $path, $m) === 1) {
                $blocks[(int)$m[1]] = true;
            }
        }
        ksort($blocks);
        $renumber = array_flip(array_keys($blocks));
        $children = $this->nodeRead->childList($probe);
        $probe = $this->nodeRead->withChildren($probe, array_values(array_intersect_key($children, $renumber)));
        $moved = function (string $path) use ($renumber): ?string {
            if (preg_match('#^/children/(\d+)(/.*)?$#', $path, $m) !== 1) {
                return $path;
            }

            return isset($renumber[(int)$m[1]]) ? '/children/' . $renumber[(int)$m[1]] . ($m[2] ?? '') : null;
        };
        if ($layout !== null) {
            $nodes = [];
            foreach ($layout->nodes as $entry) {
                $path = $moved($entry->path);
                if ($path !== null) {
                    $nodes[] = $entry->withPath($path);
                }
            }
            $layout = $layout->withNodes($nodes);
        }

        return $moved;
    }

    /**
     * Gives the reference at `$parts` the text `x`, a soft break and `$mark`; an image becomes a link with that text.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param array<string> $parts
     * @param string $mark
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<mixed>|null The node so changed, null where no reference stood there.
     */
    private function probeAt(Node|array $node, array $parts, string $mark): Node|array|null
    {
        if ($parts === []) {
            $type = $this->nodeRead->kind($node);
            if (($type !== NodeType::Link && $type !== NodeType::Image) || !$this->nodeRead->has($node, 'key')) {
                return null;
            }
            if ($type === NodeType::Image) {
                $node = $this->nodeRead->fullReference($this->nodeRead->string($node, 'key'), $this->nodeRead->string($node, 'src') ?? '');
            }

            return $this->nodeRead->withChildren($node, [
                $this->nodeRead->text('x'),
                $this->nodeRead->softBreak(),
                $this->nodeRead->text($mark),
            ]);
        }
        $part = array_shift($parts);
        $next = $this->nodeRead->step($node, $part);
        $probed = $next === null ? null : $this->probeAt($next, $parts, $mark);

        return $probed === null ? null : $this->nodeRead->with($node, [$part => $probed]);
    }

    /**
     * `$text` with each later line behind the prefix the same line of the written reference carries before its line of
     * `$spelled`, the reference read without the container prefixes; the last prefix serves the lines past them, and
     * `$continuation` the lines past a one-line spelling. Null where the written lines are not those of `$spelled` behind
     * prefixes. The first line starts at the opening bracket, so it carries none.
     */
    private function prefixedLike(string $text, string $written, string $spelled, string $continuation): ?string
    {
        $lines = explode("\n", $written);
        $spelledLines = explode("\n", $spelled);
        if (count($lines) !== count($spelledLines)) {
            return null;
        }
        $prefixes = [];
        foreach ($lines as $k => $line) {
            $cut = strlen($line) - strlen($spelledLines[$k]);
            if ($cut < 0 || substr($line, $cut) !== $spelledLines[$k] || ($k === 0 && $cut !== 0)) {
                return null;
            }
            $prefixes[] = substr($line, 0, $cut);
        }
        if (count($prefixes) === 1) {
            $prefixes[] = $continuation;
        }
        $out = '';
        foreach (explode("\n", $text) as $k => $line) {
            $out .= $k === 0 ? $line : "\n" . $prefixes[min($k, count($prefixes) - 1)] . $line;
        }

        return $out;
    }

    /**
     * @param string $source
     * @param array<int, array{int, int, string, int}> $spans In document order.
     */
    private function spliced(string $source, array $spans): string
    {
        $out = '';
        $at = 0;
        foreach ($spans as [$start, $end, $text]) {
            // A reference in the text of another is already in that one's verbatim text.
            if ($start < $at) {
                continue;
            }
            $out .= substr($source, $at, $start - $at) . $text;
            $at = $end;
        }

        return $out . substr($source, $at);
    }

    /**
     * @param array<string, mixed> $tree
     */
    private function attributeValueFindings(Node|array $tree): AttributeValueFindings
    {
        $losses = [];
        $fallbackNodes = [];
        $decorative = false;
        foreach ($this->nodeRead->childList($tree) as $at => $child) {
            $this->findAttributeLineFeeds($child, '/children/' . $at, $losses, $fallbackNodes, $decorative);
        }

        return new AttributeValueFindings($losses, $fallbackNodes, $decorative);
    }

    /**
     * The tree as the read-back to compare with spells its attributes: the empty alt of a decorative image, and a
     * space for the line feed of a reported value.
     *
     * @phpstan-return ($tree is array ? array<string, DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Writer\AttributeValueFindings $findings
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue>
     */
    private function attributeValuesSpelled(Node|array $tree, AttributeValueFindings $findings): Node|array
    {
        $children = $this->nodeRead->childList($tree);
        $changed = false;
        foreach ($children as $at => $child) {
            $spelled = $findings->decorative ? $this->spelledDecorative($child) : null;
            $spelled = $findings->losses !== [] ? $this->spelledAttributeValues($spelled ?? $child) ?? $spelled : $spelled;
            if ($spelled !== null) {
                $children[$at] = $spelled;
                $changed = true;
            }
        }

        return $changed ? $this->nodeRead->withChildren($tree, $children) : $tree;
    }

    /**
     * A lost attribute field or node already has its report; do not add a value report under it.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param array<string, true> $fallbackNodes
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    private function withAttributeValueLosses(WriteResult $written, array $losses, array $fallbackNodes): WriteResult
    {
        if ($losses === []) {
            return $written;
        }
        $lostNodes = [];
        $lostFields = [];
        foreach ($written->diagnostics as $entry) {
            if ($entry->code === 'writer-refused') {
                return $written;
            }
            if (is_string($entry->path) && $entry->path !== '') {
                if ($entry->code === 'structure-unspellable') {
                    $lostNodes[$entry->path] = true;
                } elseif ($entry->code === 'field-unspellable') {
                    $lostFields[$entry->path] = true;
                }
            }
        }
        $uncovered = [];
        foreach ($losses as $loss) {
            $path = $loss->path ?? '';
            $attrsAt = strpos($path, '/attrs/keyValues/');
            if ($attrsAt === false) {
                $uncovered[] = $loss;

                continue;
            }
            $node = substr($path, 0, $attrsAt);
            if (isset($lostNodes[$node])) {
                continue;
            }
            if ($this->omittedByFallback($node, $path, $lostNodes, $fallbackNodes)) {
                continue;
            }
            if (!$this->attributeFieldLost($node, $path, $lostFields)) {
                $uncovered[] = $loss;
            }
        }

        return $uncovered === [] ? $written : new WriteResult($written->source, [...$written->diagnostics, ...$uncovered]);
    }

    /**
     * @param string $node
     * @param string $path
     * @param array<string, true> $lostFields
     */
    private function attributeFieldLost(string $node, string $path, array $lostFields): bool
    {
        $attrsPath = $node . '/attrs';
        while ($path !== $attrsPath && !isset($lostFields[$path])) {
            $slash = strrpos($path, '/');
            $path = $slash === false || $slash === 0 ? '' : substr($path, 0, $slash);
        }

        return isset($lostFields[$path]);
    }

    /**
     * @param string $node
     * @param string $path
     * @param array<string, true> $lostNodes
     * @param array<string, true> $fallbackNodes
     */
    private function omittedByFallback(string $node, string $path, array $lostNodes, array $fallbackNodes): bool
    {
        $ancestor = $node;
        while ($ancestor !== '') {
            if (
                isset($lostNodes[$ancestor], $fallbackNodes[$ancestor])
                && !str_starts_with($path, $ancestor . '/fallback/')
            ) {
                return true;
            }
            $slash = strrpos($ancestor, '/');
            $ancestor = $slash === false || $slash === 0 ? '' : substr($ancestor, 0, $slash);
        }

        return false;
    }

    /**
     * Whether a node holds a fallback list, is decorative, and has attributes, read by name as the scan asks per node.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return array{bool, bool, bool}
     */
    private function attributeScanFields(Node|array $node): array
    {
        $fields = $node instanceof Node
            ? [$node->fallback ?? null, $node->decorative ?? null, $node->attrs ?? null]
            : [$node['fallback'] ?? null, $node['decorative'] ?? null, $node['attrs'] ?? null];

        return [
            is_array($fields[0]) && ($fields[0] === [] || array_is_list($fields[0])),
            $fields[1] === true,
            $fields[2] !== null,
        ];
    }

    /**
     * C2-W-050: a value in a one-line attribute block takes one space per line feed.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param array<string, true> $fallbackNodes
     * @param bool $decorative
     */
    private function findAttributeLineFeeds(
        Node|array $node,
        string $path,
        array &$losses,
        array &$fallbackNodes,
        bool &$decorative,
    ): void {
        // A text leaf without attributes has no nested node or other field this scan can report.
        if ($node instanceof ReadonlyText && $node->attrs === null) {
            return;
        }
        [$fallback, $isDecorative, $attributed] = $this->attributeScanFields($node);
        if ($fallback) {
            $fallbackNodes[$path] = true;
        }
        $decorative = $decorative || $isDecorative;
        foreach ($attributed ? $this->nodeRead->keyValues($node) : [] as $at => $pair) {
            if (BraceBlock::isKey($pair[0]) && str_contains($pair[1], "\n")) {
                $losses[] = new Diagnostic(
                    'field-unspellable',
                    Severity::Warning,
                    Channel::RenderLoss,
                    'Carve source cannot spell an attribute value with a line feed',
                    $path . '/attrs/keyValues/' . $at . '/1',
                );
            }
        }
        $include = $this->nodeRead->is($node, NodeType::IncludeNode);
        $fields = $node instanceof Node ? $this->nodeRead->walkedFields($node) : $this->nodeRead->fieldValues($node);
        foreach ($fields as $slot => $value) {
            $slot = (string)$slot;
            if (isset(self::UNSCANNED_FIELDS[$slot]) || ($include && $slot === 'children')) {
                continue;
            }
            $step = strpbrk($slot, '~/') === false ? $slot : str_replace(['~', '/'], ['~0', '~1'], $slot);
            $this->findAttributeSlotLineFeeds($value, $path . '/' . $step, $losses, $fallbackNodes, $decorative);
        }
    }
}
