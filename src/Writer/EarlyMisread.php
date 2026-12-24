<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;

/**
 * Whether a trial of authored leaf blocks (C2-W-088) misreads in a place that no later trial changes: a later one only
 * replaces blocks behind the top-level block that differs first, and those read without what follows them.
 *
 * @internal
 */
final class EarlyMisread
{
    private int $trials = 0;

    /**
     * @param \MarkupCarve\Carve\Writer\CompareSession $compare
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node $wanted The tree a trial has to read back as.
     */
    public function __construct(
        private readonly CompareSession $compare,
        private readonly NodeRead $read,
        private readonly Node $wanted,
    ) {
    }

    /**
     * Asked after each failed trial; the first, second, fourth and so on are looked at.
     *
     * @param string $trial
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read-back of the trial.
     * @param array<string, string> $left The blocks later trials replace, by path.
     */
    public function staysIn(string $trial, Document $read, array $left): bool
    {
        $this->trials++;
        // A definition can stand behind what refers to it.
        if (($this->trials & ($this->trials - 1)) !== 0 || str_contains($trial, ']:')) {
            return false;
        }
        $first = $this->first($read);
        foreach ($left as $path => $_) {
            if ((int)(explode('/', $path, 4)[2] ?? 0) <= $first) {
                return false;
            }
        }

        return true;
    }

    /**
     * The index of the first top-level block that differs.
     */
    private function first(Document $trial): int
    {
        $read = $this->read->childList($trial);
        foreach ($this->read->childList($this->wanted) as $at => $block) {
            if (!isset($read[$at]) || !$this->compare->readEquals($read[$at], $block)) {
                return $at;
            }
        }

        return count($read);
    }
}
