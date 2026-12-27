<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

/**
 * C2-W-117: the inline nodes of a tree that a write loses without a report.
 *
 * @internal
 */
final class SilentLosses
{
    /**
     * @var array<string, true> The paths of the nodes with a report.
     */
    private array $reported = [];

    /**
     * @var array<string, true> The paths of the nodes with a report below them. They can read back with other content.
     */
    private array $changed = [];

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(array $diagnostics)
    {
        foreach ($diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                $this->reported[$path] = true;
            }
            for ($at = $path; $at !== '' && !isset($this->changed[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $this->changed[$at] = true;
            }
        }
    }

    /**
     * How many nodes of the leaf `$held` have no report and do not stand in the leaf `$back`. One that can read back with
     * other content takes any node of its type that no other one takes.
     */
    public function in(WrittenLeaf $held, WrittenLeaf $back): int
    {
        $left = array_count_values($back->nodes);
        $lost = 0;
        $changed = [];
        foreach (array_diff_key($held->nodes, $this->reported) as $path => $node) {
            if (($left[$node] ?? 0) > 0) {
                $left[$node]--;
            } elseif (isset($this->changed[$path])) {
                $changed[] = $this->typeOf($node);
            } else {
                $lost++;
            }
        }
        $types = [];
        foreach ($changed === [] ? [] : $left as $node => $count) {
            $type = $this->typeOf((string)$node);
            $types[$type] = ($types[$type] ?? 0) + $count;
        }
        foreach (array_count_values($changed) as $type => $count) {
            $lost += max(0, $count - ($types[$type] ?? 0));
        }

        return $lost;
    }

    private function typeOf(string $node): string
    {
        return substr($node, 0, (int)strpos($node, ' '));
    }
}
