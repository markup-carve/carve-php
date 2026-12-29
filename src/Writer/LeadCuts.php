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
     * The path in the supplied tree of a path in the copy.
     *
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\PathTrail<string> $trail The supplied paths on the way to the last path.
     */
    private function suppliedPath(string $path, PathTrail $trail): string
    {
        [$supplied, $end] = $trail->at($path);
        foreach ($end === strlen($path) ? [] : explode('/', substr($path, $end + 1)) as $step) {
            $count = $this->counts[$supplied] ?? 0;
            $supplied .= '/' . ($count > 0 ? (int)$step + $count : $step);
            $end += 1 + strlen($step);
            $trail->add($path, $end, $supplied);
        }

        return $supplied;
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
        $trail = new PathTrail('');
        $locate = function (Diagnostic $entry) use ($trail): Diagnostic {
            $path = $entry->path === null ? null : $this->suppliedPath($entry->path, $trail);
            if ($path === $entry->path) {
                return $entry;
            }
            $code = new RecordCode($entry->code->value);

            return new Diagnostic($code, $entry->severity, $entry->channel, $entry->message, $path, $entry->range);
        };

        return new WriteResult($written->source, array_map($locate, $written->diagnostics));
    }
}
