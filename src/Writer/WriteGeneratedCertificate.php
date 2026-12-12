<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Layout\Layout;

/**
 * Certifies the first source of an internally built tree before the writer starts its repair rounds.
 *
 * @internal
 */
trait WriteGeneratedCertificate
{
    /**
     * A lossless local source whose escape ownership is decided can be checked once, instead of doing the full repair.
     * Supplied trees keep the ordinary procedure.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult|null $early
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array{\MarkupCarve\Carve\Writer\WriteResult, array<string, array<int, true>>, bool,
     *     array<string, array<int, true>>, array<string, array<int, true>>, array<int, array{int, int, int, int, bool}>|null} $first
     * @param bool $risk
     */
    private function certifiedGeneratedWrite(
        ?WriteResult $early,
        Node $tree,
        ?Layout $layout,
        array $options,
        array $first,
        bool $risk,
    ): ?WriteResult {
        if ($early !== null) {
            return $early;
        }
        $result = $first[0];
        $undecided = $first[2];
        if ($this->readsSupplied || $risk || $undecided || $result->diagnostics !== []) {
            return null;
        }
        // A literal bracket pair or code run can read back even though a later writer round removes a redundant
        // escape. Let that round choose the canonical spelling.
        if (
            str_contains($result->source, '\\]\\[') || str_contains($result->source, '\\][')
            || preg_match('~\\\\`[A-Za-z0-9 ]+\\\\?`~', $result->source) === 1
        ) {
            return null;
        }

        return $this->readsBack($result->source, $this->trimmedPrint($tree, $layout, $options), $options)
            ? $result : null;
    }
}
