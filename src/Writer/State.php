<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Writer\Check\AuthoredSlots;

/**
 * What one run of the writer holds: the lines written so far, the pending marker lead of the next line (C2-W-027), the
 * sidecar facts by path (C2-L-046) and the losses (C2-W-011).
 *
 * @internal
 */
final class State
{
    public ?AuthoredSlots $authoredSlots = null;

    public TextWriteContext $text;

    public CompareSession $compare;

    public readonly NodeRead $read;

    public ?RepairTrace $repairTrace = null;

    public ?Plan $plan = null;

    public bool $planMode = false;

    /**
     * @var array<string, array<int, true>>
     */
    public array $planEscapes = [];

    /**
     * C2-B-238: the label brackets of leaf extensions that take a backslash, by text path.
     *
     * @var array<string, array<int, true>>
     */
    public array $labelEscapes = [];

    /**
     * While a leaf extension label is probed: the offsets each text node was written with a backslash at, by text path.
     *
     * @var array<string, array<int, true>>|null
     */
    public ?array $labelProbe = null;

    /**
     * @var array<string, string>
     */
    public array $planParts = [];

    /**
     * @var array<string, bool> The braced form of each paired mark in the planned write.
     */
    public array $planForms = [];

    /**
     * @var array<string, bool> Form decisions made by the comparison for readonly group nodes.
     */
    public array $checkForms = [];

    /**
     * @var array<string, true> C2-W-125 case eight as the repair procedure decided it: the paths of the links whose caret
     *   stays bare.
     */
    public array $caseEightLinks = [];

    /**
     * @var array<string, string> A source-spelled reference or link target, keyed by its node path.
     */
    public array $planLinkRaw = [];

    /**
     * @var array<string, string>
     */
    public array $planLinkTail = [];

    /**
     * @var array<string, array<int, bool|int>>
     */
    public array $planWrittenEscapes = [];

    /**
     * @var array<string, string>
     */
    public array $planContents = [];

    public int $planLeafDepth = 0;

    /**
     * @var array<string>
     */
    public array $lines = [];

    /**
     * The top-level block groups as written: first and last child index, line range, and whether the group left an
     * escape undecided.
     *
     * @var array<int, array{int, int, int, int, bool}>
     */
    public array $rootGroups = [];

    /**
     * Whether `$rootGroups` is kept, for a write whose groups are checked.
     */
    public bool $recordGroups = false;

    /**
     * What the next line starts with instead of its prefix: the markers of the bodies it opens.
     */
    public ?string $lead = null;

    /**
     * C2-B-003: the columns of the pending lead in front of its innermost quote mark that the prefix lacks.
     */
    public int $leadSkip = 0;

    /**
     * C2-W-044: the lead that ends in a bare-dot item marker, while nothing else follows it on the line.
     */
    public ?string $bareDotLead = null;

    /**
     * C2-W-078: the leaf being written holds a smart punctuation node with a run character beside it.
     */
    public bool $smartRun = false;

    /**
     * C2-W-121: the block being written follows a description list among its siblings.
     */
    public bool $afterDescriptions = false;

    /**
     * C2-B-046: the lead behind the marker of an item without a task, where text could read as a task box.
     */
    public ?string $boxLead = null;

    /**
     * @var array<string, true> Paths already reported.
     */
    private array $lost = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $losses = [];

    /**
     * Whether the layout carries the sidecar's source, which the authored-block fallback of C2-W-088 reads.
     */
    public bool $authoredSource = false;

    public ?Layout $authoredLayout = null;

    public function authoredBytes(): ?string
    {
        return $this->text->layoutBytes($this->authoredLayout);
    }

    /**
     * The formatter parsed this exact source for the tree now being written.
     */
    public bool $sourceMatchesTree = false;

    /**
     * @var array<string, string> C2-I-098: the expansion of each key the document defines as an abbreviation.
     */
    public array $abbreviations = [];

    /**
     * @var array<string, true> C2-W-094: the keys the document defines as link references.
     */
    public array $labels = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition>
     */
    private array $extensionDefinitions = [];

    /**
     * @var array<string, string>
     */
    private array $definitionLines = [];

    /**
     * @var array<string, true> Paths of fences written without their closer (C2-W-123).
     */
    public array $openFences = [];

    /**
     * @var array<string, array<int>> C2-L-020: the offsets in a text node at which a continuation fragment starts.
     */
    public array $wrapPoints = [];

    /**
     * @var array<string, true> C2-L-021: the paths of the nodes other than text at whose start a continuation fragment starts.
     */
    public array $wrapStarts = [];

    /**
     * Path of the node whose attribute line was written above a comment (C2-W-122).
     */
    public ?string $prewritten = null;

    /**
     * Path of the term that opens the description list written last: its attribute line stands above the list (C2-W-117).
     */
    public ?string $openingTerm = null;

    /**
     * The first line of each block written, with its path and type, in order.
     *
     * @var array<array{0: int, 1: string, 2: string}>
     */
    public array $starts = [];

    /**
     * The extension registrations of the caller (C2-X-049).
     *
     * @var array<mixed>
     */
    public array $extensions = [];

    private ?DivNames $divNames = null;

    public function divNames(): DivNames
    {
        return $this->divNames ??= new DivNames(
            array_filter($this->extensions, static fn ($extension): bool => is_object($extension) || is_string($extension)),
        );
    }

    /**
     * Read-back results are valid only within this document: registrations and link keys
     * are fixed for the lifetime of the state. Keep at most a small set of short records.
     *
     * @var array<string, bool>
     */
    private array $extensionReadBack = [];

    /**
     * Actual extension source parses in this write, for the scaling gate.
     */
    public int $extensionReadBackParses = 0;

    public function cachedExtensionReadBack(string $key): ?bool
    {
        return $this->extensionReadBack[$key] ?? null;
    }

    public function rememberExtensionReadBack(string $key, bool $result): void
    {
        if (count($this->extensionReadBack) >= 128) {
            $this->extensionReadBack = [];
        }
        $this->extensionReadBack[$key] = $result;
    }

    /**
     * @var int
     */
    private const REPAIR_FLOOR = 24_000_000;

    /**
     * @var int
     */
    private const REPAIR_FACTOR = 1000;

    /**
     * @var \MarkupCarve\Carve\Ast\Node|null
     */
    private ?Node $repairGroup = null;

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private ?array $repairDocument = null;

    private int $repairRead = 0;

    private ?int $repairLimit = null;

    /**
     * The blocks or group the limit is sized from: those of the first charge since the budget began.
     *
     * @var \MarkupCarve\Carve\Ast\Node|array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private array|Node|null $repairScope = null;

    /**
     * @var array<string, true>
     */
    private array $repairStates = [];

    /**
     * @param array<string, \MarkupCarve\Carve\Layout\LayoutNode> $facts Sidecar entries by path.
     * @param bool $alignTables
     * @param bool $normalize
     * @param \MarkupCarve\Carve\Writer\CompareSession|null $compare
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $text
     * @param bool $laterGroup Whether the first child follows an earlier document group.
     */
    public function __construct(
        public array $facts,
        public bool $alignTables,
        public bool $normalize,
        ?TextWriteContext $text = null,
        ?CompareSession $compare = null,
        public readonly bool $laterGroup = false,
    ) {
        $this->text = $text ?? new TextWriteContext();
        $this->compare = $compare ?? new CompareSession($this->text);
        $this->read = new NodeRead();
    }

    /**
     * C2-W-133: one repair budget for the whole document, sized by its blocks.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    public function beginRepairDocument(array $children): void
    {
        $this->repairDocument = $children;
        $this->repairRead = 0;
        $this->repairLimit = null;
        $this->repairScope = null;
    }

    /**
     * C2-W-133: the outer block is the repair group, including any nested blocks. Every group draws on the
     * document budget.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    public function beginRepairGroup(Node $node): void
    {
        $this->repairGroup = $node;
        $this->repairStates = [];
    }

    public function endRepairGroup(): void
    {
        $this->repairGroup = null;
        $this->repairStates = [];
    }

    /**
     * Charge the characters a writer reparse is about to read. A repeated parse at the same
     * node and stage is a repeated repair state. The encoded document is a conservative size
     * allowance for the source it can spell, including escaped characters and markers.
     *
     * @throws \MarkupCarve\Carve\Writer\RepairRefused
     */
    public function chargeRepair(string $path, string $stage, string $text): void
    {
        if ($this->repairGroup === null) {
            return;
        }
        $key = $path . "\0" . $stage . "\0" . hash('xxh3', $text);
        if (isset($this->repairStates[$key])) {
            throw new RepairRefused('writer repair repeated a state');
        }
        $this->repairStates[$key] = true;
        $this->repairRead += strlen($text);
        $this->repairScope ??= $this->repairDocument ?? $this->repairGroup;
        // The limit is never below the floor, so the costly size of the scope is only taken above it.
        if ($this->repairRead <= self::REPAIR_FLOOR) {
            return;
        }
        if ($this->repairLimit === null) {
            $encoded = json_encode($this->repairScope, JSON_INVALID_UTF8_SUBSTITUTE, DeepJson::DEPTH);
            $allowance = $encoded === false ? 0 : strlen($encoded) * 4;
            $this->repairLimit = max(self::REPAIR_FLOOR, self::REPAIR_FACTOR * $allowance);
        }
        if ($this->repairRead > $this->repairLimit) {
            throw new RepairRefused('writer repair exceeded its character limit');
        }
    }

    public function refuseRepair(string $path): void
    {
        $message = 'Writer repair stopped for this block group';
        $this->losses[] = new Diagnostic(new RecordCode('writer-refused'), Severity::Warning, Channel::RenderLoss, $message, $path);
    }

    /**
     * The sidecar entry of the node at `$path`.
     */
    public function entry(string $path): ?LayoutNode
    {
        // C2-W-127: `normalize` writes as if there were no sidecar.
        if ($this->normalize) {
            return null;
        }

        return $this->facts[$path] ?? null;
    }

    /**
     * C2-W-011, C2-W-117: `field` of the node at `path`, or the node itself, has no spelling. One entry per node.
     *
     * @param string $path
     * @param string $type
     * @param string|null $field
     * @param bool $present Whether the node has the field; a field it lacks is reported at the node.
     *
     * @return void
     */
    public function lose(string $path, string $type, ?string $field, bool $present = true): void
    {
        $where = $field === null || !$present ? $path : $path . '/' . $field;
        if (isset($this->lost[$where])) {
            return;
        }
        $this->lost[$where] = true;
        $message = $field === null
            ? "Carve source cannot spell a $type node here"
            : ($field === 'key' ? "Carve source cannot spell the field key of a $type node here"
                : "Carve source cannot spell the $field field of a $type node here");
        $code = $field === null ? 'structure-unspellable' : 'field-unspellable';
        $this->losses[] = new Diagnostic(new RecordCode($code), Severity::Warning, Channel::RenderLoss, $message, $where);
    }

    /**
     * C2-W-011: an image whose alt text is unknown is written with empty brackets. No code of C2-W-134.
     *
     * @param string $path
     *
     * @return void
     */
    public function loseUnknownAlt(string $path): void
    {
        $this->losses[] = new Diagnostic(
            new RecordCode(
                'image-alt-unknown',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell an unknown alt text; the image is written with an empty one',
            $path,
        );
    }

    /**
     * C2-W-011: an image with neither `src` nor `key` is written with an empty destination. No code of C2-W-134.
     *
     * @param string $path
     *
     * @return void
     */
    public function loseUnknownSrc(string $path): void
    {
        $this->losses[] = new Diagnostic(
            new RecordCode(
                'image-src-unknown',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell an image without a destination; the image is written with an empty one',
            $path,
        );
    }

    /**
     * C2-W-016: a CR at the end of a line reads as part of its line ending, so the block that wrote it loses the value.
     *
     * @return void
     */
    public function loseLineEndCarriageReturns(): void
    {
        $at = 0;
        $owner = null;
        foreach ($this->lines as $i => $line) {
            while (isset($this->starts[$at]) && $this->starts[$at][0] <= $i) {
                $owner = $this->starts[$at++];
            }
            // A table's other fields can be lost independently of its row endings.
            if ($owner !== null && str_ends_with($line, "\r") && ($owner[2] === NodeType::Table->value || !$this->lostUnder($owner[1]))) {
                $this->lose($owner[1], $owner[2], 'value');
            }
        }
    }

    /**
     * @return array{0: int, 1: array<string, true>}
     */
    public function markLosses(): array
    {
        return [count($this->losses), $this->lost];
    }

    /**
     * Takes back every loss reported after `$mark`.
     *
     * @param array{0: int, 1: array<string, true>} $mark
     */
    public function rollBackLosses(array $mark): void
    {
        array_splice($this->losses, $mark[0]);
        $this->lost = $mark[1];
    }

    public function takeBackLoss(string $path): void
    {
        if (isset($this->lost[$path])) {
            unset($this->lost[$path]);
            $this->losses = array_values(array_filter($this->losses, static fn (Diagnostic $entry): bool => $entry->path !== $path));
        }
    }

    public function lostAt(string $path): bool
    {
        return isset($this->lost[$path]);
    }

    private function lostUnder(string $path): bool
    {
        foreach (array_keys($this->lost) as $where) {
            if ($where === $path || str_starts_with((string)$where, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a smart punctuation node with a run character beside it was written since the last call.
     *
     * @return bool
     */
    public function takeSmartRun(): bool
    {
        $taken = $this->smartRun;
        $this->smartRun = false;

        return $taken;
    }

    /**
     * Writes one line behind the pending lead or `prefix`. C2-W-021: an empty line keeps no spaces of its prefix.
     *
     * @param string $prefix
     * @param string $text
     *
     * @return void
     */
    public function emit(string $prefix, string $text): void
    {
        $head = $this->lead ?? $prefix;
        $this->lead = null;
        $this->leadSkip = 0;
        $this->bareDotLead = null;
        $this->boxLead = null;
        $this->lines[] = $text === '' ? rtrim($head, " \t") : $head . $text;
    }

    /**
     * Writes the lines of `text`: the first behind the lead or `prefix`, the others behind `prefix` and `indent`.
     *
     * @param string $prefix
     * @param string $indent
     * @param string $text
     *
     * @return void
     */
    public function emitLines(string $prefix, string $indent, string $text): void
    {
        $lines = explode("\n", $text);
        foreach ($lines as $at => $line) {
            // C2-W-059, C2-B-138: a comment-only line stands at the column of the leaf that holds it.
            $this->emit($at === 0 || str_starts_with($line, Shape::LINE_COMMENT) ? $prefix : $prefix . $indent, $line);
        }
    }

    /**
     * The definitions of the abbreviations whose terms are words of `$text`.
     */
    public function abbreviationLines(string $text): string
    {
        if ($this->abbreviations === []) {
            return '';
        }
        preg_match_all('/[A-Za-z0-9]+/', $text, $words);
        $definitions = "\n";
        foreach (array_intersect_key($this->abbreviations, array_flip($words[0])) as $key => $expansion) {
            $definitions .= "\n" . Shape::ABBREVIATION . $key . Shape::DEFINITION_SUFFIX . ' ' . $expansion . "\n";
        }

        return $definitions;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    public function rememberExtensionDefinitions(array $children): void
    {
        foreach ($children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->extensionDefinitions[$child->key] ??= $child;
            }
        }
    }

    public function definitionLine(string $key): ?string
    {
        $definition = $this->extensionDefinitions[$key] ?? null;
        if ($definition === null) {
            return null;
        }

        return $this->definitionLines[$key] ??= Writer::writeWithDiagnostics(new Document([$definition]))->source;
    }

    /**
     * C2-W-059: a line comment can end a title or label in a backslash, which would escape the closer. The space behind it
     * is no part of the comment.
     */
    public function closerGap(string $spelled): string
    {
        return (strlen($spelled) - strlen(rtrim($spelled, '\\'))) % 2 === 1 ? ' ' : '';
    }
}
