<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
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

    private ?FenceLineOptionsFix $fence = null;

    /**
     * @param string $source
     * @param array<string, true> $fixable
     */
    public function __construct(private string $source, private array $fixable)
    {
    }

    /**
     * The edit of an entry whose rule needs that state, or null.
     *
     * @return array{0: int, 1: int, 2: string, 3: string, 4?: \MarkupCarve\Carve\Cli\FenceMove}|null
     */
    public function edit(Diagnostic $entry): ?array
    {
        $code = $entry->code->value;
        $range = $entry->range;
        if ($range === null) {
            return null;
        }
        if ($code === 'fence-title-syntax') {
            return $this->fence()->edit($this->source, $entry);
        }
        if (!isset($this->fixable[$code])) {
            return null;
        }
        if ($code === 'plus-attach') {
            $this->plus ??= (new PlusAttachFix())->edits($this->source);
            $edit = $this->plus[$range->startOffset] ?? null;

            return $edit === null ? null : [...$edit, 'plus-attach'];
        }
        if ($code !== 'deprecated-semantic-name-form') {
            return null;
        }
        $this->semantic ??= new SemanticNameFix($this->source);

        return $this->semantic->edit($range);
    }

    private function fence(): FenceLineOptionsFix
    {
        if ($this->fence === null) {
            $this->fence = new FenceLineOptionsFix();
            foreach ((new NodeWalker(Carve::parse($this->source)))->filter(CodeBlock::class) as $block) {
                if ($block instanceof CodeBlock && $block->pos !== null) {
                    $this->fence->addCodeBlock($block->pos->startOffset, $block->pos->endOffset, $block->attrs);
                }
            }
        }

        return $this->fence;
    }
}
