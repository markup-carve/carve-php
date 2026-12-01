<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * What one run of the writer holds: the lines written so far, the pending marker lead of the next line (C2-W-027), the
 * sidecar facts by path (C2-L-046) and the losses (C2-W-011).
 */
final class State
{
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
     * C2-B-003: the width of the pending lead in front of its innermost quote mark that the prefix lacks.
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
     * @var array<string, true> C2-I-098: the keys the document defines as abbreviations.
     */
    public array $abbreviations = [];

    /**
     * @var array<string, true> C2-W-094: the keys the document defines as link references.
     */
    public array $labels = [];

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
     * @var array<mixed>|null
     */
    private ?array $repairGroup = null;

    /**
     * @var array<mixed>|null
     */
    private ?array $repairDocument = null;

    private int $repairRead = 0;

    private ?int $repairLimit = null;

    /**
     * @var array<string, true>
     */
    private array $repairStates = [];

    /**
     * @param array<string, array<mixed>> $facts Sidecar entries by path.
     * @param bool $alignTables
     * @param bool $normalize
     */
    public function __construct(public array $facts, public bool $alignTables, public bool $normalize)
    {
    }

    /**
     * C2-W-133: one repair budget for the whole document, sized by its blocks.
     *
     * @param array<mixed> $children
     */
    public function beginRepairDocument(array $children): void
    {
        $this->repairDocument = $children;
        $this->repairRead = 0;
        $this->repairLimit = null;
    }

    /**
     * C2-W-133: the outer block is the repair group, including any nested blocks. Every group draws on the
     * document budget.
     *
     * @param array<mixed> $node
     */
    public function beginRepairGroup(array $node): void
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
        if ($this->repairLimit === null) {
            $encoded = json_encode($this->repairDocument ?? $this->repairGroup, JSON_INVALID_UTF8_SUBSTITUTE);
            $allowance = $encoded === false ? 0 : strlen($encoded) * 4;
            $this->repairLimit = max(self::REPAIR_FLOOR, self::REPAIR_FACTOR * $allowance);
        }
        if ($this->repairRead > $this->repairLimit) {
            throw new RepairRefused('writer repair exceeded its character limit');
        }
    }

    public function refuseRepair(string $path): void
    {
        $this->losses[] = new Diagnostic('writer-refused', 'warning', 'render-loss', 'Writer repair stopped for this block group', $path);
    }

    /**
     * @param string $path
     * @param string $fact
     *
     * @return mixed
     */
    public function fact(string $path, string $fact): mixed
    {
        // C2-W-127: `normalize` writes as if there were no sidecar.
        if ($this->normalize) {
            return null;
        }

        return $this->facts[$path][$fact] ?? null;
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
            : "Carve source cannot spell the $field field of a $type node here";
        $code = $field === null ? 'structure-unspellable' : 'field-unspellable';
        $this->losses[] = new Diagnostic($code, 'warning', 'render-loss', $message, $where);
    }

    /**
     * A block flattened into an inline slot loses its wrapper. Its paragraph children survive as caption text, while
     * nested block wrappers still lose their own structure.
     *
     * @param string $path
     * @param array<mixed> $block
     * @param bool $singleCaptionParagraph
     * @param string $part
     * @param int $firstLoss The first diagnostic emitted while flattening this block.
     */
    public function coverFlattenedBlock(string $path, array $block, bool $singleCaptionParagraph, string $part, int $firstLoss): void
    {
        $paragraphs = [];
        $pending = [[$block, $path]];
        while ($pending !== []) {
            [$node, $at] = array_pop($pending);
            if (($node['type'] ?? null) === 'paragraph') {
                $paragraphs[$at] = $node;

                continue;
            }
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
            foreach ($children as $index => $child) {
                if (!is_array($child)) {
                    continue;
                }
                $childPath = $at . '/children/' . $index;
                $pending[] = [$child, $childPath];
            }
        }
        // A paragraph survives only if it reads back as itself; sibling blocks may add or drop content.
        if ($singleCaptionParagraph && count($paragraphs) === 1) {
            $paragraph = reset($paragraphs);
            if (self::captionParagraphReadsBack($paragraph, $part)) {
                $paragraphPath = (string)array_key_first($paragraphs);
                $this->removeFlattenedParagraphLoss($paragraphPath, $firstLoss);
            }
        }
        $this->lose($path, is_string($block['type'] ?? null) ? $block['type'] : '', null);
    }

    /**
     * A caption block's own losses are at the end of the list. Swap away its paragraph loss without rescanning losses
     * from earlier captions or changing the list's append-only length checkpoint.
     */
    private function removeFlattenedParagraphLoss(string $path, int $firstLoss): void
    {
        $last = count($this->losses) - 1;
        for ($at = $firstLoss; $at <= $last; $at++) {
            $loss = $this->losses[$at];
            if ($loss->code !== 'structure-unspellable' || $loss->path !== $path) {
                continue;
            }
            $this->losses[$at] = $this->losses[$last];
            array_pop($this->losses);
            unset($this->lost[$path]);

            return;
        }
    }

    /**
     * The only paragraph reads back unchanged when neighboring blocks contribute or drop content.
     *
     * @param array<mixed> $paragraph
     * @param string $part
     */
    private static function captionParagraphReadsBack(array $paragraph, string $part): bool
    {
        $plain = self::plainCaptionParagraphText($paragraph);
        if ($plain !== null) {
            return $part === $plain;
        }
        $source = "![](x)\n^ " . str_replace("\n", "\n  ", $part) . "\n";
        $read = TreeEncoder::decodedForWriter(Carve::parse($source));
        $children = $read['children'] ?? null;
        $host = is_array($children) ? $children[0] ?? null : null;
        $caption = is_array($host) ? $host['caption'] ?? null : null;
        $blocks = is_array($caption) ? $caption['children'] ?? null : null;
        $readParagraph = is_array($blocks) ? $blocks[0] ?? null : null;

        return is_array($readParagraph) && TreeEquality::equal($paragraph, $readParagraph);
    }

    /**
     * Plain letters and digits need no source escapes or caption syntax, so no parser round is needed.
     *
     * @param array<mixed> $paragraph
     */
    private static function plainCaptionParagraphText(array $paragraph): ?string
    {
        if (array_diff(array_keys($paragraph), ['type', 'children']) !== []) {
            return null;
        }
        $inlines = $paragraph['children'] ?? null;
        if (!is_array($inlines) || count($inlines) !== 1 || !is_array($inlines[0] ?? null)) {
            return null;
        }
        $text = ($inlines[0]['type'] ?? null) === 'text' ? $inlines[0]['value'] ?? null : null;

        return is_string($text) && $text !== ''
            && strspn($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789') === strlen($text)
            ? $text : null;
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
            'image-alt-unknown',
            'warning',
            'render-loss',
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
            'image-src-unknown',
            'warning',
            'render-loss',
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
            if ($owner !== null && str_ends_with($line, "\r") && !$this->lostUnder($owner[1])) {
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
            $this->emit($at === 0 || str_starts_with($line, '%%') ? $prefix : $prefix . $indent, $line);
        }
    }
}
