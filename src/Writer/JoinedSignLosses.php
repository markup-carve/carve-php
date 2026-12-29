<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: the signs of smart punctuation that read back as part of a text, each reported at its own path. The text beside
 * such a sign reads back itself, or as a part of a longer one, so its report does not name the sign.
 *
 * @internal
 */
final class JoinedSignLosses
{
    /**
     * @var array<string, true> The paths of the nodes with a loss of their own or of a field.
     */
    private array $lost = [];

    /**
     * @var array<string, true> The paths of the nodes with a structural loss.
     */
    private array $structural = [];

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $this->lost[$path] = true;
            if ($entry->code->value === 'structure-unspellable') {
                $this->structural[$path] = true;
            } else {
                $this->lost[substr($path, 0, (int)strrpos($path, '/'))] = true;
            }
        }
    }

    /**
     * The write with a report for each sign of `$tree` that `$readback` holds as text.
     */
    public function with(Document $tree, Document $readback): WriteResult
    {
        // The loss of the document stands for all of it.
        if ($this->lost === [] || isset($this->structural[''])) {
            return $this->written;
        }
        $children = $this->read->childList($tree);
        $read = $this->read->childList($readback);
        $reports = [];
        if (count($children) !== count($read)) {
            $reports = $this->reports($children, $read);
        } else {
            foreach ($children as $at => $child) {
                array_push($reports, ...$this->reports([$at => $child], [$read[$at]]));
            }
        }

        return $reports === [] ? $this->written
            : new WriteResult($this->written->source, [...$this->written->diagnostics, ...$reports]);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function reports(array $nodes, array $read): array
    {
        $supplied = (new CharacterRun($this->read, $this->structural))->add($nodes, '/children');
        if ($supplied->signs === [] || $supplied->full) {
            return [];
        }
        $other = (new CharacterRun($this->read))->add($read, '/children');
        $missing = $this->missing($supplied, $other);
        // The alignment is the costly step, so it waits for a sign that can be lost.
        if ($other->full || (max($missing) <= 0 && $this->holdsTexts($supplied, $other))) {
            return [];
        }
        $targets = (new AlignedRuns())->targets($supplied->codes, $other->codes) ?? [];
        $joined = [];
        $false = [];
        foreach ($targets as $at => $target) {
            $sign = $supplied->signAt[$at] ?? null;
            if ($sign !== null && ($other->kinds[$target] ?? null) === CharacterRun::TEXT) {
                $joined[$sign] = true;
            } elseif ($supplied->kinds[$at] === CharacterRun::TEXT && isset($other->signAt[$target])) {
                $false[$other->signAt[$target]] = true;
            }
        }
        if ($joined === []) {
            return [];
        }
        // A sign that a text reads back as is none of the tree, also where it could stand in for a lost one.
        foreach (array_keys($false) as $sign) {
            $kind = $other->signs[$sign][1]->kind->value;
            $missing[$kind] = ($missing[$kind] ?? 0) + 1;
        }
        $entries = new LossEntry();
        $reports = [];
        foreach (array_keys($joined) as $sign) {
            [$path, $node] = $supplied->signs[$sign];
            if ($path !== null && !isset($this->lost[$path]) && $missing[$node->kind->value]-- > 0) {
                $reports[] = $entries->node($node, $path);
            }
        }

        return $reports;
    }

    /**
     * How many signs of each kind `$read` holds too few of, beyond the reported ones.
     *
     * @param \MarkupCarve\Carve\Writer\CharacterRun $supplied
     * @param \MarkupCarve\Carve\Writer\CharacterRun $read
     *
     * @return non-empty-array<string, int>
     */
    private function missing(CharacterRun $supplied, CharacterRun $read): array
    {
        $missing = ['' => 0];
        foreach ($supplied->signs as [$path, $node]) {
            $kind = $node->kind->value;
            $missing[$kind] = ($missing[$kind] ?? 0) + ($path !== null && isset($this->lost[$path]) ? 0 : 1);
        }
        foreach ($read->signs as [, $node]) {
            $missing[$node->kind->value] = ($missing[$node->kind->value] ?? 0) - 1;
        }

        return $missing;
    }

    /**
     * Whether `$read` holds the value of each text of `$supplied`. Then no text reads back as a sign.
     */
    private function holdsTexts(CharacterRun $supplied, CharacterRun $read): bool
    {
        $held = [];
        foreach ($read->fields as [, $node]) {
            if ($node instanceof Text) {
                $held[$node->value] = ($held[$node->value] ?? 0) + 1;
            }
        }
        foreach ($supplied->fields as [, $node]) {
            if ($node instanceof Text) {
                $held[$node->value] = ($held[$node->value] ?? 0) - 1;
                if ($held[$node->value] < 0) {
                    return false;
                }
            }
        }

        return true;
    }
}
