<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\DeepJson;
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
     * Attempts that each hold back one edit per added finding. After them every edit of the blamed rule is held back,
     * the harmless ones too, which bounds the lint runs on a document with many such edits.
     *
     * @var int
     */
    private const MAX_SINGLE_EXCLUSIONS = 20;

    /**
     * Rules that may leave a finding beside a fixed one: their edits do not depend on each other.
     *
     * @var array<string, true>
     */
    private const PARTIAL_RULES = [
        'snippet-in-heading-id' => true,
        'deprecated-semantic-name-form' => true,
        'fence-title-syntax' => true,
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

    private readonly TypedOptions $typed;

    /**
     * @param array<string, mixed> $options
     */
    private function __construct(private readonly array $options)
    {
        $this->typed = (new CliOptions($options, CliOptions::LINT))->options;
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
        $findings = new FixFindings($source, $fixer->typed);
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $run = $fixer->quietRun($findings);
            if ($run->findings->source === $findings->source) {
                break;
            }
            $findings = $run->findings;
            foreach ($run->counts() as $code => $count) {
                $counts[$code] = ($counts[$code] ?? 0) + $count;
            }
            if (!$run->withheld) {
                break;
            }
        }

        return $findings->source;
    }

    /**
     * The fixes that add no finding. A fix that adds one, such as a label that no longer matches its definition, is held
     * back, and with it every other edit of a rule that then still reports: a label can stand in several places.
     */
    private function quietRun(FixFindings $original): FixRun
    {
        $this->excluded = [];
        $attempt = 0;
        while (true) {
            $run = $this->run($original);
            if ($run->applied === []) {
                return $run;
            }
            $added = $run->findings->addedSites($original, $this->allowedCodes($original, $run));
            if ($added === null && $this->excluded === []) {
                return $run;
            }
            if ($this->excludeIncomplete($run)) {
                continue;
            }
            if ($added === null) {
                return new FixRun($run->findings, $run->applied, true);
            }
            if (!$this->excludeCause($added, $run, $attempt++ >= self::MAX_SINGLE_EXCLUSIONS)) {
                return new FixRun($original, []);
            }
        }
    }

    private function run(FixFindings $findings): FixRun
    {
        $applied = [];
        while (true) {
            $selected = self::nonconflicting($this->edits($findings));
            $next = $findings->source;
            foreach (array_reverse($selected) as $edit) {
                $next = substr_replace($next, $edit->text, $edit->start, $edit->end - $edit->start);
            }
            if ($next === $findings->source) {
                return new FixRun($findings, $applied);
            }
            array_push($applied, ...$selected);
            $findings = new FixFindings($next, $this->typed);
        }
    }

    /**
     * @return array<string, true>
     */
    private function allowedCodes(FixFindings $original, FixRun $run): array
    {
        if (!$run->findings->has('plus-refused')) {
            return $this->notices;
        }
        foreach ($run->applied as $edit) {
            if ($edit->code !== 'plus-attach') {
                return $this->notices;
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
        foreach ($run->applied as $edit) {
            if (!isset(self::PARTIAL_RULES[$edit->code]) && $run->findings->has($edit->code)) {
                $this->excluded[$edit->site->key] = true;
            }
        }

        return count($this->excluded) > $before;
    }

    /**
     * Holds back the last edit at or before each added finding, or every edit of its rule.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixSite> $added
     * @param \MarkupCarve\Carve\Cli\FixRun $run
     * @param bool $wholeRule
     */
    private function excludeCause(array $added, FixRun $run, bool $wholeRule): bool
    {
        $before = count($this->excluded);
        $edits = array_values(array_filter($run->applied, static fn (FixEdit $edit): bool => $edit->code !== ''));
        usort($edits, static fn (FixEdit $a, FixEdit $b): int => [$b->site->line, $b->site->column] <=> [$a->site->line, $a->site->column]);
        usort($added, static fn (FixSite $a, FixSite $b): int => [$b->line, $b->column] <=> [$a->line, $a->column]);
        $rules = [];
        $at = 0;
        $previous = null;
        foreach ($added as $site) {
            if ($previous !== null && !$previous->isAfter($site)) {
                continue;
            }
            $previous = $site;
            while (isset($edits[$at]) && ($edits[$at]->site->isAfter($site) || isset($this->excluded[$edits[$at]->site->key]))) {
                $at++;
            }
            if (!isset($edits[$at])) {
                break;
            }
            $this->excluded[$edits[$at]->site->key] = true;
            $rules[$edits[$at]->code] = true;
        }
        foreach ($wholeRule ? $edits : [] as $edit) {
            if (isset($rules[$edit->code])) {
                $this->excluded[$edit->site->key] = true;
            }
        }

        return count($this->excluded) > $before;
    }

    /**
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    private function edits(FixFindings $findings): array
    {
        $edits = [];
        $headings = [];
        $ordinals = [];
        $specials = new FixSpecials($findings->source, $this->fixable);
        foreach ($findings->entries as $entry) {
            if ($entry->range === null) {
                continue;
            }
            $code = $entry->code->value;
            $heading = $code === 'snippet-in-heading-id';
            $edit = $heading ? null : ($specials->edit($entry) ?? $this->regularEdit($findings->source, $entry));
            if ($edit === null && !$heading) {
                continue;
            }
            $group = $code . ':' . $findings->site($entry->range->startOffset)->line;
            $ordinals[$group] = ($ordinals[$group] ?? -1) + 1;
            $site = $findings->site($entry->range->startOffset, $group . ':' . $ordinals[$group]);
            if (isset($this->excluded[$site->key])) {
                continue;
            }
            if ($edit === null) {
                $headings[$entry->range->startOffset] = $site;

                continue;
            }
            $edits[] = new FixEdit($edit[0], $edit[1], $edit[2], $edit[3], $site);
        }

        // The edits of a heading hold only together, so they wait for a pass without other edits to conflict with.
        return $edits === [] && $headings !== [] ? $this->headingEdits($findings->source, $headings) : $edits;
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
        if ($replacement === null || $entry->code->value === 'djot-plus-bullet' && !self::opensList($source, $range, $replacement)) {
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

    private static function opensList(string $source, ByteRange $range, string $replacement): bool
    {
        $changed = substr_replace($source, $replacement, $range->startOffset, $range->endOffset - $range->startOffset);
        $tree = DeepJson::decode(Carve::encodeTree(Carve::parse($changed)), true);

        return is_array($tree) && self::hasItemAt($tree, $range->startOffset);
    }

    /**
     * @param array<mixed> $node
     * @param int $offset
     */
    private static function hasItemAt(array $node, int $offset): bool
    {
        $pos = $node['pos'] ?? null;
        if (($node['type'] ?? null) === 'list_item' && is_array($pos) && ($pos['startOffset'] ?? null) === $offset) {
            return true;
        }
        $children = $node['children'] ?? null;
        foreach (is_array($children) ? $children : [] as $child) {
            if (is_array($child) && self::hasItemAt($child, $offset)) {
                return true;
            }
        }

        return false;
    }

    private function readCatalog(): void
    {
        $catalog = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/lint-rules.json'), true);
        $rows = is_array($catalog) ? ($catalog['rules'] ?? []) : [];
        foreach (is_array($rows) ? $rows : [] as $rule) {
            if (!is_array($rule) || !is_string($rule['id'] ?? null)) {
                continue;
            }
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
            'djot-plus-bullet' => preg_replace('/^\+/', '-', $text),
            'thematic-break-spelling' => '***',
            default => null,
        };
    }
}
