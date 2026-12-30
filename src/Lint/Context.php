<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Block\JoinedText;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\RuleState;

/**
 * The state of one lint run over one source. Offsets are bytes of the source.
 *
 * @internal
 */
final class Context
{
    /**
     * @var array<\MarkupCarve\Carve\Lint\Line>
     */
    public array $lines = [];

    /**
     * @var array<int> The start offset of each line, by line index.
     */
    public array $lineStarts = [];

    private ?TreeEncoder $positions = null;

    private int $lastLine = 0;

    /**
     * @var array<string, string> The node type at each path.
     */
    public array $nodeTypes = [];

    public bool $dataRules;

    public bool $needsInlineAttributeFacts = false;

    /**
     * @var list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string, 2: string, 3: \MarkupCarve\Carve\Ast\Value\Position}> The nodes that carry
     * attributes and every table, with path, parent path and position, when a rule over attribute records runs.
     */
    public array $attributed = [];

    public bool $attributeRules = false;

    /**
     * @var array<string, true>
     */
    public array $dataNodeTypes = [];

    /**
     * The plan of this run's active data rules, when the lint model has rules.
     */
    public ?ActiveRulePlan $dataPlan = null;

    /**
     * @var array<string, array<string, mixed>> The source layout entry of each node, by path (data rules only).
     */
    public array $layoutEntries = [];

    public ?JoinedText $joinedText = null;

    /**
     * @var array<string, string>|null C2-L-022: the `rawRef` of each layout entry, by start and end byte.
     */
    private ?array $rawRefsBySpan = null;

    /**
     * @var array<string, true>
     */
    private array $dataIds = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $diagnostics = [];

    /**
     * @var array<int> The line each finding counts at, by finding index.
     */
    public array $findingLines = [];

    /**
     * @var array<array{0: int, 1: int, 2: string, 3: string}> Byte ranges of the opaque leaves, with path and type.
     */
    public array $leafMask = [];

    /**
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node\Link, 1: string}>
     */
    public array $fragmentLinks = [];

    /**
     * @var array<int, true>
     */
    public array $attachedLines = [];

    /**
     * @var array<string, true>
     */
    public array $usedFootnotes = [];

    /**
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node\Footnote, 1: string}>
     */
    public array $footnoteDefinitions = [];

    /**
     * @var array<int, array<array{0: int, 1: int}>> The byte ranges of the bare URLs on each line, by line number.
     */
    public array $bareUrls = [];

    private ?LabelComments $labelComments = null;

    private ?Document $parsed = null;

    private ?LabelAnswers $labelAnswers = null;

    public Layout $layout;

    /**
     * The lint's own parse, kept for the rendered ids of a fragment link (C2-W-150) when a render of it reads as a
     * render of the source: no includes and no extensions.
     */
    public ?Document $renderable = null;

    // Only the five writer rules run, and the caller consumes their byte ranges.
    public bool $writerRangesOnly = false;

    // Only the colon containers of the lines are read.
    public bool $colonRunsOnly = false;

    /**
     * The bare colon runs of the tree before the claims, by line index, when a claim changed the tree: a transform can
     * drop, move or repeat the containers of the source.
     *
     * @var array<int, array{open_colon: array<\stdClass>, closes_container: bool, own_closer: bool}>|null
     */
    public ?array $sourceColonRuns = null;

    /**
     * The control comments of that tree, by line number: a transform can drop them too.
     *
     * @var array<int, array<array{0: string, 1: array<string>}>>|null
     */
    public ?array $sourceControls = null;

    /**
     * @var array<string, array<string, array<int, int>>> The braced openers a closer pairs with, by leaf block and text node;
     *   see `NodeRulesB::bracedSpanAsText`.
     */
    public array $closerStarts = [];

    /**
     * @var array<string, bool> The answer of `active()` by rule id; the options do not change during a run.
     */
    private array $activeRules = [];

    /**
     * @var array<string, array<\MarkupCarve\Carve\Lint\NodeRule>> The active node rules by node type.
     */
    public array $nodeRules = [];

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, array{severity: string, default: string|null, status: string|null}> $catalog
     */
    public function __construct(public string $source, public array $options, private array $catalog)
    {
        $rules = DataRuleSet::shared();
        $this->dataRules = $rules->enabled();
        if ($this->dataRules) {
            $this->dataIds = $rules->ids;
            $this->dataPlan = $rules->planFor($this);
            $this->dataNodeTypes = $this->dataPlan->nodeTypes;
            $this->attributeRules = DataRules::attributesActive($this);
        }
        $start = str_starts_with($source, "\u{FEFF}") ? 3 : 0;
        $number = 1;
        while (($feed = strpos($source, "\n", $start)) !== false) {
            $end = $feed > $start && $source[$feed - 1] === "\r" ? $feed - 1 : $feed;
            $this->lines[] = new Line(substr($source, $start, $end - $start), $start, $end, $number++);
            $this->lineStarts[] = $start;
            $start = $feed + 1;
        }
        $this->lines[] = new Line(substr($source, $start), $start, strlen($source), $number);
        $this->lineStarts[] = $start;
        $this->layout = new Layout($source);
    }

    public function labelComments(): LabelComments
    {
        return $this->labelComments ??= new LabelComments($this->source, $this->lines, $this->parsed, $this->labelAnswers);
    }

    /**
     * Reads the facts of the lint's own parse, and keeps it for `$renderable` when the source can hold a fragment link.
     */
    public function readParse(Document $document): void
    {
        $origin = TypedSources::origin($document);
        $this->joinedText = $origin?->joinedText;
        $this->labelAnswers = $origin?->labelAnswers;
        $unclaimed = $origin?->unclaimed;
        if ($unclaimed !== null) {
            (new Linter())->readUnclaimed($unclaimed, $this);
        }
        $this->parsed = $document;
        if (str_contains($this->source, '#') && !isset($this->options['includes']) && ($this->options['extensions'] ?? []) === []) {
            $this->renderable = $document;
        }
    }

    /**
     * The 1-based line of a byte offset.
     *
     * @param int $offset
     *
     * @return int
     */

    /**
     * C2-H-075 keys with those a registered extension sets (carve-js#5060).
     *
     * @return array<array{0: string, 1: string|null}>
     */
    public function semanticKeys(): array
    {
        $keys = Options::SEMANTIC_KEYS;
        foreach (is_array($this->options['extensions'] ?? null) ? $this->options['extensions'] : [] as $item) {
            if ($item instanceof ExtensionDefinition && $item->semanticKeys !== null) {
                $keys = Options::semanticPairs($item->semanticKeys);
            }
        }

        return $keys;
    }

    /**
     * The full `pos` of a packed lint position (TreeEncoder::encodeForLint), columns included.
     *
     * @return array<string, int>
     */
    public function position(int $packed): array
    {
        return ($this->positions ??= TreeEncoder::positions($this->source))->position($packed);
    }

    public function lineOf(int $offset): int
    {
        // Offsets mostly come in source order, so the line of the last call or the one after it usually holds the answer.
        $line = $this->lastLine;
        if (($this->lineStarts[$line] ?? PHP_INT_MAX) <= $offset) {
            if (!isset($this->lineStarts[$line + 1]) || $offset < $this->lineStarts[$line + 1]) {
                return $line + 1;
            }
            if (!isset($this->lineStarts[$line + 2]) || $offset < $this->lineStarts[$line + 2]) {
                return ($this->lastLine = $line + 1) + 1;
            }
        }
        $low = 0;
        $high = count($this->lineStarts) - 1;
        while ($low < $high) {
            $mid = ($low + $high + 1) >> 1;
            if ($this->lineStarts[$mid] <= $offset) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }
        $this->lastLine = $low;

        return $low + 1;
    }

    /**
     * C2-W-109, C2-W-156: whether a rule runs, by the `rules`, `platforms` and `upgrade` options and the catalog default.
     *
     * @param string $id
     *
     * @return bool
     */
    public function active(string $id): bool
    {
        return $this->activeRules[$id] ??= !isset($this->dataIds[$id]) && $this->activeRule($id);
    }

    public function activeRule(string $id): bool
    {
        if (($this->catalog[$id]['status'] ?? null) === 'void') {
            return false;
        }
        $rules = is_array($this->options['rules'] ?? null) ? $this->options['rules'] : [];
        if (str_starts_with($id, 'platform-')) {
            $platforms = is_array($this->options['platforms'] ?? null) ? $this->options['platforms'] : [];

            return in_array(Platform::Github->value, $platforms, true) && ($rules[$id] ?? null) !== RuleState::Off->value;
        }

        $state = $rules[$id] ?? $this->catalog[$id]['default'] ?? null;

        // C2-W-156: a migration notice runs for a document that declares 0.1 or under `upgrade`.
        return $state === RuleState::On->value || ($state === 'upgrade' && ($this->options['upgrade'] ?? false) === true);
    }

    public function off(string $id): bool
    {
        $rules = is_array($this->options['rules'] ?? null) ? $this->options['rules'] : [];

        return ($rules[$id] ?? null) === RuleState::Off->value;
    }

    /**
     * @param string $id
     * @param int $start
     * @param int $end
     * @param string $path
     * @param array<string, string|int> $values
     * @param int $index The message of the rule.
     *
     * @return void
     */
    public function report(string $id, int $start, int $end, string $path, array $values = [], int $index = 0): void
    {
        $length = strlen($this->source);
        $start = max(0, min($start, $length));
        $end = max($start, min($end, $length));
        $severity = Severity::from($this->catalog[$id]['severity'] ?? Severity::Warning->value);
        $message = Message::fill($id, $values, $index);
        $this->diagnostics[] = new Diagnostic(new RecordCode($id), $severity, Channel::Lint, $message, $path, new ByteRange($start, $end));
        $this->findingLines[] = $this->lineOf($start);
    }

    /**
     * C2-L-022: the `rawRef` of the layout entry at a span. A fallback copy of a claimed node, which the source layout
     * does not record, reads the entry of the copy at the same span.
     */
    public function rawRefAt(int $start, int $end): ?string
    {
        if ($this->rawRefsBySpan === null) {
            $this->rawRefsBySpan = [];
            foreach ($this->layoutEntries as $entry) {
                $raw = $entry['rawRef'] ?? null;
                $from = $entry['startOffset'] ?? null;
                $to = $entry['endOffset'] ?? null;
                if (is_string($raw) && is_int($from) && is_int($to)) {
                    $this->rawRefsBySpan[$from . ':' . $to] = $raw;
                }
            }
        }

        return $this->rawRefsBySpan[$start . ':' . $end] ?? null;
    }

    /**
     * The block span can include attributes before the opener and a caption after the closer.
     * Extension transforms can change the value while retaining the original source positions.
     *
     * @return array{int, int}|null
     */
    public function codeBodyRange(CodeBlock $node, int $start, int $end): ?array
    {
        $span = substr($this->source, $start, $end - $start);
        if (!preg_match('/^[> \t]*`{3,}[^\n]*\n/m', $span, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $from = $start + $match[0][1] + strlen($match[0][0]);
        $caption = $node->caption?->pos;
        if ($caption === null) {
            return [$from, $end];
        }

        // Only comment lines can intervene between the closing fence and its caption (C2-B-146).
        $before = $this->lineOf(min($end, $caption->startOffset)) - 2;
        for ($i = $before; $i >= 0 && $this->lines[$i]->start >= $from; $i--) {
            $line = $this->lines[$i];
            if (preg_match('/^[> \t]*`{3,}[ \t]*$/D', $line->text)) {
                return [$from, $line->start];
            }
        }

        return [$from, $caption->startOffset];
    }

    /**
     * C2-I-017: only an equal backtick run closes inline code or math. Attributes can follow it.
     */
    public function inlineCodeEnd(int $start, int $end): int
    {
        $span = substr($this->source, $start, $end - $start);
        $open = strpos($span, '`');
        if ($open === false) {
            return $end;
        }
        $width = strspn($span, '`', $open);
        $at = $open + $width;
        while (($at = strpos($span, '`', $at)) !== false) {
            $length = strspn($span, '`', $at);
            if ($length === $width) {
                return $start + $at;
            }
            $at += $length;
        }

        return $end;
    }
}
