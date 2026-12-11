<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * Per-pass state for fixes that need the full source or parsed tree.
 *
 * @internal
 */
final class FixSpecials
{
    /**
     * @var array<int, array{int, int, string}>|null
     */
    private ?array $plus = null;

    private ?SemanticNameFix $semantic = null;

    /**
     * @param string $source
     * @param array<string, true> $fixable
     */
    public function __construct(private string $source, private array $fixable)
    {
    }

    /**
     * @return array{int, int, string, string}|null
     */
    public function edit(Diagnostic $entry): ?array
    {
        $range = $entry->range;
        if ($entry->file !== null || $range === null || !isset($this->fixable[$entry->code->value])) {
            return null;
        }
        if ($entry->code->value === 'plus-attach') {
            $this->plus ??= (new PlusAttachFix())->edits($this->source);
            $edit = $this->plus[$range->startOffset] ?? null;

            return $edit === null ? null : [...$edit, 'plus-attach'];
        }
        $this->semantic ??= new SemanticNameFix($this->source);

        return $this->semantic->edit($range);
    }
}
