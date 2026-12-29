<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: the signs of smart punctuation that read back as part of a text or of another sign, each reported at its own
 * path. The text beside such a sign reads back itself, or as a part of a longer one, so its report does not name the sign.
 *
 * @internal
 */
final class JoinedSignLosses
{
    /**
     * @var array<string, true> The paths of the nodes with a structural loss. A sign that lost only its attributes is none.
     */
    private array $lost = [];

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    /**
     * The write with a report for each sign of `$tree` that `$readback` does not hold as itself.
     */
    public function with(Document $tree, Document $readback): WriteResult
    {
        // The loss of the document stands for all of it.
        if ($this->written->diagnostics === [] || isset($this->lost[''])) {
            return $this->written;
        }
        $reports = $this->inBlocks($this->read->childList($tree), $this->read->childList($readback), '/children');

        return $reports === [] ? $this->written
            : new WriteResult($this->written->source, [...$this->written->diagnostics, ...$reports]);
    }

    /**
     * The blocks of a list are compared one by one where as many read back, so that the alignment stays short.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     * @param string $path The path of the list.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function inBlocks(array $nodes, array $read, string $path): array
    {
        if (count($nodes) !== count($read)) {
            return $this->reports($nodes, $read, $path);
        }
        $reports = [];
        foreach ($nodes as $at => $node) {
            $found = $node instanceof BlockQuote && $read[$at] instanceof BlockQuote && $node->caption === null
                ? $this->inBlocks($this->read->childList($node), $this->read->childList($read[$at]), "$path/$at/children")
                : $this->reports([$at => $node], [$read[$at]], $path);
            array_push($reports, ...$found);
        }

        return $reports;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     * @param string $path
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function reports(array $nodes, array $read, string $path): array
    {
        $supplied = (new CharacterRun($this->read, $this->lost))->add($nodes, $path);
        if ($supplied->signs === [] || $supplied->full) {
            return [];
        }
        $other = (new CharacterRun($this->read))->add($read, $path);
        $missing = $this->missing($supplied, $other);
        // The alignment is the costly step, so it waits for a sign that can be lost.
        if ($other->full || (max($missing) <= 0 && $this->holdsTexts($supplied, $other))) {
            return [];
        }
        $targets = (new AlignedRuns())->targets($supplied->codes, $other->codes) ?? [];
        [$joined, $spent] = $this->joined($supplied, $other, $targets);
        if ($joined === []) {
            return [];
        }
        // A sign that a text or another sign reads back as is none of the tree, and one that is reported but reads back
        // stands for itself. Neither makes up for a lost one.
        foreach (array_keys($spent) as $sign) {
            $kind = $other->signs[$sign][1]->kind->value;
            $missing[$kind] = ($missing[$kind] ?? 0) + 1;
        }
        $entries = new LossEntry();
        $reports = [];
        foreach (array_keys($joined) as $sign) {
            [$place, $node] = $supplied->signs[$sign];
            if ($place !== null && !isset($this->lost[$place]) && $missing[$node->kind->value]-- > 0) {
                $reports[] = $entries->node($node, $place);
            }
        }

        return $reports;
    }

    /**
     * The signs of `$supplied` with a character that reads back in a text or a sign of another kind, and those of `$read`
     * that hold a character of a text, of a reported sign or of one of another kind.
     *
     * @param \MarkupCarve\Carve\Writer\CharacterRun $supplied
     * @param \MarkupCarve\Carve\Writer\CharacterRun $read
     * @param array<int, int> $targets
     *
     * @return array{array<int, true>, array<int, true>}
     */
    private function joined(CharacterRun $supplied, CharacterRun $read, array $targets): array
    {
        $joined = [];
        $spent = [];
        foreach ($targets as $at => $target) {
            $sign = $supplied->signs[$supplied->signAt[$at] ?? -1] ?? null;
            $other = $read->signs[$read->signAt[$target] ?? -1] ?? null;
            $isOtherKind = $sign !== null && $other !== null && $sign[1]->kind !== $other[1]->kind;
            if ($sign !== null && ($isOtherKind || ($read->kinds[$target] ?? null) === CharacterRun::TEXT)) {
                $joined[$supplied->signAt[$at]] = true;
            }
            if ($other !== null && ($isOtherKind || $this->standsForNone($supplied, $at, $sign[0] ?? null))) {
                $spent[$read->signAt[$target]] = true;
            }
        }

        return [$joined, $spent];
    }

    /**
     * Whether the character at `$at` is one of a text, or of a reported sign at `$path`.
     */
    private function standsForNone(CharacterRun $supplied, int $at, ?string $path): bool
    {
        return $supplied->kinds[$at] === CharacterRun::TEXT || ($path !== null && isset($this->lost[$path]));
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
