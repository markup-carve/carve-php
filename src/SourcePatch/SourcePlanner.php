<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\CarveLayoutError;
use MarkupCarve\Carve\Layout\LayoutErrorReason;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\Writer;

/**
 * Plans the edits of a changed tree on the source line islands of its top-level blocks (C2-T-066, C2-T-067).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class SourcePlanner
{
    /**
     * @var array<string, array{int, int}> The byte range of each layout path.
     */
    private array $ranges = [];

    /**
     * @var array<int, array<array-key, Json>>
     */
    private readonly array $baseChildren;

    /**
     * @var array<int, array<array-key, Json>>
     */
    private readonly array $targetChildren;

    /**
     * @param string $bytes
     * @param array<array-key, Json> $base The encoded snapshot tree.
     * @param array<array-key, Json> $target The encoded target tree.
     * @param \MarkupCarve\Carve\Ast\Generated\Document $targetTree The target tree `$target` encodes.
     * @param array<string, Json> $layout
     * @param \MarkupCarve\Carve\Generated\Options $options `extensions` for the writer.
     * @param \MarkupCarve\Carve\SourcePatch\TreeIdentity $identity
     * @param \MarkupCarve\Carve\SourcePatch\Utf8Units $units
     * @param \MarkupCarve\Carve\SourcePatch\NodeSlots $slots
     */
    public function __construct(
        private readonly string $bytes,
        private readonly array $base,
        private readonly array $target,
        private readonly Document $targetTree,
        private readonly array $layout,
        private readonly Options $options,
        private readonly TreeIdentity $identity,
        private readonly Utf8Units $units,
        private readonly NodeSlots $slots = new NodeSlots(),
    ) {
        foreach (is_array($layout['nodes'] ?? null) ? $layout['nodes'] : [] as $entry) {
            if (
                is_array($entry) && is_string($entry['path'] ?? null)
                && is_int($entry['startByte'] ?? null) && is_int($entry['endByte'] ?? null)
            ) {
                $this->ranges[$entry['path']] = [$entry['startByte'], $entry['endByte']];
            }
        }
        $this->baseChildren = $this->children($base);
        $this->targetChildren = $this->children($target);
    }

    /**
     * @return array<\MarkupCarve\Carve\SourcePatch\SourceEdit>|null The edits, or null when no safe islands exist.
     */
    public function edits(): ?array
    {
        if (count($this->baseChildren) !== count($this->targetChildren)) {
            return $this->singleStructuralEdit();
        }
        $edits = [];
        foreach (array_keys($this->targetChildren) as $index) {
            if ($this->same($index, $index)) {
                continue;
            }
            $edit = $this->blockEdit($index);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }

        return $edits;
    }

    /**
     * @param array<array-key, Json> $tree
     *
     * @return array<int, array<array-key, Json>>
     */
    private function children(array $tree): array
    {
        $children = $tree['children'] ?? [];

        return is_array($children) ? $this->slots->records($children) : [];
    }

    private function blockEdit(int $index): ?SourceEdit
    {
        [$first, $last] = $this->range($index);
        $written = $this->written($index);
        $ending = $this->islandEnding($first, $last);
        $replacement = match ($ending) {
            "\r\n" => str_replace("\n", "\r\n", $written),
            '' => (string)preg_replace('/\n$/D', '', $written),
            default => $written,
        };

        return $this->units->narrow(substr($this->bytes, $first, $last - $first), $replacement, $first);
    }

    private function same(int $baseIndex, int $targetIndex): bool
    {
        return TreeEquality::equal(
            $this->identity->free(['children' => [$this->baseChildren[$baseIndex]]] + $this->base),
            $this->identity->free(['children' => [$this->targetChildren[$targetIndex]]] + $this->target),
        );
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     *
     * @return array{int, int} The line island of a top-level block.
     */
    private function range(int $index): array
    {
        $path = '/children/' . $index;
        $entry = $this->ranges[$path] ?? null;
        if ($entry === null) {
            throw new CarveLayoutError($path, LayoutErrorReason::TreeMismatch, 'has no source range');
        }

        return $this->lineIsland($entry[0], $entry[1]);
    }

    /**
     * @throws \MarkupCarve\Carve\Writer\CarveWriteError
     */
    private function written(int $index): string
    {
        $isolated = $this->targetTree->withChildren([$this->targetTree->children[$index]])->withSrcByteLength(null)->withPos(null);
        $result = Writer::writeWithDiagnostics($isolated, null, (new OptionsConverter($this->options))->toFormatArray());
        $refused = Writer::refusing($result->diagnostics);
        if ($refused !== []) {
            throw new CarveWriteError($result->diagnostics);
        }

        return $result->source;
    }

    private function writtenBlock(int $index): string
    {
        $written = $this->written($index);

        return ($this->layout['lineEndings'] ?? null) === 'crlf' ? str_replace("\n", "\r\n", $written) : $written;
    }

    /**
     * @return array{int, int}
     */
    private function lineIsland(int $start, int $end): array
    {
        $first = $start;
        while ($first > 0 && $this->bytes[$first - 1] !== "\n") {
            $first--;
        }
        if ($first === 0 && str_starts_with($this->bytes, "\u{FEFF}")) {
            $first = 3;
        }
        $length = strlen($this->bytes);
        $last = $end;
        while ($last < $length && $this->bytes[$last] !== "\n") {
            $last++;
        }

        return [$first, $last < $length ? $last + 1 : $last];
    }

    private function islandEnding(int $first, int $last): string
    {
        for ($at = $first; $at < $last; $at++) {
            if ($this->bytes[$at] === "\n") {
                return $at > $first && $this->bytes[$at - 1] === "\r" ? "\r\n" : "\n";
            }
        }

        return '';
    }

    /**
     * @return array<\MarkupCarve\Carve\SourcePatch\SourceEdit>|null
     */
    private function singleStructuralEdit(): ?array
    {
        $before = count($this->baseChildren);
        $after = count($this->targetChildren);
        if (abs($before - $after) !== 1) {
            return null;
        }
        $shorter = min($before, $after);
        $gap = 0;
        while ($gap < $shorter && $this->same($gap, $gap)) {
            $gap++;
        }
        for ($at = $gap; $at < $shorter; $at++) {
            if (!$this->same($at + ($before > $after ? 1 : 0), $at + ($after > $before ? 1 : 0))) {
                return null;
            }
        }

        return $after > $before ? $this->insertion($gap, $before) : $this->deletion($gap, $before);
    }

    /**
     * @return array<\MarkupCarve\Carve\SourcePatch\SourceEdit>
     */
    private function insertion(int $gap, int $before): array
    {
        $length = strlen($this->bytes);
        $offset = $gap < $before ? $this->range($gap)[0] : $length;
        $separator = ($this->layout['lineEndings'] ?? null) === 'crlf' ? "\r\n" : "\n";
        $block = $this->writtenBlock($gap);
        $needsBreak = $length > 0 && $this->bytes[$length - 1] !== "\n";
        $replacement = match (true) {
            $gap < $before => $block . $separator,
            $before === 0 => $block,
            default => ($needsBreak ? $separator . $separator : $separator) . $block,
        };

        return [new SourceEdit($offset, $offset, $replacement)];
    }

    /**
     * @return array<\MarkupCarve\Carve\SourcePatch\SourceEdit>
     */
    private function deletion(int $gap, int $before): array
    {
        [$start, $end] = $this->range($gap);
        $first = $gap === $before - 1 && $gap > 0 ? $this->range($gap - 1)[1] : $start;
        $last = $gap < $before - 1 ? $this->range($gap + 1)[0] : $end;

        return [new SourceEdit($first, $last, '')];
    }
}
