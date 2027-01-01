<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The result of the per-group Stage B repair.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WritePassesResult
{
    /**
     * C2-W-088: use the already parsed source and the local writer's group certificate before another whole-document
     * candidate check. Groups outside the certificate still take their normal Stage B pass.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param string|null $parsed
     * @param array{string, array<int, GroupRange>, array<int, true>}|null $form
     */
    private function certifiedSourceResult(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        ?string $parsed,
        ?array $form,
    ): ?WriteResult {
        if ($form === null) {
            return null;
        }
        $canonical = $this->canonicalBraceGroups($options, $form);
        if ($canonical !== null) {
            return new WriteResult($canonical, []);
        }
        $result = $this->passesResult($tree, $layout, $options, $parsed, localSourceForm: $form);

        return is_string($result) ? new WriteResult($result, []) : null;
    }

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
     * @param bool|null $verified Whether the returned source is the exact source Stage B verified for its group.
     * @param bool $localLosses Whether the local write of a supplied tree reported losses.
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
        ?bool &$verified = null,
        bool $localLosses = false,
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
        $this->slotsRecovered = true;
        [$repaired, $lost, $refused, $authored, $verified] = $this->passesRepair(
            $tree,
            $layout,
            $options,
            $losses,
            null,
            $form,
            $localForm,
        );
        if (!$lost) {
            return $repaired;
        }
        // C2-W-088: the authored source of the leaves that failed comes before that of any other block, but behind the
        // verbatim reference texts (C2-W-075).
        if (
            $authored !== null && $this->tookOnlySlots() && $this->verbatimLayout === null && !$refused
            && $this->readsBack($authored, $this->trimmedPrint($tree, $layout, $options), $options)
        ) {
            return $authored;
        }
        // C2-W-117: a node or field of a supplied tree that the compare of the rounds found unspellable is reported
        // where it is. With an authored source the refusal below keeps the authored fallback, except where the local
        // write lost content already: the tree was changed there, so its source is no fallback.
        $named = $layout?->source === null || ($localLosses && $losses !== []);
        if (!$refused && $parsed === null && $named && $this->comparableShape($tree)) {
            return new WriteResult($repaired, $this->lossDiagnostics($losses));
        }

        // carve-js `refuseRepair`: the group keeps the form of its last round and reports the loss.
        return $this->unrepaired($tree, new WriteResult($repaired, []), $options);
    }

    private function tookOnlySlots(): bool
    {
        return $this->slotsRecovered;
    }
}
