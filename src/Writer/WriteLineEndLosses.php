<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\Check\BlankCrLines;
use MarkupCarve\Carve\Writer\Check\Compare;
use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * @internal
 */
trait WriteLineEndLosses
{
    /**
     * A marker left without a body already has an exact loss in carriageReturnLosses().
     * Comparing the whole group there would report the enclosing list instead.
     */
    private function needsLineEndReadback(Node $tree, WriteResult $local, bool $supplied): bool
    {
        if ($local->diagnostics === [] || !str_contains($local->source, "\r\n")) {
            return false;
        }
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (!str_ends_with($path, '/value')) {
                continue;
            }
            $owner = substr($path, 0, -6);
            if (
                $supplied ? $this->nodeRead->is($this->nodeAt($tree, $owner), NodeType::Table)
                : $this->emptyMarkerOwner($tree, $owner) === null
            ) {
                return true;
            }
        }

        return !$supplied && $this->holdsTask($tree, $this->markedLosses($tree, $local));
    }

    /**
     * The comparison can stop at the first missing child. Preserve independent local losses (C2-W-117).
     * For a marker that loses its only text, carriageReturnLosses() locates the loss within the marker.
     */
    private function lineEndLosses(Node $tree, WriteResult $local, WriteResult $rounds): WriteResult
    {
        $imageWarnings = [];
        $markerAncestors = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, '/value') && $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null) {
                for ($at = substr($path, 0, -6); $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
                    $markerAncestors[$at] = true;
                }
            }
            if (in_array($entry->knownCode(), [DiagnosticCode::ImageAltUnknown, DiagnosticCode::ImageSrcUnknown], true)) {
                $imageWarnings[$path] = true;
            }
        }
        $merged = [];
        $lost = [];
        foreach ($rounds->diagnostics as $entry) {
            $path = (string)$entry->path;
            // C2-W-011 gives an unknown image field its own code instead of a generic field loss.
            if (isset($imageWarnings[$path]) && $entry->knownCode() === DiagnosticCode::FieldUnspellable) {
                continue;
            }
            if ($path === '' || isset($markerAncestors[$path])) {
                continue;
            }
            if ($entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                $lost[$path] = true;
            }
            $merged[] = $entry;
        }
        // Distinct warnings may share a path. The final uniqueLosses() removes exact duplicates.
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (!$this->independentLineLoss($tree, $path, $lost)) {
                continue;
            }
            $merged[] = $entry;
        }

        return new WriteResult($rounds->source, EntryOrder::sort($tree, $merged));
    }

    /**
     * C2-W-088: a CR at a line end never reads back, so the read-back of the whole tree cannot check the escapes that the
     * local write placed beside one. The passes check them group by group, and their form counts where every group reads
     * back but for its CRs.
     */
    private function escapesBesideLineEndCrs(Node $tree, WriteResult $local): bool
    {
        if ($local->diagnostics === [] || !str_contains($local->source, "\r\n")) {
            return false;
        }
        // Escapes that only keep a sign apart settle in the local write, as they do without a CR (C2-W-090).
        if (substr_count($local->source, Atom::ESCAPE) === array_sum(array_map('count', $this->text->signEscapes))) {
            return false;
        }
        foreach ($local->diagnostics as $entry) {
            if (!$this->losesCr($tree, (string)$entry->path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether `$path` is the value of a node that ends in a CR.
     */
    private function losesCr(Node $tree, string $path): bool
    {
        return str_ends_with($path, '/value')
            && str_ends_with($this->nodeRead->string($this->nodeAt($tree, substr($path, 0, -6)), 'value') ?? '', "\r");
    }

    /**
     * The paths of the lost soft breaks that end their block. None where a block holds only breaks and CRs: it reads back as
     * no block, and a structural loss would then compare each block behind it with the wrong one.
     *
     * @return array<string, true>
     */
    private function endingBreaks(Node $tree, WriteResult $local): array
    {
        $paths = [];
        $ends = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (!$this->nodeRead->is($this->nodeAt($tree, $path), NodeType::SoftBreak)) {
                continue;
            }
            $slash = (int)strrpos($path, '/');
            $block = substr($path, 0, (int)strrpos(substr($path, 0, $slash), '/'));
            $ends[$block] ??= $this->behindContent($this->nodeRead->childList($this->nodeAt($tree, $block)));
            if ($ends[$block] === 0) {
                return [];
            }
            if ((int)substr($path, $slash + 1) >= $ends[$block]) {
                $paths[$path] = true;
            }
        }

        return $paths;
    }

    /**
     * The index behind the last inline that is no soft break, 0 where the inlines hold only breaks and CRs.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $inlines
     */
    private function behindContent(array $inlines): int
    {
        $behind = 0;
        $kept = false;
        foreach ($inlines as $at => $inline) {
            if (!$this->nodeRead->is($inline, NodeType::SoftBreak)) {
                $behind = $at + 1;
                $kept = $kept || trim($this->nodeRead->string($inline, 'value') ?? 'x', "\r") !== '';
            }
        }

        return $kept ? $behind : 0;
    }

    /**
     * C2-W-016, C2-W-117: `$repaired` with the losses at line ends that only the local write reports: a CR, and a soft break
     * that ends its block. No spelling keeps them, and the passes stop at the first loss of a group or, where it loses
     * only CRs, report none.
     */
    private function withLineEndLosses(Node $tree, WriteResult $local, WriteResult $repaired): WriteResult
    {
        $lost = [];
        $known = [];
        foreach ($repaired->diagnostics as $entry) {
            $known[(string)$entry->path] = true;
            // A loss of the document stands for blocks that moved, not for each block.
            if ($entry->path !== '' && $entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                $lost[(string)$entry->path] = true;
            }
        }
        $breaks = $this->endingBreaks($tree, $local);
        $added = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (
                !isset($known[$path]) && (isset($breaks[$path]) || $this->losesCr($tree, $path))
                && $this->independentLineLoss($tree, $path, $lost)
            ) {
                $added[] = $entry;
            }
        }

        return $added === [] ? $repaired
            : new WriteResult($repaired->source, EntryOrder::sort($tree, [...$repaired->diagnostics, ...$added]));
    }

    /**
     * C2-W-117: the rounds changed more of the group than the CRs at its line ends. The group takes its lines from its
     * authored source, or else from its local write, where that changes nothing else; the values of the CRs are reported
     * there. Both spell a line below such a CR as a later line of its paragraph, so it takes its opener escape from the
     * rounds (C2-W-092).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $first The index of the group's first block.
     * @param bool $lead
     * @param string|null $authored
     */
    private function keepLocalGroup(WriterState $w, array $group, int $first, bool $lead, ?string $authored): void
    {
        if (!(new BlankCrLines())->written($w)) {
            return;
        }
        $before = $lead && !$w->blankFirst ? '' : "\n";
        if ($this->losesOnlyLineEnds($w, $group, $before . implode("\n", $w->lines) . "\n")) {
            return;
        }
        $local = $this->localGroupText($first, $first + count($group) - 1);
        $authored = $this->respelledLines($authored, $w->lines);
        $candidates = [];
        $rounds = implode("\n", $w->lines);
        // C2-W-146: the read-back cannot see a lost lint escape, so the spellings that join those of every write come first.
        foreach (['/[^\[\]]/', '/[^\[\]{}]/'] as $marks) {
            $candidates[] = $this->withEscapes($this->withEscapes($local, $rounds, $marks), $authored ?? '', '%[*/_~=|<:^]%');
        }
        foreach (['/[^\[\]]/', '/[^\[\]{}]/'] as $marks) {
            $joined = $this->withEscapes($authored, $rounds, $marks);
            array_push($candidates, $this->withEscapes($joined, $local ?? '', $marks), $joined);
            $candidates[] = $this->withEscapes($local, $rounds, $marks);
        }
        array_push($candidates, $authored, $local);
        foreach (array_unique($candidates) as $text) {
            if ($text !== null && $this->losesOnlyLineEnds($w, $group, $before . $text . "\n")) {
                $w->lines = explode("\n", $text);
                $w->lossLog = [];
                $w->lost = [];

                return;
            }
        }
    }

    /**
     * The authored source at `$span`, with bare line feeds.
     *
     * @param string|null $source
     * @param array{int|null, int|null} $span
     */
    private function authoredLines(?string $source, array $span): ?string
    {
        [$start, $end] = $span;
        if ($source === null || $start === null || $end === null || $start < 0 || $end <= $start) {
            return null;
        }

        return rtrim(str_replace("\r\n", "\n", substr($source, $start, $end - $start)), "\n");
    }

    /**
     * The authored lines of a group where only backslashes set them apart from the lines in `$written`. The blanks at a
     * line end go (C2-W-022), a heading takes the written marker (C2-W-035), a lazy line takes the written prefix, and a
     * blank line the writer adds stays.
     *
     * @param string|null $authored
     * @param list<string> $written
     */
    private function respelledLines(?string $authored, array $written): ?string
    {
        if ($authored === null) {
            return null;
        }
        $source = explode("\n", $authored);
        $lines = [];
        $at = 0;
        foreach ($written as $round) {
            $line = $this->authoredLine($source[$at] ?? '', null);
            $bare = str_replace(Atom::ESCAPE, '', $round);
            if (str_replace(Atom::ESCAPE, '', $line) !== $bare) {
                $marker = strspn($line ^ $round, "\0");
                $length = strspn($round, '=', $marker);
                if (strspn($line, '#', $marker) === $length) {
                    $line = substr_replace($line, substr($round, $marker, $length), $marker, $length);
                }
                $line = $this->oneBlankBehindMarker($line, $round);
                $line = substr($round, 0, strspn($round, '> ')) . substr($line, strspn($line, '> '));
            }
            if (isset($source[$at]) && str_replace(Atom::ESCAPE, '', $line) === $bare) {
                $lines[] = $line;
                $at++;
            } elseif (trim($round, '> ') === '') {
                $lines[] = $round;
            } else {
                return null;
            }
        }

        return $at === count($source) ? implode("\n", $lines) : null;
    }

    /**
     * The line of a heading with the one space behind its marker that `$written` has (C2-W-035).
     */
    private function oneBlankBehindMarker(string $line, string $written): string
    {
        if (preg_match('/^[ >]*=+ /', $written, $match) !== 1 || !str_starts_with($line, $match[0])) {
            return $line;
        }
        $at = strlen($match[0]);

        return substr($line, 0, $at) . ltrim(substr($line, $at), " \t");
    }

    /**
     * `$text` with each backslash that only `$other` holds before a character that matches `$marks`. Null where more than
     * backslashes sets them apart.
     */
    private function withEscapes(?string $text, string $other, string $marks): ?string
    {
        if ($text === null) {
            return null;
        }
        [$out, $at, $from] = ['', 0, 0];
        while (true) {
            // Bounded pieces keep a text of many differences linear.
            $same = strspn(substr($text, $at, 64) ^ substr($other, $from, 64), "\0");
            if ($same > 0) {
                $out .= substr($text, $at, $same);
                $at += $same;
                $from += $same;
            } elseif (($other[$from] ?? '') === Atom::ESCAPE) {
                $from++;
                $out .= preg_match($marks, $other[$from] ?? '') === 1 ? Atom::ESCAPE : '';
            } elseif (($text[$at] ?? '') === Atom::ESCAPE) {
                $out .= $text[$at++];
            } else {
                return $at === strlen($text) && $from === strlen($other) ? $out : null;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     */
    private function losesOnlyLineEnds(WriterState $w, array $group, string $source): bool
    {
        $read = Compare::parseChunk($w, $source)->children();
        if (count($read) !== count($group)) {
            return false;
        }
        $lines = new BlankCrLines();
        foreach ($group as $at => $block) {
            if (!$lines->readBack($w, $block, $read[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The local write of the blocks `$first` to `$last`, null where its ranges do not start and end with them.
     */
    private function localGroupText(int $first, int $last): ?string
    {
        [$source, $ranges] = $this->localRanges ?? ['', null];
        $ranges ??= [];
        [$low, $high] = [0, count($ranges)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($ranges[$middle][0] < $first) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        for ($at = $low; isset($ranges[$at]) && $ranges[$at][1] <= $last; $at++) {
            if ($ranges[$low][0] === $first && $ranges[$at][1] === $last) {
                return substr($source, $ranges[$low][2], $ranges[$at][3] - $ranges[$low][2]);
            }
        }

        return null;
    }

    /**
     * C2-W-124: whether `$node` is a paragraph that reads back as no block and has a report for that.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function lostParagraphBody(Node $node, string $path, array $lost): bool
    {
        if (!$node instanceof Paragraph || !(new VanishedBlocks($this->nodeRead))->has($node)) {
            return false;
        }
        foreach ($node->children as $at => $_) {
            $child = $path . '/children/' . $at;
            if (isset($lost[$child]) || isset($lost[$child . '/value'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-124. Losing the first marker's only text can turn a list into a paragraph.
     * The marker loss already names that text. Do not report its wrapper a second time.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\Node|null $read
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function reportedBlockLoss(Node $node, ?Node $read, string $path, array $lost): bool
    {
        if ($lost[$path] ?? false) {
            return true;
        }
        if (!$read instanceof Paragraph || $node->type() !== NodeType::ListNode) {
            return false;
        }
        $first = '/children/0/children/0/children/0';
        if (!($lost[$path . $first] ?? false)) {
            return false;
        }
        $text = $this->nodeAt($node, $first);

        return $text instanceof Text && $text->value === "\r";
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $path
     * @param array<string, true> $lost
     */
    private function independentLineLoss(Node $tree, string $path, array $lost): bool
    {
        if (str_ends_with($path, '/value')) {
            // The local line check can assign a provisional value loss to the enclosing table or figure.
            $node = $this->nodeAt($tree, substr($path, 0, -6));
            if ($this->nodeRead->string($node, 'value') === null) {
                return false;
            }
        }
        while (($slash = strrpos($path, '/')) !== false) {
            $path = substr($path, 0, $slash);
            if (isset($lost[$path])) {
                return false;
            }
        }

        return true;
    }
}
