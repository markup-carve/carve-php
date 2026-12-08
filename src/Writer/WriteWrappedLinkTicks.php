<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * A literal mark on both sides of a heading link can make its escaped tick pair with a later bare tick. The authored
 * source shortcut cannot see the code kind that the heading's read-back round reports.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait WriteWrappedLinkTicks
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     *
     * @return array<string, string> The mark wrapping a link, by heading path.
     */
    private function wrappedHeadingLinkTickPaths(Node|array $tree): array
    {
        $paths = [];
        foreach ($this->leafPaths($tree, '') as $path => $leaf) {
            if (!$this->nodeRead->is($leaf, NodeType::Heading)) {
                continue;
            }
            $inlines = $this->nodeRead->childList($leaf);
            foreach ($inlines as $at => $inline) {
                if (!$this->nodeRead->is($inline, NodeType::Link)) {
                    continue;
                }
                $mark = $this->wrappedLinkTickAt($inlines, $at, $inline);
                if ($mark !== null) {
                    $paths[$path] = $mark;
                }
            }
        }

        return $paths;
    }

    /**
     * @param array<DecodedValue> $inlines
     * @param int $at
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $link
     */
    private function wrappedLinkTickAt(array $inlines, int $at, Node|array $link): ?string
    {
        $previous = $inlines[$at - 1] ?? null;
        $following = $inlines[$at + 1] ?? null;
        $before = $previous instanceof Node || is_array($previous) ? $this->nodeRead->string($previous, 'value') : null;
        $after = $following instanceof Node || is_array($following) ? $this->nodeRead->string($following, 'value') : null;
        if ($before === null || $after === null) {
            return null;
        }
        $mark = substr($before, -1);
        if (
            $mark === '' || !ctype_punct($mark) || $mark === '\\' || $mark === '`'
            || !str_starts_with($after, $mark) || !str_contains($after, '`')
        ) {
            return null;
        }

        return $this->linkHasLiteralTick($link) ? $mark : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $link
     */
    private function linkHasLiteralTick(Node|array $link): bool
    {
        foreach ($this->nodeRead->childList($link) as $child) {
            if (!$this->nodeRead->is($child, NodeType::Text)) {
                continue;
            }
            if (str_contains($this->nodeRead->string($child, 'value') ?? '', '`')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Takes the wrapped-link tick escape into a written source: the quick authored form where it applies, else the
     * corrected leaf of the canonical write.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param array<string, string> $paths
     */
    private function withWrappedLinkTicks(
        WriteResult $written,
        string $source,
        Node|array $tree,
        ?Layout $layout,
        array $options,
        array $paths,
    ): WriteResult {
        if ($paths === [] || $written->diagnostics !== []) {
            return $written;
        }
        $quick = rtrim($written->source, "\n") === rtrim($source, "\n")
            ? $this->quickWrappedLinkTick($written, $tree, $layout, $paths) : null;
        if ($quick !== null) {
            return $quick;
        }
        $canonical = $this->writeWithDiagnostics($tree, $layout?->withoutSource(), $options);

        return $this->recoverWrappedLinkTick($written, $canonical, $tree, $layout, $options, $paths);
    }

    /**
     * The common authored spelling has its unheld closer as the final text tick of the heading. Escaping that
     * literal tick changes no other inline or block; unusual spellings still use the kind rounds.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $authored
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, string> $paths
     */
    private function quickWrappedLinkTick(WriteResult $authored, Node|array $tree, ?Layout $layout, array $paths): ?WriteResult
    {
        $spans = $this->blockSpans($layout);
        $taken = [];
        foreach (array_keys($paths) as $path) {
            if (!isset($spans[$path])) {
                return null;
            }
            $inlines = $this->nodeRead->childList($this->nodeAt($tree, $path));
            $last = $inlines === [] ? null : $inlines[array_key_last($inlines)];
            if (
                !$this->nodeRead->is($last, NodeType::Text)
                || !str_ends_with($this->nodeRead->string($last, 'value') ?? '', '`')
            ) {
                return null;
            }
            [$start, $end] = $spans[$path];
            $block = substr($authored->source, $start, $end - $start);
            $at = strrpos($block, '`');
            if ($at === false || $at !== strlen($block) - 1) {
                return null;
            }
            $taken[$path] = $this->escapedCount($block, $at) % 2 === 0 ? substr_replace($block, '\\`', $at, 1) : $block;
        }

        return new WriteResult($this->withBlocks($authored->source, $spans, $taken), []);
    }

    /**
     * Keeps an authored fallback for other blocks while taking the corrected leaf from the kind rounds.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $authored
     * @param \MarkupCarve\Carve\Writer\WriteResult $candidate
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param array<string, string> $paths
     */
    private function recoverWrappedLinkTick(
        WriteResult $authored,
        WriteResult $candidate,
        Node|array $tree,
        ?Layout $layout,
        array $options,
        array $paths,
    ): WriteResult {
        $from = $this->blockSpans($this->compare->readWithLayout($candidate->source, $options)->layout);
        $to = $this->blockSpans($this->compare->readWithLayout($authored->source, $options)->layout);
        $taken = [];
        foreach ($paths as $path => $mark) {
            if (!isset($from[$path], $to[$path])) {
                return $authored;
            }
            $block = substr($candidate->source, $from[$path][0], $from[$path][1] - $from[$path][0]);
            if ($mark === '/') {
                $authoredBlock = substr($authored->source, $to[$path][0], $to[$path][1] - $to[$path][0]);
                $block = $this->takeTickEscapes($authoredBlock, $block);
                if ($block === null) {
                    return $authored;
                }
            }
            $taken[$path] = $block;
        }
        $trial = $this->withBlocks($authored->source, $to, $taken);

        return $this->readsBack($trial, $this->trimmedPrint($tree, $layout, $options), $options)
            ? new WriteResult($trial, []) : $authored;
    }

    /**
     * Copies only the candidate's new tick backslashes into an authored heading, keeping its other escapes.
     */
    private function takeTickEscapes(string $authored, string $candidate): ?string
    {
        $out = '';
        $start = 0;
        $authoredAt = 0;
        $candidateAt = 0;
        while (($authoredAt = strpos($authored, '`', $authoredAt)) !== false) {
            $candidateAt = strpos($candidate, '`', $candidateAt);
            if ($candidateAt === false) {
                return null;
            }
            if ($this->escapedCount($authored, $authoredAt) % 2 === 0 && $this->escapedCount($candidate, $candidateAt) % 2 === 1) {
                $out .= substr($authored, $start, $authoredAt - $start) . '\\';
                $start = $authoredAt;
            }
            $authoredAt++;
            $candidateAt++;
        }

        return strpos($candidate, '`', $candidateAt) === false ? $out . substr($authored, $start) : null;
    }

    /**
     * The number of backslashes directly before byte `$at` of `$text`.
     */
    private function escapedCount(string $text, int $at): int
    {
        $before = $at;
        while ($before > 0 && $text[$before - 1] === '\\') {
            $before--;
        }

        return $at - $before;
    }
}
