<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-W-117: the signs of smart punctuation that read back as part of a text or of another sign, each reported at its own
 * path. The text beside such a sign reads back itself, or as a part of a longer one, so its report does not name the sign.
 *
 * @internal
 */
final class JoinedSignLosses
{
    /**
     * @var array<string, true> The paths of the nodes with a structural loss, and of the signs with a changed kind. A sign that
     *   lost only its attributes is none.
     */
    private array $lost = [];

    private readonly BlockGaps $gaps;

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        $this->gaps = new BlockGaps(new BlockKeys($read));
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[$path] = true;
            } elseif (str_ends_with($path, '/kind')) {
                $this->lost[substr($path, 0, -strlen('/kind'))] = true;
            }
        }
    }

    /**
     * The write with a report for each sign of `$tree` that `$readback` does not hold as itself.
     */
    public function with(Document $tree, Document $readback): WriteResult
    {
        // The loss of the document stands for all of it.
        if ($this->written->diagnostics === [] || isset($this->lost['']) || !$this->holdsSpelling()) {
            return $this->written;
        }
        $reports = $this->inBlocks($this->read->childList($tree), $this->read->childList($readback), '/children');

        return $reports === [] ? $this->written
            : new WriteResult($this->written->source, [...$this->written->diagnostics, ...$reports]);
    }

    /**
     * Whether the source holds the characters of a sign, which are written also where the sign is lost.
     */
    private function holdsSpelling(): bool
    {
        foreach (Tables::SMART_SOURCES as $spelling) {
            if (stripos($this->written->source, $spelling) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * The blocks that read back as they are stay out. The others are compared as one group, as a block can vanish or read
     * back as two, and one by one where that group is past the bounds of the alignment.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     * @param string $path The path of the list.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function inBlocks(array $nodes, array $read, string $path): array
    {
        // A chain of quotes is not compared again for each of them.
        if (count($nodes) === 1 && count($read) === 1 && $this->isQuotePair(reset($nodes), reset($read))) {
            return $this->inPairs($nodes, $read, $path);
        }
        $reports = [];
        foreach ($this->gaps->between($nodes, $read) as [$group, $other]) {
            $isPaired = $this->isPaired(array_values($group), array_values($other));
            $found = $isPaired && count($group) === 1 ? null : $this->reports($group, $other, $path, !$isPaired);
            array_push($reports, ...($found ?? $this->inPairs($group, $other, $path)));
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
    private function inPairs(array $nodes, array $read, string $path): array
    {
        $reports = [];
        $read = array_values($read);
        foreach (array_keys($nodes) as $nth => $at) {
            [$node, $other] = [$nodes[$at], $read[$nth]];
            $found = $this->isQuotePair($node, $other)
                ? $this->inBlocks($this->read->childList($node), $this->read->childList($other), "$path/$at/children")
                : $this->reports([$at => $node], [$other], $path, true) ?? [];
            array_push($reports, ...$found);
        }

        return $reports;
    }

    /**
     * Whether the blocks can be compared one by one: a block that vanishes hides one that reads back as two.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param list<\MarkupCarve\Carve\Ast\Node> $read
     */
    private function isPaired(array $nodes, array $read): bool
    {
        if (count($nodes) !== count($read)) {
            return false;
        }
        $vanished = new VanishedBlocks($this->read);
        foreach ($nodes as $at => $node) {
            if ($node->type() !== $read[$at]->type() || $vanished->has($node)) {
                return false;
            }
        }

        return true;
    }

    private function isQuotePair(Node $node, Node $read): bool
    {
        return $node instanceof BlockQuote && $read instanceof BlockQuote && $node->caption === null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     * @param string $path
     * @param bool $isLast Whether no smaller group is left to compare.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>|null Null past the bounds of the alignment.
     */
    private function reports(array $nodes, array $read, string $path, bool $isLast): ?array
    {
        $supplied = (new CharacterRun($this->read, $this->lost))->add($nodes, $path);
        $open = $this->unreported($supplied);
        if ($open === [] && !$supplied->full) {
            return [];
        }
        $other = (new CharacterRun($this->read))->add($read, $path);
        if ($supplied->full || $other->full) {
            return $isLast ? [] : null;
        }
        // The alignment is the costly step, so it waits for a sign that can be lost.
        if ($supplied->signKinds() === $other->signKinds() && $this->holdsTexts($supplied, $other)) {
            return [];
        }
        $missing = $this->missing($supplied, $other);
        $targets = (new AlignedRuns())->targets($supplied->codes, $other->codes)
            ?? ($isLast ? $this->targetsOutsideComments($supplied, $other) : null);
        if ($targets === null) {
            return $isLast ? $this->entries($this->gone($open, $missing), $missing) : null;
        }
        [$joined, $spent] = $this->joined($supplied, $other, $targets);
        // A sign that a text or another sign reads back as is none of the tree, and one that is reported but reads back
        // stands for itself. Neither makes up for a lost one.
        foreach (array_keys($spent) as $sign) {
            $kind = $other->signs[$sign][1]->kind->value;
            $missing[$kind] = ($missing[$kind] ?? 0) + 1;
        }

        return $this->entries(array_intersect_key($open, $joined), $missing);
    }

    /**
     * The signs without a report. What a source form gives has no path to report.
     *
     * @return array<int, array{string, \MarkupCarve\Carve\Ast\Node\SmartPunctuation}>
     */
    private function unreported(CharacterRun $supplied): array
    {
        $open = [];
        foreach ($supplied->signs as $sign => [$path, $node]) {
            if ($path !== null && !isset($this->lost[$path])) {
                $open[$sign] = [$path, $node];
            }
        }

        return $open;
    }

    /**
     * Those of `$open` of which no sign of their kind reads back, so that no alignment has to tell which one is lost.
     *
     * @param array<int, array{string, \MarkupCarve\Carve\Ast\Node\SmartPunctuation}> $open
     * @param array<string, int> $missing
     *
     * @return array<int, array{string, \MarkupCarve\Carve\Ast\Node\SmartPunctuation}>
     */
    private function gone(array $open, array $missing): array
    {
        $kept = $missing;
        foreach ($open as [, $node]) {
            $kept[$node->kind->value]--;
        }
        foreach ($open as $sign => [, $node]) {
            if ($kept[$node->kind->value] < 0) {
                unset($open[$sign]);
            }
        }

        return $open;
    }

    /**
     * @param array<int, array{string, \MarkupCarve\Carve\Ast\Node\SmartPunctuation}> $signs
     * @param array<string, int> $missing How many signs of each kind are reported at most.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function entries(array $signs, array $missing): array
    {
        $entries = new LossEntry();
        $reports = [];
        foreach ($signs as [$path, $node]) {
            if ($missing[$node->kind->value]-- > 0) {
                $reports[] = $entries->node($node, $path);
            }
        }

        return $reports;
    }

    /**
     * The alignment without the comments, for a comment that took more than the bounds allow. It is the second choice, as a
     * sign that a comment took can then align with another one.
     *
     * @return array<int, int>|null
     */
    private function targetsOutsideComments(CharacterRun $supplied, CharacterRun $read): ?array
    {
        [$from, $to] = [$supplied->outsideComments(), $read->outsideComments()];
        $targets = (new AlignedRuns())->targets(array_values($from), array_values($to));
        if ($targets === null) {
            return null;
        }
        [$places, $others] = [array_keys($from), array_keys($to)];
        $aligned = [];
        foreach ($targets as $at => $target) {
            if ($target >= 0) {
                $aligned[$places[$at]] = $others[$target];
            }
        }

        return $aligned;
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
     * @return array<string, int>
     */
    private function missing(CharacterRun $supplied, CharacterRun $read): array
    {
        $missing = [];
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
