<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-088: where Stage B leaves only a structural loss, the write is tried once more with the ordinary group repair,
 * and that write is kept when it has no loss (carve-js `recoverStructuralLoss`, write.ts).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteStructuralRecovery
{
    /**
     * @var array<string, true> The codes a recovery write may settle. A `fmt` write reports a lost node as a refusal.
     */
    private const RECOVERABLE_CODES = ['structure-unspellable' => true, 'writer-refused' => true];

    /**
     * Whether the write in progress is the recovery, whose groups skip Stage B.
     */
    private bool $legacyRecovery = false;

    /**
     * C2-W-134: the nearest source and the report.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree A readonly tree, or a decoded 2.0 tree.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout A layout record (`source-layout.md`).
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied False for the importer's own trees.
     */
    public function writeWithDiagnostics(
        Node|array $tree,
        ?Layout $layout = null,
        array $options = [],
        bool $readsSupplied = true,
    ): WriteResult {
        $written = $this->writeOnceWithDiagnostics($tree, $layout, $options, $readsSupplied);
        if ($this->legacyRecovery || !$this->onlyStructuralLoss($written)) {
            return $written;
        }
        $this->legacyRecovery = true;
        try {
            $recovered = $this->writeOnceWithDiagnostics($tree, $layout, $options, $readsSupplied);
        } finally {
            $this->legacyRecovery = false;
        }

        return $recovered->diagnostics === [] ? $recovered : $written;
    }

    private function onlyStructuralLoss(WriteResult $written): bool
    {
        if ($written->diagnostics === []) {
            return false;
        }
        foreach ($written->diagnostics as $entry) {
            if (!isset(self::RECOVERABLE_CODES[$entry->code->value])) {
                return false;
            }
        }

        return true;
    }
}
