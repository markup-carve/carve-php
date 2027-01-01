<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * A cohesive part of the writer candidate rules.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait WriteCandidatePlans
{
    /**
     * An extension may spell its source from its layout, which a bare core write does not preserve.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function hasExtensionNode(Node $node): bool
    {
        if (in_array($this->nodeRead->kind($node), self::KINDS_BLOCK_EXTENSION_INLINE_EXTENSION, true)) {
            return true;
        }
        foreach ($this->nodeRead->childList($node) as $child) {
            if ($this->hasExtensionNode($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a bracketed leaf contains a link inside another link. Its surrounding text can pair across that link.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $inLink
     */
    private function hasNestedLink(Node $node, bool $inLink = false): bool
    {
        $link = $this->nodeRead->is($node, NodeType::Link);
        if ($link && $inLink) {
            return true;
        }
        foreach ($this->nodeRead->childList($node) as $child) {
            if ($this->hasNestedLink($child, $inLink || $link)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source of a bare candidate and its text and inline-node source positions for C2-W-088.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $tree A readonly tree, or a decoded one.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param bool $mark
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * }
     */
    public function bareCandidate(
        Node|array $tree,
        ?Layout $layout = null,
        array $options = [],
        array $escapes = [],
        bool $mark = true,
    ): array {
        $tree = (new WriterInput())->node($tree);
        if (!$mark) {
            $write = function () use ($tree, $layout, $options, $escapes): array {
                $trace = new RepairTrace($escapes, false);

                return [$trace->decode($this->writeInternal($tree, $layout, $options, $trace)->source), $this->bareRepaired];
            };

            return $this->remembered('decoded', [$tree, $layout, $options, $escapes], $write);
        }

        return $this->markedCandidate($tree, $layout, $options, $escapes, $this->bareSource($tree, $layout, $options, $escapes));
    }

    /**
     * A marked group candidate used only for its text and node ranges.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param array{string, bool}|null $known The bare source of these inputs and the repair flag its write left.
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     nodeTypes?: list<string>
     * }
     */
    public function rangeCandidate(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $escapes,
        ?array $known = null,
        ?ReadbackScope $scope = null,
    ): array {
        if ($known !== null) {
            [$bare, $this->bareRepaired] = $known;
        } else {
            $bare = $this->bareSource($tree, $layout, $options, $escapes, $scope);
        }
        do {
            $marker = "\x01" . bin2hex(random_bytes(6)) . "\x03";
        } while (str_contains($bare, $marker));
        $trace = new RepairTrace($escapes, true, $marker, false);
        $result = $this->writeInternal($tree, $layout, $options, $trace, $scope);

        return RepairAlignment::onto($trace->decode($result->source), $bare);
    }

    /**
     * The bare write of a group, with its ranges on request.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param array<string, array<int, true>> $escapes
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    public function groupCandidate(Node $tree, ?Layout $layout, array $options, array $escapes, ?ReadbackScope $scope): PendingRanges
    {
        [$bare, , $starts, $fragments] = $this->bareWrite($tree, $layout, $options, $escapes, $scope);
        $text = $this->text;
        $state = $text->writeState();
        $write = function () use ($bare, $tree, $layout, $options, $escapes, $scope, $text, $state) {
            // The rounds may have moved the write state on since the group was written.
            $now = $text->writeState();
            $outer = $text->group->suspend();
            $text->restoreWriteState($state);
            try {
                return $this->rangeCandidate($tree, $layout, $options, $escapes, [$bare, $this->bareRepaired], $scope);
            } finally {
                $text->restoreWriteState($now);
                $text->group->resume($outer);
            }
        };

        return new PendingRanges($bare, $starts, $fragments, $write);
    }

    /**
     * A bare write: its source, whether it took a branch of a group write, the paragraph starts, the cell fragments
     * and the glued paths.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param array<string, array<int, true>> $escapes
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     *
     * @return array{
     *     string, bool, array<string, array{int, int}>, \MarkupCarve\Carve\Writer\CellPairFragments|null,
     *     array<string, true>
     * }
     */
    private function bareWrite(Node $tree, ?Layout $layout, array $options, array $escapes, ?ReadbackScope $scope): array
    {
        $group = $this->text->group;
        $active = $group->active();
        $write = function () use ($tree, $layout, $options, $escapes, $active, $scope, $group): array {
            $trace = new RepairTrace($escapes, false);
            $source = $this->writeInternal($tree, $layout, $options, $trace, $scope)->source;
            $written = $active
                ? [$source, $group->diverged(), $trace->paragraphStarts, $trace->fragments, $group->noted()] : $source;

            return [$written, $trace->repaired];
        };
        $written = $this->remembered('bare', [$tree, $layout, $options, $escapes, $scope], $write);
        if (!is_array($written)) {
            return [$written, false, [], null, []];
        }
        // A kept group write takes its branches and notes its glue again.
        if ($written[1]) {
            $group->diverge();
        }
        foreach ($written[4] as $path => $_) {
            $group->note($path);
        }

        return $written;
    }

    /**
     * The `$bareRepaired` the writes so far left, null while the writes of a check are recorded.
     */
    public function repairFlag(): ?bool
    {
        return $this->captured === null ? $this->bareRepaired : null;
    }

    public function restoreRepairFlag(bool $flag): void
    {
        $this->bareRepaired = $flag;
    }

    /**
     * `bareCandidate()` of a bare source already written with these escapes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param string $bare
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * }
     */
    public function markedCandidate(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $escapes,
        string $bare,
        ?ReadbackScope $scope = null,
    ): array {
        $write = function () use ($tree, $layout, $options, $escapes, $bare, $scope): array {
            do {
                $marker = "\x01" . bin2hex(random_bytes(6)) . "\x03";
            } while (str_contains($bare, $marker));
            $trace = new RepairTrace($escapes, true, $marker);
            $result = $this->writeInternal($tree, $layout, $options, $trace, $scope);

            return [RepairAlignment::onto($trace->decode($result->source), $bare), $this->bareRepaired];
        };

        return $this->remembered('marked', [$tree, $layout, $options, $escapes, $bare, $scope], $write);
    }
}
