<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Lint\SpecLintData;
use MarkupCarve\Carve\Options as TypedOptions;

/**
 * Internal engine type.
 *
 * @internal
 */
final class Fixer
{
    /**
     * @var int
     */
    private const MAX_PASSES = 10;

    /**
     * Attempts that each hold back one edit per added finding. After them the number doubles, which bounds the lint runs.
     *
     * @var int
     */
    private const MAX_SINGLE_EXCLUSIONS = 20;

    /**
     * Runs that each may keep the labels of more references. After them every label is kept.
     *
     * @var int
     */
    private const MAX_LABEL_ROUNDS = 10;

    /**
     * Runs that each may hold back more `+` marks. After them every `+` mark stays.
     *
     * @var int
     */
    private const MAX_BULLET_ROUNDS = 10;

    /**
     * Attempts of one run that each change only the marks that made no span: a bare one is braced, a braced one is left out.
     * After them all bare marks that can fail are braced, and after as many again all braced ones are left out.
     *
     * @var int
     */
    private const MAX_MARK_ROUNDS = 10;

    /**
     * Rules that may leave a finding beside a fixed one: their edits do not depend on each other, or
     * are judged together, as those of `+` marks.
     *
     * @var array<string, true>
     */
    private const PARTIAL_RULES = [
        'snippet-in-heading-id' => true,
        'deprecated-semantic-name-form' => true,
        'fence-title-syntax' => true,
        'djot-plus-bullet' => true,
    ];

    /**
     * Findings on table rows and columns, which a fixed `+` mark brings where the original line was text.
     *
     * @var array<string, true>
     */
    private const SHOWN_BY_BULLETS = [
        'comment-splits-table-row' => true,
        'list-item-body-below-content-column' => true,
        'list-marker-below-content-column' => true,
        'markdown-table-separator-row' => true,
        'uneven-list-indent' => true,
    ];

    /**
     * @var array<string, true>
     */
    private array $fixable = [];

    /**
     * The migration notices of the catalog, which report how a 0.1 or Djot reader reads the fixed source.
     *
     * @var array<string, true>
     */
    private array $notices = [];

    /**
     * Keys of the findings this attempt leaves alone.
     *
     * @var array<string, true>
     */
    private array $excluded = [];

    /**
     * Keys of the `+` marks this attempt leaves alone, as they open no item in the fixed source.
     *
     * @var array<string, true>
     */
    private array $heldBullets = [];

    /**
     * The `+` marks that earlier steps fixed, by their offset in the source of this step. The values are empty.
     *
     * @var array<int, string>
     */
    private array $fixedBullets = [];

    /**
     * The labels this attempt leaves alone.
     */
    private FixKeptText $kept;

    /**
     * The one rule this attempt applies.
     */
    private ?string $only = null;

    private bool $fixesBullets = true;

    private readonly FixBareMarks $marks;

    private readonly TypedOptions $typed;

    private readonly TypedOptions $includes;

    /**
     * @param array<string, mixed> $options
     */
    private function __construct(private readonly array $options)
    {
        $this->typed = (new CliOptions($options, CliOptions::LINT))->options;
        $parse = array_intersect_key($options, ['includes' => true, 'extensions' => true, 'headingIds' => true]);
        $this->includes = (new CliOptions($parse, CliOptions::PARSE))->options;
        $this->kept = new FixKeptText();
        $this->marks = new FixBareMarks();
        $this->readCatalog();
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, int> $counts Applied edits by diagnostic code.
     */
    public static function fix(string $source, array $options, array &$counts = []): string
    {
        $counts = [];
        $fixer = new self($options);
        $findings = new FixFindings($source, $fixer->typed, $fixer->includes);
        // A plus fix rewrites a whole block, so it runs before the fixes that must keep the labels in it.
        if ($findings->has('plus-attach')) {
            $findings = $fixer->step($findings, $counts, 'plus-attach')->findings;
        }
        $findings = $fixer->steps($findings, $counts);
        if ($findings->has('djot-plus-bullet')) {
            // The search for the mark that adds a finding can hold back other fixes, so these run once more without marks.
            $fixer->fixesBullets = false;
            $findings = $fixer->steps($findings, $counts);
        }

        return $findings->source;
    }

    /**
     * @param \MarkupCarve\Carve\Cli\FixFindings $findings
     * @param array<string, int> $counts
     */
    private function steps(FixFindings $findings, array &$counts): FixFindings
    {
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $run = $this->step($findings, $counts);
            $findings = $run->findings;
            if (!$run->withheld) {
                break;
            }
        }

        return $findings;
    }

    /**
     * @param \MarkupCarve\Carve\Cli\FixFindings $findings
     * @param array<string, int> $counts
     * @param string|null $only
     */
    private function step(FixFindings $findings, array &$counts, ?string $only = null): FixRun
    {
        $this->only = $only;
        $run = $this->quietRun($findings);
        if ($run->findings->source === $findings->source) {
            return $run->withWithheld(false);
        }
        $this->fixedBullets = array_fill_keys(array_keys($run->bullets), '');
        foreach ($run->counts() as $code => $count) {
            $counts[$code] = ($counts[$code] ?? 0) + $count;
        }

        return $run;
    }

    /**
     * The fixes that add no finding and keep each reference. A fix in the label of a reference that would be lost is held
     * back, and so is one that adds a finding, with every other edit of a rule that then still reports.
     */
    private function quietRun(FixFindings $original): FixRun
    {
        $this->excluded = $this->heldBullets = [];
        $this->kept = new FixKeptText();
        $labels = null;
        $attempt = $rounds = $bulletRounds = 0;
        while (true) {
            $run = $this->run($original);
            if ($run->applied === []) {
                return $run;
            }
            $closed = (new FixBullets())->closed($run->findings->source, $run->bullets);
            if ($closed !== []) {
                if (in_array('', $closed, true)) {
                    return new FixRun($original, [], [], $this->kept);
                }
                $this->heldBullets += array_fill_keys($bulletRounds++ < self::MAX_BULLET_ROUNDS ? $closed : $run->bullets, true);

                continue;
            }
            $lost = $this->lostUses($original, $run);
            if ($lost !== []) {
                $labels ??= new FixKeptLabels($original->references());
                if ($rounds++ < self::MAX_LABEL_ROUNDS ? $labels->add($lost) : $labels->addAll()) {
                    $this->kept = $labels->text($original->source);

                    continue;
                }
            }
            $added = $run->findings->addedSites($original, $this->allowedCodes($original, $run));
            // A run that ends at the limit may repeat one edit that leaves its own finding, as in `~{~`.
            $ended = $run->passes() < self::MAX_PASSES;
            if ($added === null && $lost === [] && $this->excluded === [] && $ended) {
                $rewritten = $run->kept === null || !$run->kept->isEmpty() && $run->applies('plus-attach');

                return $run->withWithheld($rewritten || $this->heldBullets !== []);
            }
            if ($this->excludeIncomplete($run)) {
                continue;
            }
            if ($added === null && $lost === []) {
                return $run->withWithheld(true);
            }
            $sites = array_map(static fn (FixLostUse $use): FixSite => $run->findings->site($use->at), $lost);
            if (!$this->excludeCause([...$sites, ...$added ?? []], $run, 2 ** max(0, $attempt++ - self::MAX_SINGLE_EXCLUSIONS))) {
                return new FixRun($original, [], [], $this->kept);
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Cli\FixLostUse>
     */
    private function lostUses(FixFindings $original, FixRun $run): array
    {
        $before = $original->references();

        return $before->uses === []
            ? []
            : (new FixReferenceCheck($before, $run->findings->references(), $run->maps))->lost(strlen($run->findings->source));
    }

    private function run(FixFindings $findings): FixRun
    {
        $applied = $maps = $braced = [];
        $rounds = $moves = 0;
        $bullets = $this->fixedBullets;
        $kept = $this->kept;
        while (true) {
            $selected = $kept === null ? [] : self::nonconflicting($this->edits($findings, $kept));
            $unmoved = [];
            $moving = ($selected[0]->fence ?? null) !== null;
            if ($kept !== null && $moving) {
                [$selected, $unmoved] = (new FenceMoves($findings->source))->holding($selected);
                $kept = $kept->with($unmoved);
            }
            if ($selected === [] && $unmoved !== []) {
                continue;
            }
            $selected = $this->marks->spelled($findings->source, $selected, $braced);
            $next = $findings->source;
            foreach (array_reverse($selected) as $edit) {
                $next = substr_replace($next, $edit->text, $edit->start, $edit->end - $edit->start);
            }
            if ((!$moving && count($maps) - $moves === self::MAX_PASSES) || $kept === null || $next === $findings->source) {
                return new FixRun($findings, $applied, $maps, $kept, bullets: $bullets, moves: $moves);
            }
            $map = new FixMap($findings->source, $selected);
            $fixed = new FixFindings($next, $this->typed, $this->includes);
            $spanless = $this->marks->withoutSpan($fixed, $selected, $map);
            if ($spanless !== []) {
                $unsure = $rounds < self::MAX_MARK_ROUNDS ? $spanless : $this->marks->unsure($next, $selected, $map);
                $braced += $this->marks->bare($unsure);
                $kept = $kept->with($this->marks->braced($rounds < 2 * self::MAX_MARK_ROUNDS ? $spanless : $unsure));
                $rounds++;

                continue;
            }
            array_push($applied, ...$selected);
            $maps[] = $map;
            $moves += $moving ? 1 : 0;
            $kept = $kept->moved($map);
            $bullets = $this->movedBullets($bullets, $selected, $map);
            $findings = $fixed;
            $braced = [];
        }
    }

    /**
     * @param array<int, string> $bullets
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param \MarkupCarve\Carve\Cli\FixMap $map
     *
     * @return array<int, string>
     */
    private function movedBullets(array $bullets, array $edits, FixMap $map): array
    {
        foreach ($edits as $edit) {
            if ($edit->code === 'djot-plus-bullet') {
                $bullets[$edit->start] = $edit->site->key;
            }
        }
        $moved = [];
        foreach ($bullets as $offset => $key) {
            $moved[$map->before($offset)] = $key;
        }

        return $moved;
    }

    /**
     * @return array<string, true>
     */
    private function allowedCodes(FixFindings $original, FixRun $run): array
    {
        $allowed = $run->applies('djot-plus-bullet') ? $this->notices + self::SHOWN_BY_BULLETS : $this->notices;
        if (!$run->findings->has('plus-refused')) {
            return $allowed;
        }
        foreach ($run->applied as $edit) {
            if ($edit->code !== 'plus-attach') {
                return $allowed;
            }
        }
        // A plus-free rewrite may turn a literal plus into a new hint while the tree stays the same.
        $same = $this->treeWithoutLength($original->source) === $this->treeWithoutLength($run->findings->source);

        return $same ? $this->notices + ['plus-refused' => true] : $this->notices;
    }

    private function treeWithoutLength(string $source): string
    {
        return Carve::encodeTree(Carve::parse($source, null, false)->withSrcByteLength(null));
    }

    /**
     * Holds back all edits of a rule that still reports a finding.
     */
    private function excludeIncomplete(FixRun $run): bool
    {
        $before = count($this->excluded);
        $reports = [];
        foreach ($run->applied as $edit) {
            if (!isset(self::PARTIAL_RULES[$edit->code]) && ($reports[$edit->code] ??= $this->reports($run, $edit->code))) {
                $this->excluded[$edit->site->key] = true;
            }
        }

        return count($this->excluded) > $before;
    }

    private function reports(FixRun $run, string $code): bool
    {
        return $run->findings->hasOutside($code, $run->kept ?? new FixKeptText());
    }

    /**
     * Holds back the last edits at or before each site. Sites behind the same edit hold it back once.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixSite> $added
     * @param \MarkupCarve\Carve\Cli\FixRun $run
     * @param int $count Edits held back for each site.
     */
    private function excludeCause(array $added, FixRun $run, int $count): bool
    {
        $before = count($this->excluded);
        $edits = array_values(array_filter(
            $run->applied,
            fn (FixEdit $edit): bool => $edit->code !== '' && !isset($this->excluded[$edit->site->key]),
        ));
        usort($edits, static fn (FixEdit $a, FixEdit $b): int => [$b->site->line, $b->site->column] <=> [$a->site->line, $a->site->column]);
        usort($added, static fn (FixSite $a, FixSite $b): int => [$b->line, $b->column] <=> [$a->line, $a->column]);
        $at = 0;
        $previous = null;
        foreach ($added as $site) {
            if ($previous !== null && !$previous->isAfter($site)) {
                continue;
            }
            $previous = $site;
            if ($at > 0 && !$edits[$at - 1]->site->isAfter($site)) {
                continue;
            }
            while (isset($edits[$at]) && $edits[$at]->site->isAfter($site)) {
                $at++;
            }
            for ($end = $at + $count; isset($edits[$at]) && $at < $end; $at++) {
                $this->excluded[$edits[$at]->site->key] = true;
            }
        }

        return count($this->excluded) > $before;
    }

    /**
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    private function edits(FixFindings $findings, FixKeptText $kept): array
    {
        $edits = [];
        $bullets = [];
        $headings = [];
        $ordinals = [];
        $specials = new FixSpecials($findings->source, $this->fixable);
        foreach ($findings->entries as $entry) {
            if ($entry->range === null) {
                continue;
            }
            $code = $entry->code->value;
            if ($code === 'djot-plus-bullet') {
                $bullets[] = $entry->range->startOffset;

                continue;
            }
            $heading = $code === 'snippet-in-heading-id';
            $edit = $heading ? null : ($specials->edit($entry) ?? $this->regularEdit($findings->source, $entry));
            if ($edit === null && !$heading) {
                continue;
            }
            $group = $code . ':' . $findings->site($entry->range->startOffset)->line;
            $ordinals[$group] = ($ordinals[$group] ?? -1) + 1;
            $site = $findings->site($entry->range->startOffset, $group . ':' . $ordinals[$group]);
            if (isset($this->excluded[$site->key]) || !$this->mayFix($entry, $kept)) {
                continue;
            }
            if ($edit === null) {
                $headings[$entry->range->startOffset] = $site;

                continue;
            }
            $edits[] = new FixEdit($edit[0], $edit[1], $edit[2], $edit[3], $site, $edit[4] ?? null);
        }

        // A new item can turn the lines below it into code, so the other edits wait for a pass without one.
        $opened = $this->bulletEdits($findings, $bullets, $kept);
        if ($opened !== []) {
            return $opened;
        }

        // The tree of a source with moved fence options can only be compared where nothing else was edited.
        $moves = array_values(array_filter($edits, static fn (FixEdit $edit): bool => $edit->fence !== null));
        if ($moves !== []) {
            return $moves;
        }

        // The edits of a heading hold only together, so they wait for a pass without other edits to conflict with.
        return $edits === [] && $headings !== [] ? $this->headingEdits($findings->source, $headings) : $edits;
    }

    private function mayFix(Diagnostic $entry, FixKeptText $kept): bool
    {
        $rule = $entry->code->value;
        if (!$this->applies($rule)) {
            return false;
        }

        // An id line above the heading changes no label.
        return $rule === 'snippet-in-heading-id' || $entry->range === null || !$kept->meets($rule, $entry->range);
    }

    private function applies(string $rule): bool
    {
        return $this->only === null || $rule === $this->only;
    }

    /**
     * @param \MarkupCarve\Carve\Cli\FixFindings $findings
     * @param list<int> $starts The start of each finding.
     * @param \MarkupCarve\Carve\Cli\FixKeptText $kept
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit> One for each `+` mark.
     */
    private function bulletEdits(FixFindings $findings, array $starts, FixKeptText $kept): array
    {
        $rule = 'djot-plus-bullet';
        if ($starts === [] || !$this->fixesBullets || !isset($this->fixable[$rule]) || !$this->applies($rule)) {
            return [];
        }
        $bullets = new FixBullets();
        $reported = [];
        foreach ($starts as $start) {
            $reported += [$start => true] + array_fill_keys($bullets->chain($findings->source, $start), true);
        }
        $marks = $reported + array_fill_keys($bullets->hidden($findings->source), false);
        ksort($marks);
        $sites = [];
        $withheld = $bullets->beforeComments($findings->source);
        foreach (array_keys($marks) as $mark) {
            $site = $findings->site($mark);
            $key = $rule . ':' . $site->line . ':' . $site->column;
            $held = isset($this->excluded[$key]) || isset($this->heldBullets[$key]);
            if (!$held && !$kept->meets($rule, new ByteRange($mark, $mark + 1))) {
                $sites[$mark] = new FixSite($site->line, $site->column, $key);
            } elseif (!isset($this->heldBullets[$key])) {
                $withheld[] = $mark;
            }
        }
        $edits = [];
        foreach ($bullets->opening($findings->source, array_intersect_key($marks, $sites), $withheld) as $mark) {
            $edits[] = new FixEdit($mark, $mark + 1, '-', $rule, $sites[$mark]);
        }

        return $edits;
    }

    /**
     * @param string $source
     * @param array<int, \MarkupCarve\Carve\Cli\FixSite> $headings
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    private function headingEdits(string $source, array $headings): array
    {
        $edits = [];
        foreach (array_intersect_key(HeadingIdFix::plans($source, $this->options), $headings) as $offset => $plan) {
            foreach ($plan as $index => [$start, $end, $text]) {
                $edits[] = new FixEdit($start, $end, $text, $index === 0 ? 'snippet-in-heading-id' : '', $headings[$offset]);
            }
        }

        return $edits;
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     *
     * @return array{int, int, string, string}|null
     */
    private function regularEdit(string $source, Diagnostic $entry): ?array
    {
        $range = $entry->range;
        if (!isset($this->fixable[$entry->code->value]) || $range === null) {
            return null;
        }
        $replacement = self::replacement($source, $entry->code->value, $range);
        if ($replacement === null) {
            return null;
        }
        $start = $range->startOffset;
        $end = $range->endOffset;
        if ($entry->code->value === 'heading-closing-hashes') {
            $sourceLength = strlen($source);
            while ($start > 0 && ($source[$start - 1] === ' ' || $source[$start - 1] === "\t")) {
                $start--;
            }
            while ($end < $sourceLength && ($source[$end] === ' ' || $source[$end] === "\t")) {
                $end++;
            }
        }

        return [$start, $end, $replacement, $entry->code->value];
    }

    private function readCatalog(): void
    {
        foreach ((new SpecLintData())->catalog() as $rule) {
            if (isset($rule['fix'])) {
                $this->fixable[$rule['id']] = true;
            }
            if (($rule['default'] ?? null) === 'upgrade') {
                $this->notices[$rule['id']] = true;
            }
        }
        $this->fixable['snippet-in-heading-id'] = true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    private static function nonconflicting(array $edits): array
    {
        usort($edits, static fn (FixEdit $a, FixEdit $b): int => $a->start <=> $b->start ?: $b->end <=> $a->end);
        $selected = [];
        foreach ($edits as $edit) {
            $last = end($selected);
            if ($last !== false && $edit->start < $last->end) {
                if ($edit->start === $last->start && $edit->end === $last->end && $edit->text !== $last->text) {
                    array_pop($selected);
                }

                continue;
            }
            $selected[] = $edit;
        }

        return $selected;
    }

    private static function replacement(string $source, string $code, ByteRange $range): ?string
    {
        $text = substr($source, $range->startOffset, $range->endOffset - $range->startOffset);

        return match ($code) {
            'markdown-strong-double-star' => preg_replace('/^\*\*(.*)\*\*$/s', '*$1*', $text),
            'markdown-strikethrough-double-tilde' => preg_replace('/^~~(.*)~~$/s', '{~$1~}', $text),
            'deprecated-bare-strike' => preg_replace('/^~(.*)~$/s', '{~$1~}', $text),
            'deprecated-bare-highlight' => preg_replace('/^=(.*)=$/s', '{=$1=}', $text),
            'djot-emphasis-underscore' => preg_replace('/^_(.*)_$/s', '/$1/', $text),
            'djot-intraword-underscore' => preg_replace('/^_(.*)_$/s', '{/$1/}', $text),
            'djot-subscript-tilde' => preg_replace('/^~(.*)~$/s', '{,$1,}', $text),
            'djot-superscript-caret' => preg_replace('/^\^(.*)\^$/s', '{^$1^}', $text),
            'heading-closing-hashes' => '',
            'thematic-break-spelling' => '***',
            default => null,
        };
    }
}
