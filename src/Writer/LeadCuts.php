<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;

/**
 * The lists of a supplied tree that lost their first nodes in a copy, and the paths between the two trees.
 *
 * @internal
 */
final class LeadCuts
{
    /**
     * @var array<string, int> How many nodes each list lost, by the path of the list in the supplied tree.
     */
    private array $counts = [];

    public function add(string $list, int $count): void
    {
        if ($count > 0) {
            $this->counts[$list] = $count;
        }
    }

    /**
     * @return array<string, true> The paths of the nodes that the copy does not have.
     */
    public function removed(): array
    {
        $removed = [];
        foreach ($this->counts as $list => $count) {
            for ($at = 0; $at < $count; $at++) {
                $removed[$list . '/' . $at] = true;
            }
        }

        return $removed;
    }

    /**
     * The path in the supplied tree of a node behind a cut in the copy, null for one without a cut in front of it.
     */
    private function suppliedStep(string $supplied, string $step): ?string
    {
        $count = $this->counts[$supplied] ?? 0;

        return $count > 0 ? $supplied . '/' . ((int)$step + $count) : null;
    }

    /**
     * The path in the copy of a path in the supplied tree, null for a node that is not in the copy.
     */
    public function writtenPath(string $path): ?string
    {
        $supplied = '';
        $written = '';
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $count = $this->counts[$supplied] ?? 0;
            if ($count > 0 && (int)$step < $count) {
                return null;
            }
            $supplied .= '/' . $step;
            $written .= '/' . ($count > 0 ? (int)$step - $count : $step);
        }

        return $written;
    }

    /**
     * `$written` with its losses at the paths of the supplied tree.
     */
    public function located(WriteResult $written): WriteResult
    {
        if ($this->counts === []) {
            return $written;
        }
        $paths = new SuppliedPaths(fn (string $supplied, string $at, string $step): ?string => $this->suppliedStep($supplied, $step));
        $locate = function (Diagnostic $entry) use ($paths): Diagnostic {
            $path = $entry->path === null ? null : $paths->of($entry->path);
            if ($path === $entry->path) {
                return $entry;
            }
            $code = new RecordCode($entry->code->value);

            return new Diagnostic($code, $entry->severity, $entry->channel, $entry->message, $path, $entry->range);
        };

        return new WriteResult($written->source, array_map($locate, $written->diagnostics));
    }
}
