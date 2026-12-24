<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Writer\Check\GroupPassMemo;
use MarkupCarve\Carve\Writer\Check\Node as CheckNode;
use MarkupCarve\Carve\Writer\Check\RoundGroupPasses;
use MarkupCarve\Carve\Writer\Check\TextLintEscapes;
use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * What the lint round (C2-W-146) of a supplied tree takes from the first write.
 *
 * @internal
 */
trait WriteLintRound
{
    // The group passes of a supplied tree, for the lint round over its read-back.
    private ?RoundGroupPasses $roundPasses = null;

    // The group passes no kept one stood in for; tests hold their number.
    public int $groupPassesRun = 0;

    /**
     * Whether the read-back of the written source can hold a request of C2-W-146, so that the round starts. Where the
     * source is known to read back as the tree, the texts of the tree decide it without that read-back.
     */
    private function entersLintRound(TextLintEscapes $lint, Node $tree, WriteResult $written, ?string $parsed, bool $extended): bool
    {
        if (!$lint->possible($written->source)) {
            return false;
        }
        $known = !$extended && ($parsed === null ? $this->provenReadback($tree, $written) : $parsed === $written->source);
        if ($known && !$lint->textMayAsk($written->source, $tree, $this->nodeRead)) {
            return false;
        }
        if ($this->roundPasses !== null) {
            $this->roundPasses->inRound = true;
        }

        return true;
    }

    /**
     * The memo of the group passes of one write; it keeps passes only where `plain` holds (no layout, no extensions and
     * no authored source) and there is no verbatim layout.
     */
    private function groupPassMemo(bool $plain, ReadbackScope $scope): GroupPassMemo
    {
        $plain = $plain && $this->verbatimLayout === null;
        $round = $plain && $this->coreSources === null && !$this->noteRetry && !$this->legacyRecovery
            ? $this->roundPasses?->in($scope) : null;

        return new GroupPassMemo($plain, $this->coreSources !== null, $round);
    }

    /**
     * Runs the Stage B pass of a group into `w`, or replays the pass `memo` kept for the same group, and returns the
     * lines `deferredKindRescue()` gives.
     *
     * @param \MarkupCarve\Carve\Writer\Check\GroupPassMemo $memo
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array{int, string, bool} $at The index of the group's first block, its bare form and whether it
     *   is written first.
     * @param string|null $authored
     * @param array{int|null, int|null} $span
     * @param bool $recoverGroups
     *
     * @return list<string>|null
     */
    private function passGroup(
        GroupPassMemo $memo,
        WriterState &$w,
        CheckNode $document,
        array $group,
        array $at,
        ?string $authored,
        array $span,
        bool $recoverGroups,
    ): ?array {
        [$index, $bare, $lead] = $at;
        $chars = $w->shared->chars;
        $rewritten = $w->shared->rewritten;
        $key = $memo->key($group, $lead, $index, strlen($bare));
        $roundKey = $recoverGroups ? null : $memo->round?->key($group, $lead, $index, $bare);
        if ($memo->replay($key, $w, $group) || $memo->round?->replay($roundKey, $w)) {
            return null;
        }
        $this->groupPassesRun++;
        $lines = $this->runGroup($w, $document, $group, [$index, $lead], $authored, $span, $recoverGroups);
        // `keepLocalGroup()` reads the place of a group with a loss, so that group is not kept.
        if (!$recoverGroups || $w->lost === []) {
            $memo->record($key, $w, $group, $chars, $rewritten);
            $memo->round?->record($roundKey, $w, $chars, $rewritten);
        }

        return $lines;
    }
}
