<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteGroupPasses
{
    /**
     * C2-W-088: the passes run group by group (carve-js `repairGroup`), so a top-level group keeps the form of the first
     * pass in which all of its blocks read back, and a group no pass settles takes the form of the last one. A group the
     * local write already gives (carve-js `planGroup`) keeps that form. The join of those forms and whether it reads
     * back as the tree; null for a single group or where the passes split the groups differently.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\RepairPlanner> $passes
     * @param array{string, array<int, array{int, int, int, int, bool}>}|null $local The local write and its group ranges.
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $treePrint
     *
     * @return array{string, bool}|null
     */
    private function groupPasses(
        array $passes,
        ?array $local,
        Node $tree,
        ?Layout $layout,
        array $options,
        string $treePrint,
    ): ?array {
        $treeParts = RepairPlanner::readPrints($tree)[1];
        $taken = [];
        $forms = [];
        foreach ($local === null ? $passes : [$local, ...$passes] as $pass) {
            if (is_array($pass)) {
                [$source, $ranges] = $pass;
            } else {
                $ranges = null;
                $source = $this->recordedBare($tree, $layout, $options, $pass->resultEscapes() ?? $pass->lastEscapes(), $ranges);
            }
            if ($ranges === null || count($ranges) < 2 || ($forms !== [] && count($forms[0][1]) !== count($ranges))) {
                return null;
            }
            $forms[] = [$source, $ranges];
            $parts = $this->compare->parts($this->compare->read($source, $options))[1];
            foreach ($ranges as $g => [$first, $last]) {
                $holds = !isset($taken[$g]);
                for ($i = $first; $i <= $last && $holds; $i++) {
                    $holds = ($treeParts['/children/' . $i] ?? null) === ($parts['/children/' . $i] ?? '');
                }
                if ($holds) {
                    $taken[$g] = count($forms) - 1;
                }
            }
        }
        [$lastSource, $lastRanges] = $forms[count($forms) - 1];
        $joined = '';
        $at = 0;
        foreach ($lastRanges as $g => [, , $start, $end]) {
            [$source, $ranges] = $forms[$taken[$g] ?? count($forms) - 1];
            $joined .= substr($lastSource, $at, $start - $at) . substr($source, $ranges[$g][2], $ranges[$g][3] - $ranges[$g][2]);
            $at = $end;
        }
        $joined .= substr($lastSource, $at);

        return [$joined, $this->readsBack($joined, $treePrint, $options)];
    }

    /**
     * C2-W-075 (carve#6813): a pass that stops on a loss settles where its loss is only one of the temporary reference
     * forms: written with the verbatim reference texts, its escapes read back as the tree (carve-js `passSettled`).
     *
     * @param \MarkupCarve\Carve\Writer\RepairPlanner $pass
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, mixed> $options
     * @param string $treePrint
     */
    private function passSettled(RepairPlanner $pass, Node $tree, array $options, string $treePrint): ?string
    {
        if ($this->verbatimLayout === null) {
            return null;
        }
        $verbatim = $this->bareSource($tree, $this->verbatimLayout, $options, $pass->lastEscapes());

        return $this->readsBack($verbatim, $treePrint, $options) ? $verbatim : null;
    }

    /**
     * `bareSource()` with the byte range of each top-level block group, null where the write records none.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param array<int, array{int, int, int, int, bool}>|null $ranges
     */
    private function recordedBare(Node $tree, ?Layout $layout, array $options, array $escapes, ?array &$ranges): string
    {
        [$source, $records] = $this->recording(
            fn (): string => $this->bareSource($tree, $layout, $options, $escapes),
            $this->inGroups,
        );
        $ranges = null;
        foreach ($records as [$written, $groups]) {
            if ($written === $source) {
                $ranges = $groups;
            }
        }

        return $source;
    }

    /**
     * C2-W-089, C2-W-133: the rounds of the top-level groups that need them, as carve-js repairs group by group. A
     * group is kept where a block of it does not read back bare, is not `plain()` (it can feed the parse or resolve
     * stage of another block) or takes a pair escape (C2-W-146). The kept groups are repaired as a document of their
     * own from their bare form, and each takes its range in the bare form of the whole. Null where that does not hold:
     * a group writes otherwise alone, the kept groups read back bare alone, the rounds stop, or the join does not read
     * back; the rounds of the whole document decide there. With the join come the kept groups' ranges in it, each with
     * the source around it in its own document and the fingerprint of its blocks.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $seed
     * @param array{string, array<string, string>|null} $prints The fingerprint of the tree, and its parts where known.
     * @param string $bare The bare form of the whole, written with `$seed`.
     * @param array<int, array{int, int, int, int, bool}>|null $ranges Its group ranges.
     * @param \MarkupCarve\Carve\Ast\Node\Document $read Its read-back.
     * @param array<string, string>|null $readParts `RepairPlanner::readPrints()` of that read-back.
     *
     * @return array{string, array<int, array{int, int, string, string, string}>}|null
     */
    private function scopedRepair(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $seed,
        array $prints,
        string $bare,
        ?array $ranges,
        Document $read,
        ?array $readParts,
    ): ?array {
        $children = $this->nodeRead->childList($tree);
        if (
            $ranges === null || $readParts === null || count($ranges) < 2 || !array_is_list($children)
            || count($read->children) !== count($children)
        ) {
            return null;
        }
        [$treePrint, $treeParts] = $prints;
        $treeParts ??= RepairPlanner::readPrints($tree)[1];
        $keep = $this->scopedKeep($tree, $children, $treeParts, $readParts, $seed);
        if ($keep === null) {
            return null;
        }
        $kept = [];
        $grouped = [];
        foreach ($ranges as $g => [$first, $last]) {
            for ($i = $first; $i <= $last; $i++) {
                $grouped[$i] = true;
                if (isset($keep[$i])) {
                    $kept[$g] = true;
                }
            }
        }
        if ($kept === [] || array_diff_key($keep, $grouped) !== []) {
            return null;
        }
        $seeds = $this->scopedSeeds($seed);
        if ($seeds === null) {
            return null;
        }
        $joined = $this->scopedJoined($tree, $children, $layout, $options, $bare, $ranges, $kept, $seeds);
        if ($joined === null) {
            return null;
        }

        return $this->readsBack($joined[0], $treePrint, $options, true) ? $joined : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $bare
     * @param array<int, array{int, int, int, int, bool}> $ranges
     * @param array<int, true> $kept
     * @param array<int, array<string, array<int, true>>> $seeds
     *
     * @return array{string, array<int, array{int, int, string, string, string}>}|null
     */
    private function scopedJoined(
        Node $tree,
        array $children,
        ?Layout $layout,
        array $options,
        string $bare,
        array $ranges,
        array $kept,
        array $seeds,
    ): ?array {
        $index = $this->rootIndex($layout);
        $forms = [];
        $spans = [];
        $joined = '';
        $at = 0;
        foreach ($ranges as $g => [$first, $last, $start, $end]) {
            if (!isset($kept[$g])) {
                continue;
            }
            $text = substr($bare, $start, $end - $start);
            $sub = $this->nodeRead->withChildren($tree, array_slice($children, $first, $last - $first + 1));
            $subLayout = $this->remapRange($layout, $index, $first, $last);
            $subSeed = [];
            for ($i = $first; $i <= $last; $i++) {
                foreach ($seeds[$i] ?? [] as $rest => $offsets) {
                    $subSeed['/children/' . ($i - $first) . $rest] = $offsets;
                }
            }
            // A control comment reads the lines of the whole source around it (`ControlLines::keepAbove()`).
            $key = str_contains($text, 'carve-lint-')
                ? null
                : md5(serialize([
                    $this->text->nodeKeys->inputs($this->nodeRead->childList($sub)), $this->facts($subLayout), $subSeed, $text,
                ]));
            $form = $key !== null && array_key_exists($key, $forms)
                ? $forms[$key]
                : $this->groupRepair($sub, $subLayout, $options, $subSeed, $text);
            if ($form === null) {
                return null;
            }
            if ($key !== null) {
                $forms[$key] = $form;
            }
            $joined .= substr($bare, $at, $start - $at);
            $spans[] = [strlen($joined), strlen($joined) + strlen($form[0]), $form[1], $form[2], $form[3]];
            $joined .= $form[0];
            $at = $end;
        }
        $joined .= substr($bare, $at);

        return [$joined, $spans];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<string, string> $treeParts
     * @param array<string, string> $readParts
     * @param array<string, array<int, true>> $seed
     *
     * @return array<int, true>|null
     */
    private function scopedKeep(Node $tree, array $children, array $treeParts, array $readParts, array $seed): ?array
    {
        $keep = [];
        foreach ($children as $i => $child) {
            $path = '/children/' . $i;
            if (
                !$this->plain($child)
                || ($treeParts[$path] ?? null) !== ($readParts[$path] ?? '')
            ) {
                $keep[$i] = true;
            }
        }
        foreach (array_keys(Text::treePairOpeners($tree, $seed)) as $path) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', $path, $m) !== 1) {
                return null;
            }
            $keep[(int)$m[1]] = true;
        }

        return $keep;
    }

    /**
     * @param array<string, array<int, true>> $seed
     *
     * @return array<int, array<string, array<int, true>>>|null
     */
    private function scopedSeeds(array $seed): ?array
    {
        $seeds = [];
        foreach ($seed as $path => $offsets) {
            if (preg_match('~^/children/(\d+)(/.*)?$~', $path, $m) !== 1) {
                return null;
            }
            $seeds[(int)$m[1]][$m[2] ?? ''] = $offsets;
        }

        return $seeds;
    }

    /**
     * The rounds of one kept group written as a document of its own, from its bare form: its text, the source before
     * and after it there, and the fingerprint of the group; null where it writes otherwise alone or the rounds stop.
     *
     * @param \MarkupCarve\Carve\Ast\Node $sub
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $seed
     * @param string $text The group in the bare form of the whole.
     *
     * @return array{string, string, string, string}|null
     */
    private function groupRepair(Node $sub, ?Layout $layout, array $options, array $seed, string $text): ?array
    {
        $bare = $this->recordedBare($sub, $layout, $options, $seed, $ranges);
        if ($ranges === null || count($ranges) !== 1 || substr($bare, $ranges[0][2], $ranges[0][3] - $ranges[0][2]) !== $text) {
            return null;
        }
        $print = $this->trimmedPrint($sub, $layout, $options);
        $read = $this->compare->read($bare, $options);
        [$readPrint, $parts] = $this->compare->parts($read);
        if ($readPrint === $print) {
            // The group misread in the whole only through another group, whose rounds the join reads back with it.
            return Text::treePairOpeners($sub, $seed) === []
                ? [$text, substr($bare, 0, $ranges[0][2]), substr($bare, $ranges[0][3]), $print]
                : null;
        }
        $marked = $this->markedCandidate($sub, $layout, $options, $seed, $bare);
        $planner = new RepairPlanner($sub, $layout, $options, $seed, $print, $this);
        $planner->startFrom($marked, $this->compare->compare($marked, $read, $sub, $print, false), $parts);
        unset($marked, $read);
        $repaired = $planner->repair();
        $escapes = $planner->resultEscapes();
        unset($planner);
        if ($repaired === null || $escapes === null) {
            return null;
        }
        $again = $this->recordedBare($sub, $layout, $options, $escapes, $final);
        if ($again !== $repaired || $final === null || count($final) !== 1) {
            return null;
        }

        [, , $start, $end] = $final[0];

        return [substr($repaired, $start, $end - $start), substr($repaired, 0, $start), substr($repaired, $end), $print];
    }

    /**
     * C2-W-088: the form of the procedure where its first parse settles it. The bare form holds the escapes every form
     * carries (`$this->text->recordedOwn`); where it reads back, no round reports a kind, and the planner adds only the pair
     * escapes of C2-W-146. A backslash of the input or of the local heuristics has no part in that form (C2-W-091).
     * Null where the bare form does not read back, which the rounds below take on.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $own
     * @param string $wanted
     * @param array{string, \MarkupCarve\Carve\Ast\Node\Document|null, bool}|null $plain The source, read-back
     *   and fit of the form without escapes; null where `$own` is not empty.
     */
    private function procedureForm(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $own,
        string $wanted,
        ?array $plain,
    ): ?WriteResult {
        if ($this->hasExtensionNode($tree)) {
            return null;
        }
        [$bare, $read, $holds] = $plain ?? ['', null, false];
        if ($own !== []) {
            $bare = $this->bareSource($tree, $layout, $options, $own);
            $read = $this->compare->read($bare, $options);
            $holds = $this->compare->print($read) === $wanted;
        }
        // A backslash of C2-W-125 in the bare write can stand for a kind the bare parse reports; the rounds below
        // decide that form.
        if (!$holds || $this->bareRepaired) {
            return null;
        }

        return $this->pairRounds($tree, $layout, $options, $own, $wanted, $bare, $read ?? $this->compare->read($bare, $options));
    }

    /**
     * The planner from a bare form that reads back, which adds only the pair escapes of C2-W-146.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $own
     * @param string $wanted
     * @param string $bare
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read-back of `$bare`, which holds.
     */
    private function pairRounds(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $own,
        string $wanted,
        string $bare,
        Document $read,
    ): ?WriteResult {
        $planner = new RepairPlanner($tree, $layout, $options, $own, $wanted, $this);
        // The bare form was read already; the planner goes on from it to the pair rounds.
        $planner->startFrom(
            ['source' => $bare, 'text' => [], 'paths' => [], 'nodes' => [], 'ranges' => []],
            ['equal' => true, 'openers' => [], 'moved' => [], 'read' => $read],
        );
        $procedure = $planner->repair();

        return $procedure === null ? null : new WriteResult($procedure, []);
    }

    /**
     * C2-W-088: the procedure form of a supplied tree where the local form holds plan escapes. The bare form with the
     * escapes every form carries is taken where it reads back, with the pair escapes of C2-W-146. Null where it does
     * not read back, so the local form stands.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $localOwn
     * @param array<string, array<int, true>> $pairEscapes
     * @param string|null $wanted
     */
    private function suppliedProcedure(
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        array $localEscapes,
        array $localOwn,
        array $pairEscapes,
        ?string $wanted = null,
    ): ?WriteResult {
        // The local write does not record each backslash of a line start. Only a pass braces a span that holds its mark.
        if ($localEscapes === [] && (!str_contains($result->source, Atom::ESCAPE) || $this->textHoldsOuterMark($tree, ''))) {
            return null;
        }
        // A nested write, as of an extension body, reads back without the link keys of its document.
        if ($result->diagnostics !== [] || $this->lossReported || isset($options['linkKeys'])) {
            return null;
        }
        $wanted ??= $this->trimmedPrint($tree, $layout, $options);
        $asked = Text::treePairOpeners($tree, $localOwn);
        // Where the pair rules ask the bare form for the pair escapes the local write placed, one write holds both.
        $seed = $localOwn;
        if ($asked !== [] && $asked == $pairEscapes) {
            foreach ($pairEscapes as $path => $offsets) {
                $seed[$path] = ($seed[$path] ?? []) + $offsets;
            }
        }
        $bare = $this->bareSource($tree, $layout, $options, $seed);
        if ($bare === $result->source || $this->bareRepaired || !$this->readsBack($bare, $wanted, $options)) {
            return null;
        }
        // C2-W-146 places the pair escapes after the rounds of C2-W-088, so a kind the bare form without them reports
        // is escaped first, as the `{~` of `{~a~}`.
        $plain = $bare;
        if ($seed !== $localOwn) {
            $plain = $this->bareSource($tree, $layout, $options, $localOwn);
            if (!$this->readsBack($plain, $wanted, $options)) {
                return null;
            }
        }
        if ($asked === [] || ($seed !== $localOwn && Text::treePairOpeners($tree, $seed) === [])) {
            return new WriteResult($bare, []);
        }

        return $this->pairRounds($tree, $layout, $options, $localOwn, $wanted, $plain, $this->compare->read($plain, $options));
    }

    /**
     * Whether the bare form `suppliedProcedure()` writes first spells the document as the local write did, so that the
     * local write stands: every backslash of the local write is one the bare form is written with.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $localOwn
     * @param array<string, array<int, true>> $pairEscapes
     * @param array<string, array<int, true>>|null $localSpelling
     * @param bool $pairsOnly
     */
    private function bareRepeats(
        Node $tree,
        array $localEscapes,
        array $localOwn,
        array $pairEscapes,
        ?array $localSpelling,
        bool $pairsOnly,
    ): bool {
        // A recorded or group write is read by its caller, so it is always made.
        if ($localSpelling === null || $this->captured !== null || $this->text->group->active()) {
            return false;
        }
        foreach ($localEscapes as $path => $offsets) {
            $placed = ($localOwn[$path] ?? []) + ($localSpelling[$path] ?? []) + ($pairEscapes[$path] ?? []);
            if (array_diff_key($offsets, $placed) !== []) {
                return false;
            }
        }
        // `$pairsOnly` compared what the pair rules ask of the text without escapes with the escapes of the local write.
        $repeats = $pairEscapes === [] || ($pairsOnly && $localOwn === [])
            || Text::treePairOpeners($tree, $localOwn) == $pairEscapes;
        if ($repeats) {
            $this->bareRepaired = false;
        }

        return $repeats;
    }

    /**
     * Whether a local write the heuristics call safe is taken without the rounds: it equals the source the tree was
     * parsed from, below that source's leading empty lines too, the tree has no ASCII punctuation in its strings, or the
     * tree is supplied, holds no brace or pair mark that may pair with the bare spelling of a span, and reads back as
     * itself where C2-A-161 can compare it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string|null $parsed
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, mixed> $options
     */
    private function readsBackUnread(Node $tree, ?string $parsed, WriteResult $result, array $options): bool
    {
        if ($parsed === null && !$this->hasBracedCloserRisk($tree) && !$this->hasPairMarkRisk($tree)) {
            if (
                $result->diagnostics === [] && !$this->lossReported && $this->lossTarget === null
                && $options === [] && $tree instanceof Document
                && (new PlainReadbackProof())->proves($tree, $result->source)
            ) {
                $this->readBackAs = [$tree, $result->source];

                return true;
            }

            // No punctuation in a supplied tree's strings proves nothing: a shortcut link whose text is not its key misreads.
            return $result->diagnostics !== [] || $this->lossReported || !$this->comparable($tree)
                || $this->readsBackAsTree($tree, $result->source, $options) || !$this->readerAccepts($tree, $options);
        }

        $source = $parsed === $result->source
            || ($parsed !== null && $this->sameBelowLeadingBlankLines($parsed, $result->source));
        // A source can read back where the procedure still places backslashes (C2-W-088), as a supplied tree's rounds do.
        if ($source && $this->procedureRisk($tree, (string)$parsed)) {
            return !$this->hasPunctuation($tree);
        }

        return $source || !$this->hasPunctuation($tree);
    }

    /**
     * Whether a braced opener in span text may pair with a bare mark, so that only the rounds place the backslashes of
     * C2-W-088 that a form reading back as the tree can still lack. `$written` is a spelling of the tree; without a
     * brace in it no opener stands in a text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $written
     */
    private function procedureRisk(Node $tree, string $written): bool
    {
        return str_contains($written, Marks::LBRACE) && $this->hasBracedCloserRisk($tree) && $this->hasPairMarkRisk($tree);
    }

    /**
     * Empty lines before the first line of a document read as nothing; with no container open they only move the line
     * a frontmatter opener has to stand on (C2-B-161, C2-B-232), so a source that starts so keeps its read-back.
     */
    private function sameBelowLeadingBlankLines(string $parsed, string $source): bool
    {
        $blank = strspn($parsed, "\n");
        // A byte-order mark is skipped only at the start of the source (C2-B-165).
        if (
            $blank === 0 || strlen($parsed) - $blank !== strlen($source) || ($source[0] ?? Atom::HYPHEN) === Atom::HYPHEN
            || str_starts_with($source, "\u{FEFF}")
        ) {
            return false;
        }

        return substr_compare($parsed, $source, $blank) === 0;
    }

    /**
     * Braced sup/sub marks and plain text have no pair or sigil escape decisions.
     * Other punctuation keeps the local planner's canonical escape choices.
     */
    private function simpleBracedSource(string $source): bool
    {
        if (strspn($source, "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 {},^\\\n") !== strlen($source)) {
            return false;
        }
        $at = 0;
        while (($at = strpos($source, Atom::ESCAPE, $at)) !== false) {
            $run = strspn($source, '\\', $at);
            if (($run & 1) !== 0) {
                return false;
            }
            $at += $run;
        }

        return true;
    }

    /**
     * The local form may add a backslash before a literal brace followed by a braced-only mark.
     * Every other byte, including the spelling of all nodes, must be unchanged.
     */
    private function onlyAddedBraceEscapes(string $source, string $written): bool
    {
        $i = 0;
        $j = 0;
        $sourceLength = strlen($source);
        $writtenLength = strlen($written);
        while ($i < $sourceLength && $j < $writtenLength) {
            if ($source[$i] === $written[$j]) {
                $i++;
                $j++;

                continue;
            }
            if ($written[$j] !== Atom::ESCAPE || $source[$i] !== Marks::LBRACE || !str_contains('^,', $source[$i + 1] ?? '')) {
                return false;
            }
            $j++;
        }

        return $i === $sourceLength && $j === $writtenLength;
    }

    /**
     * Whether the escapes of the local write are of the kinds whose bare form the writer takes where it reads back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $localEscapes
     * @param string $parsed
     */
    private function mayTakeBare(Node $tree, array $localEscapes, string $parsed): bool
    {
        return RepairPlanner::escapesOnly($this->nodeRead, $tree, $localEscapes, '{')
            || (!str_contains($parsed, Atom::ESCAPE) && RepairPlanner::escapesOnly($this->nodeRead, $tree, $localEscapes, '{:!+#</*|['));
    }

    /**
     * Whether every backslash of the local write is a C2-W-146 pair escape on a `_`, `~` or `=` that no brace opens,
     * the marks whose bare pairs are text (C2-I-043).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $pairEscapes
     * @param string $written
     */
    private function onlyPairEscapes(Node $tree, array $localEscapes, array $pairEscapes, string $written): bool
    {
        // Some backslashes are written outside the text escapes, as before the tail of a link.
        $count = array_sum(array_map('count', $localEscapes));
        if (substr_count($written, Atom::ESCAPE) !== $count) {
            return false;
        }
        $escaped = 0;
        foreach (str_split(Position::SINGLE_PAIRS) as $mark) {
            $escaped += substr_count($written, Atom::ESCAPE . $mark);
        }
        if ($escaped !== $count) {
            return false;
        }
        foreach ($localEscapes as $path => $offsets) {
            $pairs = $pairEscapes[$path] ?? [];
            if (count($pairs) !== count($offsets)) {
                return false;
            }
            $value = RepairPlanner::leafValue($this->nodeRead, $tree, $path);
            foreach ($offsets as $at => $_) {
                if (
                    !isset($pairs[$at]) || $value === null || !str_contains(Position::SINGLE_PAIRS, $value[$at] ?? '')
                    || ($at > 0 && $value[$at - 1] === Marks::LBRACE)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether each backslash of `$written` keeps a text from joining a sign (C2-W-090).
     *
     * @param array<string, array<int, true>> $localEscapes
     * @param string $written
     */
    private function onlySignEscapes(array $localEscapes, string $written): bool
    {
        return $this->text->signEscapes == $localEscapes
            && substr_count($written, Atom::ESCAPE) === array_sum(array_map('count', $localEscapes));
    }
}
