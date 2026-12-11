<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The result of the per-group Stage B repair.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WritePassesResult
{
    /**
     * The source of the rounds, or their result where a group lost a node or field.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param array<string, array<int>> $removed The trailing blanks the compare trimmed from the tree.
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, bool}|null $plainBare
     * @param array{string, array<int, array{int, int, int, int, bool}>, bool}|null $localForm The local write, its groups and
     *   whether it recorded every backslash it wrote.
     * @param array{string, array<int, GroupRange>, array<int, true>}|null $localSourceForm Proven groups in that write.
     */
    private function passesResult(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        ?string $parsed,
        array $removed = [],
        ?array $plainBare = null,
        ?array $localForm = null,
        ?array $localSourceForm = null,
    ): WriteResult|string {
        $losses = [];
        $form = null;
        if ($plainBare !== null && $removed === []) {
            // The bare form `localBareCandidate()` wrote for this tree, which the rounds would write again.
            [$bare, $ranges, $this->bareRepaired] = $plainBare;
            $form = [$bare, $ranges, null];
        }
        if ($localSourceForm !== null && $removed === []) {
            [$candidate, $candidateLost] = $this->passesRepair($tree, $layout, $options, $losses, null, $localSourceForm);
            if (
                !$candidateLost && ($candidate === $parsed
                || $this->readsBack($candidate, $this->trimmedPrint($tree, $layout, $options), $options))
            ) {
                return $candidate;
            }
            $losses = [];
        }
        [$repaired, $lost, $refused] = $this->passesRepair($tree, $layout, $options, $losses, null, $form, $localForm);
        if (!$lost) {
            return $repaired;
        }
        // C2-W-117: a node or field of a supplied tree that the compare of the rounds found unspellable is reported
        // where it is. With an authored source the refusal below keeps the authored fallback.
        if (!$refused && $parsed === null && $layout?->source === null && $this->comparableShape($tree)) {
            return new WriteResult($repaired, $this->lossDiagnostics($losses));
        }

        // carve-js `refuseRepair`: the group keeps the form of its last round and reports the loss.
        return $this->unrepaired($tree, new WriteResult($repaired, []), $options);
    }
}
