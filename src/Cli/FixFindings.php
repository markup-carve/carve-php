<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\PreparedLint;

/**
 * A source of the fix pass and the lint findings in it. A finding of an included file is not counted: its range is
 * local to that file.
 *
 * @internal
 */
final class FixFindings
{
    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public readonly array $entries;

    /**
     * @var array<string, int>|null
     */
    private ?array $counts = null;

    /**
     * @var non-empty-list<int>|null
     */
    private ?array $lineStarts = null;

    private readonly PreparedLint $prepared;

    private ?FixReferences $references = null;

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Options $options
     * @param \MarkupCarve\Carve\Options $includes The parse options of a source with includes.
     */
    public function __construct(public readonly string $source, TypedOptions $options, private readonly TypedOptions $includes)
    {
        $this->prepared = Carve::prepareLint($source, $options);
        $this->entries = array_values(array_filter(
            Carve::lint($this->prepared),
            static fn (Diagnostic $entry): bool => $entry->file === null,
        ));
    }

    public function has(string $code): bool
    {
        return isset($this->counts()[$code]);
    }

    /**
     * Whether a finding of the rule that has a fix stands outside the text that no fix may touch.
     */
    public function hasOutside(string $code, FixKeptText $kept): bool
    {
        $marks = new FixBareMarks();
        foreach ($this->has($code) ? $this->entries : [] as $entry) {
            if (
                $entry->code->value === $code && !$marks->isBesideWord($this->source, $entry)
                && ($entry->range === null || !$kept->meets($code, $entry->range))
            ) {
                return true;
            }
        }

        return false;
    }

    public function document(): Document
    {
        return $this->prepared->document();
    }

    public function references(): FixReferences
    {
        return $this->references ??= new FixReferences(
            $this->includes->includes !== null && str_contains($this->source, '{{ ')
                ? Carve::parse($this->source, $this->includes)
                : $this->document(),
            $this->source,
        );
    }

    /**
     * The sites of the findings a fix added, or null where it added none.
     *
     * @param self $before
     * @param array<string, true> $allowed Codes that may be reported more often than before.
     *
     * @return list<\MarkupCarve\Carve\Cli\FixSite>|null
     */
    public function addedSites(self $before, array $allowed): ?array
    {
        $was = $before->counts();
        $added = array_filter(
            array_diff_key($this->counts(), $allowed),
            static fn (int $count, string $code): bool => $count > ($was[$code] ?? 0),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($added === []) {
            return null;
        }
        $lines = $before->byLine($added);
        $sites = [];
        foreach ($this->byLine($added) as $key => $found) {
            if (count($found) > count($lines[$key] ?? [])) {
                array_push($sites, ...$found);
            }
        }

        return $sites;
    }

    public function site(int $offset, string $key = ''): FixSite
    {
        $starts = $this->lineStarts();
        $low = 0;
        $high = count($starts);
        while ($low + 1 < $high) {
            $middle = intdiv($low + $high, 2);
            if ($starts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return new FixSite($low + 1, $offset - $starts[$low], $key);
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return $this->counts ??= array_count_values(array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            $this->entries,
        ));
    }

    /**
     * @param array<string, int> $codes
     *
     * @return array<string, non-empty-list<\MarkupCarve\Carve\Cli\FixSite>> By code and line.
     */
    private function byLine(array $codes): array
    {
        $sites = [];
        foreach ($this->entries as $entry) {
            if ($entry->range === null || !isset($codes[$entry->code->value])) {
                continue;
            }
            $site = $this->site($entry->range->startOffset);
            $sites[$entry->code->value . ':' . $site->line][] = $site;
        }

        return $sites;
    }

    /**
     * @return non-empty-list<int>
     */
    private function lineStarts(): array
    {
        if ($this->lineStarts === null) {
            $starts = [0];
            for ($at = strpos($this->source, "\n"); $at !== false; $at = strpos($this->source, "\n", $at + 1)) {
                $starts[] = $at + 1;
            }
            $this->lineStarts = $starts;
        }

        return $this->lineStarts;
    }
}
