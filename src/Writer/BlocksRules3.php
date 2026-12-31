<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\BlockOutline;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Block\OutlineSink;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait BlocksRules3
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_FOOTNOTE_REF_LINK = [NodeType::FootnoteRef, NodeType::Link];

    /**
     * C2-B-157, C2-B-158, C2-B-198: the role a paragraph written as `$text` reads back with. The reader gives it to a
     * paragraph of one line that is a block image or display math, and keeps it when that is its one child besides
     * the comments of comment-only lines.
     *
     * @param string $text
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    private function readRole(string $text, AstNode $node): ?string
    {
        $lines = explode("\n", rtrim($text, "\n"));
        $line = ltrim(array_shift($lines), " \t");
        // C2-B-010: the writer supplies LF, so one final CR becomes part of the line ending.
        $endsInCr = str_ends_with($line, "\r");
        $n = strlen($line) - (int)$endsInCr;
        if ($n === 0) {
            return null;
        }
        foreach ($lines as $below) {
            // C2-B-157: comment-only lines below the line leave the paragraph one line.
            if (preg_match('/^[ \t]*%%(?!%)/', $below) !== 1) {
                return null;
            }
        }
        $role = match (true) {
            LineShapes::isBlockImage($line, 0, $n) => 'image',
            LineShapes::isDisplayMath($line, 0, $n) => 'math',
            default => null,
        };
        if ($role === null) {
            return null;
        }
        $read = $this->w->read;
        // A break, or text of only spaces and tabs, is no child of a one-line paragraph on read-back.
        $children = [];
        $inlines = $read->childList($node);
        foreach ($inlines as $index => $child) {
            if (!$this->vanishes($child, $endsInCr, $inlines[$index + 1] ?? null)) {
                $children[] = $child;
            }
        }
        $only = array_shift($children);
        foreach ($children as $child) {
            if (!$child instanceof Comment) {
                return null;
            }
        }

        return $only instanceof AstNode && $read->is($only, NodeType::from($role)) ? $role : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $child
     * @param bool $endsInCr
     * @param \MarkupCarve\Carve\Ast\Node|null $next
     *
     * @return bool
     */
    private function vanishes(AstNode $child, bool $endsInCr, ?AstNode $next): bool
    {
        if (!$child instanceof ReadonlyText) {
            return $child instanceof SoftBreak || $child instanceof HardBreak;
        }
        $value = rtrim($child->value, " \t");
        if ($endsInCr && ($next === null || $next instanceof SoftBreak) && str_ends_with($value, "\r")) {
            $value = substr($value, 0, -1);
        }

        return trim($value, " \t") === '';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param string $mark
     * @param string $indent
     *
     * @return string|null The written content, null when the leaf is lost.
     */
    private function textLeaf(AstNode $node, string $path, string $prefix, string $mark, string $indent): ?string
    {
        $read = $this->w->read;
        $children = $read->leafChildren($node);
        $type = Kinds::name($node);
        // C2-W-151: content of only spaces and tabs that end its line is dropped, which leaves the leaf empty.
        $emptyText = $read->isPlainEmptyParagraph($node);
        if (($this->onlyBlankText($children) && !$emptyText) || $this->holdNoContent($node, $children)) {
            $this->w->lose($path, $type, null);

            return null;
        }
        if (
            $emptyText && ($this->blockDepth === 1 || ($this->looseListItemDepth > 0
            && $this->unspellableListLeadDepth === 0
            && !str_contains($prefix, Shape::QUOTE) && !str_ends_with($path, '/children/0')))
        ) {
            $this->w->lose($path . '/children/0', 'text', null);
        }
        // C2-B-236: a snippet value keeps the blanks behind the marker's one space.
        if ($mark !== '' && !$node instanceof SnippetDefinition) {
            $this->loseLeadingBlank($children, $path, $this->w);
        }
        $lines = count($this->w->lines);
        if (!$node instanceof DefinitionTerm || $this->w->openingTerm === $path) {
            $this->attributeLine($node, $path, $prefix);
        }
        if ($node instanceof Heading) {
            // C2-B-154: behind a lead wider than the body column, a continuation still stands past the marker.
            $indent = str_repeat(' ', $this->leadColumns($prefix)) . $indent;
        }
        $this->w->lead = ($this->w->lead ?? $prefix) . $mark;
        if ($node instanceof Paragraph && $this->w->repairTrace !== null) {
            $this->w->repairTrace->paragraphStarts[$path] = [count($this->w->lines), strlen($this->w->lead)];
        }
        $attributed = $read->is($node, NodeType::Paragraph) && BraceBlock::of($node) !== '';
        $c = $this->context($children, $mark === '', $prefix);
        $c->headingHost = $type === 'heading';
        $c->inSnippet = $node instanceof SnippetDefinition;
        $c->attributed = $attributed;
        $outer = $this->w->takeSmartRun();
        $text = $this->inline->content($children, $path . '/children', $c, -1);
        if ($mark === '') {
            $idAbove = $this->w->read->hasId($node);
            // C2-B-190: a quote mark cannot open another container at the cap, even inside a list or another host.
            if ($c->owner === 'quote' && str_starts_with($text, Shape::QUOTE) && $c->atBlockCap()) {
                $protected = $text;
            } else {
                $traceFree = $this->w->repairTrace === null;
                $depth = $c->cappedDepth();
                $protected = FirstLine::lead($text, $children, $this->w->lead, $path, $traceFree, $idAbove, $this->w->text, $depth);
            }
            $kind = $this->w->repairTrace === null && $protected !== $text ? FirstLine::kind($text, $protected) : null;
            if ($kind !== null) {
                $c = $this->context($children, true, $prefix);
                $c->headingHost = $type === 'heading';
                $c->attributed = $attributed;
                $c->kinds = [$kind => true];
                $text = $this->inline->content($children, $path . '/children', $c, -1);
                $protected = FirstLine::lead($text, $children, $this->w->lead, $path, true, $idAbove, $this->w->text, $c->cappedDepth());
            }
            $this->recordLead($text, $protected, $children, $path, $idAbove, $c->cappedDepth());
            $text = $protected;
        }
        $text = $this->endContent($text, $children, $c);
        $this->loseEnd($children, $path);
        if ($mark === '' && $node instanceof Paragraph && $this->metadataLead($children, $path, $text)) {
            $text = $this->metadataLeadText($node, $path, $text, count($this->w->lines) > $lines);
        }
        if ($this->w->takeSmartRun()) {
            SmartReadBack::leafReadBack($this->w, $children, $text, $path, $type, $mark, $indent);
        }
        $this->w->smartRun = $outer;
        $this->w->emitLines($prefix, $indent, $text);

        return $text;
    }

    /**
     * Records for `Writer::bareRepeats()` whether a write without escapes protects the lead as the local write did: the
     * backslash of its first text is one the lead takes in either form.
     *
     * @param string $text
     * @param string $protected
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     * @param bool $idAbove
     * @param int $depth `Context::cappedDepth()`.
     */
    private function recordLead(string $text, string $protected, array $children, string $path, bool $idAbove, int $depth): void
    {
        if ($protected !== $text) {
            $this->w->text->unrecorded = true;
        }
        $first = $path . '/children/0';
        if (
            !$this->w->text->suppliedTree || $this->w->text->unrecorded || !isset($this->w->text->recorded[$first][0])
            || isset($this->w->text->recordedOwn[$first][0]) || !str_starts_with($text, Atom::ESCAPE)
        ) {
            return;
        }
        $bare = substr($text, 1);
        if (FirstLine::lead($bare, $children, $this->w->lead, $path, false, $idAbove, $this->w->text, $depth) === $text) {
            $this->w->text->recordedSpelling[$first][0] = true;
        }
    }

    /**
     * A block opener can form across inline nodes, after their individual escape decisions. Try the earliest text
     * punctuation that keeps the whole emitted line a paragraph with the same children.
     *
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string|null $head
     * @param string $path
     * @param bool $idAbove Whether the attribute line above the paragraph holds an id.
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $context
     * @param int $depth `Context::cappedDepth()`.
     *
     * @return string
     */
    public static function protectParagraphLead(
        string $text,
        array $children,
        ?string $head,
        string $path,
        bool $idAbove = false,
        ?TextWriteContext $context = null,
        int $depth = 0,
    ): string {
        if (!self::mayOpenBlock($text)) {
            return $text;
        }
        // C2-W-092: a caret opens a caption line only with a following gap.
        // Its other continuations cannot change the paragraph's block kind.
        if ($text[0] === Shape::CAPTION && !in_array($text[1] ?? '', [' ', "\t", ''], true)) {
            return $text;
        }
        if (self::definitionOutOfPlace($text, $path, $idAbove)) {
            return $text;
        }
        $head ??= '';
        $key = null;
        if ($context?->leadMemo !== null) {
            $key = $depth . ' ' . self::leadKey($head, $text, $children, $context->nodeKeys);
            if (isset($context->leadMemo[$key])) {
                return $context->leadMemo[$key];
            }
        }
        $first = $children[0] ?? null;
        $referenceLead = self::isReferenceLead($first instanceof AstNode ? $first : null, $text);
        $afterReference = $referenceLead ? (int)strpos($text, Atom::CLOSE) + 1 : 0;
        $nested = $head === '' ? [] : self::containers($head . 'x', $context);
        // An escape can only turn the line into a paragraph, so the depth decides nothing for the escaped forms.
        $lead = self::blocksOf($head . $text . "\n", max(0, $depth - count($nested)))->firstIsParagraph($nested)
            ? $text
            : self::escapedLead($text, $children, $head, $referenceLead, $afterReference, $nested);
        if ($key !== null) {
            $context->leadMemo[$key] = $lead;
        }

        return $lead;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|null $first
     * @param string $text
     */
    private static function isReferenceLead(?AstNode $first, string $text): bool
    {
        $read = new NodeRead();

        return $read->isAny($first, self::KINDS_FOOTNOTE_REF_LINK)
            && str_starts_with($text, Atom::OPEN) && str_contains($text, Atom::CLOSE);
    }

    /**
     * Definition lines open only at document column zero, never inside a container (C2-B-081). Only a snippet
     * definition starts with `{$`, and an id on the attribute line above refuses it (C2-B-236).
     */
    public static function definitionOutOfPlace(string $text, string $path, bool $idAbove): bool
    {
        if ($text[0] !== Atom::OPEN && !str_starts_with($text, Position::SNIPPET_OPEN)) {
            return false;
        }

        return ($idAbove && $text[0] === Marks::LBRACE) || preg_match('#^/children/[0-9]+$#', $path) !== 1;
    }

    /**
     * The memo key of a lead decision. The children are hashed one at a time: the serialized list of a long paragraph
     * is a string of several megabytes (carve-php#5722).
     *
     * @param string $head
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Writer\NodeKeys $keys
     *
     * @return string
     */
    private static function leadKey(string $head, string $text, array $children, NodeKeys $keys): string
    {
        $hash = hash_init('xxh128');
        hash_update($hash, $head . "\0" . $text . "\0" . count($children) . "\0");
        foreach ($children as $at => $child) {
            hash_update($hash, serialize($at) . $keys->of($child));
        }

        return hash_final($hash);
    }

    /**
     * The earliest escape of a text punctuation that keeps the line a paragraph with the same children.
     *
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $head
     * @param bool $referenceLead
     * @param int $afterReference
     * @param array<string> $nested
     *
     * @return string
     */
    private static function escapedLead(
        string $text,
        array $children,
        string $head,
        bool $referenceLead,
        int $afterReference,
        array $nested,
    ): string {
        // C2-W-078: an ordered marker beside a smart punctuation run that reads back as other nodes keeps no escape
        // with the same children. The first one that keeps the paragraph is written, and the read-back reports the run.
        $paragraph = null;
        $marker = ctype_alnum($text[0]);
        $read = new NodeRead();
        $first = $children[0] ?? null;
        $leadText = ($first instanceof AstNode) && $first instanceof ReadonlyText;
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            if ($i < $afterReference || !Text::isPunct($text[$i]) || ($i > 0 && $text[$i - 1] === Atom::ESCAPE)) {
                continue;
            }
            $candidate = substr($text, 0, $i) . '\\' . substr($text, $i);
            $isParagraph = false;
            if (self::readsAsParagraph($head . $candidate, $children, $referenceLead, $nested, $isParagraph)) {
                return $candidate;
            }
            // C2-W-088, C2-W-090: the line kind is the first punctuation that keeps the paragraph; an inline construct
            // the escape uncovers is the next round's kind, not a reason to escape elsewhere.
            if ($isParagraph && $i === 0 && $leadText) {
                return self::bothColons($candidate, $children, $head, $referenceLead, $nested) ?? $candidate;
            }
            if ($isParagraph && $marker) {
                $paragraph ??= $candidate;
            }
        }

        return $paragraph ?? $text;
    }

    /**
     * C2-B-238, C2-I-129: behind an escaped colon the next one can open an inline extension, so a leaf extension line
     * takes a backslash on both colons.
     *
     * @param string $candidate
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $head
     * @param bool $referenceLead
     * @param array<string> $nested
     *
     * @return string|null
     */
    private static function bothColons(string $candidate, array $children, string $head, bool $referenceLead, array $nested): ?string
    {
        if (!str_starts_with($candidate, Atom::ESCAPE . Shape::TERM)) {
            return null;
        }
        $both = str_repeat(Atom::ESCAPE . Shape::COLON, Shape::TERM_LENGTH) . substr($candidate, 1 + Shape::TERM_LENGTH);

        return self::readsAsParagraph($head . $both, $children, $referenceLead, $nested) ? $both : null;
    }

    public static function mayOpenBlock(string $text): bool
    {
        if ($text === '' || str_contains($text, "\n")) {
            return false;
        }

        // C2-B-036: an ordered marker opens with a letter or a digit.
        $n = strlen($text);

        return Text::isPunct($text[0])
            || (ctype_alnum($text[0]) && !Markers::quickReject($text, 0, $n) && Markers::read($text, 0, $n) !== null);
    }

    /**
     * @param string $line
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param bool $allowUnresolvedReference
     * @param array<string> $containers The containers the line's head opens, which the paragraph stands in.
     * @param bool $isParagraph Set to whether the line reads as a paragraph, whatever its children.
     */
    private static function readsAsParagraph(
        string $line,
        array $children,
        bool $allowUnresolvedReference = false,
        array $containers = [],
        bool &$isParagraph = false,
    ): bool {
        if ($allowUnresolvedReference) {
            $isParagraph = self::blocksOf($line . "\n")->firstIsParagraph($containers);

            return $isParagraph;
        }
        $read = new NodeRead();
        $node = $read->childList((new ReadbackParse())->tree($line . "\n"))[0] ?? null;
        foreach ($containers as $type) {
            if (!$node instanceof AstNode || $node->type()->value !== $type) {
                return false;
            }
            $node = $read->childList($node)[0] ?? null;
        }

        $isParagraph = $node instanceof Paragraph;

        if (!$isParagraph) {
            return false;
        }
        $actual = $read->childList($node);
        if (count($actual) !== count($children)) {
            return false;
        }
        foreach ($actual as $at => $child) {
            $expected = $children[$at] ?? null;
            if (
                !$expected instanceof AstNode
                || !$read->equal($child, $expected)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The block outline of a source without its inline pass: no later stage changes a block's kind, and the inline
     * nodes of a long paragraph cost far more than its blocks (carve-php#5664).
     *
     * @param string $source
     * @param int $depth The containers around the source that count toward the depth cap (C2-B-190).
     */
    public static function blocksOf(string $source, int $depth = 0): BlockOutline
    {
        return OutlineSink::read($source, depth: $depth)[0];
    }

    /**
     * The list, item and quote containers the first block of a line opens, outermost first.
     *
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $context
     *
     * @return array<string>
     */
    public static function containers(string $line, ?TextWriteContext $context = null): array
    {
        if (isset($context?->containerMemo[$line])) {
            return $context->containerMemo[$line];
        }
        if ($context !== null && count($context->containerMemo) >= 256) {
            $context->containerMemo = [];
        }
        $at = strspn($line, " \t");
        if ($at === strlen($line) || ($line[$at] !== Shape::QUOTE && Markers::quickReject($line, $at, strlen($line)))) {
            if ($context !== null) {
                $context->containerMemo[$line] = [];
            }

            return [];
        }
        $node = Carve::parse($line . "\n", positions: false)->children[0] ?? null;
        $types = [];
        while ($node instanceof ListNode || $node instanceof ListItem || $node instanceof BlockQuote) {
            $types[] = $node->type()->value;
            $node = $node->children[0] ?? null;
        }

        if ($context !== null) {
            $context->containerMemo[$line] = $types;
        }

        return $types;
    }

    /**
     * C2-W-020, C2-W-022: the line ending of the leaf ends its last line, so a break or an empty text behind the content
     * adds no line of its own.
     *
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function endContent(string $text, array $children, Context $c): string
    {
        if (!str_ends_with($text, "\n")) {
            return $text;
        }
        $text = rtrim($text, "\n");
        if (!$c->bareBreaks || $this->w->read->endBreak($children, '') === null) {
            return $text;
        }
        // C2-I-102: in a hard-break block a line ending alone is no break at the end of the content.
        $spelled = str_ends_with($text, Atom::ESCAPE) && (strlen($text) === 1 || str_contains("\n \t", $text[strlen($text) - 2]));

        return $spelled ? $text : $text . Atom::ESCAPE;
    }

    /**
     * C2-W-117: reports the soft breaks and the empty texts behind the content of a leaf. A text beside them coalesces
     * with an empty one (C2-A-040).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     */
    private function loseEnd(array $children, string $path): void
    {
        $empty = [];
        $breaks = false;
        for ($at = count($children) - 1; $at >= 0; $at--) {
            $node = $children[$at];
            if ($node instanceof SoftBreak) {
                $this->loseTexts($empty);
                $this->w->lose($path . '/children/' . $at, 'soft_break', null);
                [$empty, $breaks] = [[], true];
            } elseif ($node instanceof ReadonlyText && $node->value === '') {
                $empty[] = $path . '/children/' . $at;
            } else {
                break;
            }
        }
        if ($breaks && !($children[$at] ?? null) instanceof ReadonlyText) {
            $this->loseTexts($empty);
        }
    }

    /**
     * A lost text has no loss of its value.
     *
     * @param list<string> $paths
     */
    private function loseTexts(array $paths): void
    {
        foreach ($paths as $path) {
            $this->w->takeBackLoss($path . '/value');
            $this->w->lose($path, 'text', null);
        }
    }

    /**
     * C2-W-035: `=`, one per level, and one space; a continuation line stands at the content column.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function heading(AstNode $node, string $path, string $prefix): void
    {
        $level = $this->w->read->int($node, 'level') ?? 1;
        if ($level > Shape::HEADING_MAX) {
            $this->w->lose($path, 'heading', 'level');
            $level = Shape::HEADING_MAX;
        }
        $this->textLeaf($node, $path, $prefix, str_repeat(Position::HEADING, max(Shape::HEADING_MIN, $level))
            . ' ', str_repeat(' ', max(Shape::HEADING_MIN, $level) + 1));
    }

    /**
     * How many columns (C2-B-003) the pending lead reaches past `prefix`, or 0 without a lead.
     *
     * @param string $prefix
     *
     * @return int
     */
    private function leadColumns(string $prefix): int
    {
        $lead = $this->w->lead;
        if ($lead === null) {
            return 0;
        }

        return max(0, $this->columnsOf($lead) - $this->w->leadSkip - mb_strlen($prefix, 'UTF-8'));
    }

    /**
     * `Utf8::columnBehind()` for a whole well-formed string from column 0, without a step per character.
     *
     * @param string $s
     *
     * @return int
     */
    private function columnsOf(string $s): int
    {
        $column = 0;
        $length = strlen($s);
        for ($at = 0; $at < $length; $at++) {
            $run = strcspn($s, "\t", $at);
            $column += $run === 0 ? 0 : mb_strlen(substr($s, $at, $run), 'UTF-8');
            $at += $run;
            if ($at < $length) {
                $column += 4 - $column % 4;
            }
        }

        return $column;
    }

    /**
     * C2-W-053: `^`, one space and the content, directly below the block.
     *
     * @param mixed $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function caption(mixed $node, string $path, string $prefix): void
    {
        if (!$node instanceof AstNode) {
            return;
        }
        $read = $this->w->read;
        $children = $read->children($node);
        if ($children === null ? !$read->has($node, 'children') : $children === []) {
            $this->w->lose($path, 'caption', null);

            return;
        }
        if ($read->has($node, 'short')) {
            $this->w->lose($path, 'caption', 'short');
        }
        $block = $children[0] ?? null;
        $inlines = $block instanceof AstNode ? $read->leafChildren($block) : [];
        $c = $this->context($inlines, false);
        $outer = $this->w->takeSmartRun();
        $c->inCaption = true;
        $outerTexts = $this->w->text->captionTexts;
        $this->w->text->captionTexts = $this->captionTexts($inlines, $path . '/children/0/children');
        try {
            $content = $this->inline->content($inlines, $path . '/children/0/children', $c, -1);
        } finally {
            $this->w->text->captionTexts = $outerTexts;
        }
        if ($this->w->takeSmartRun()) {
            SmartReadBack::leafReadBack($this->w, $inlines, $content, $path . '/children/0', 'caption');
        }
        $this->w->smartRun = $outer;
        $this->w->lead = ($this->w->lead ?? $prefix) . Shape::CAPTION . ' ';
        $this->w->emitLines($prefix, '  ', $this->endContent($content, $inlines, $c));
    }

    /**
     * C2-B-207: the top-level texts of a caption before its number mark that hold a `#`.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $inlines
     * @param string $path
     *
     * @return array<string, true>
     */
    private function captionTexts(array $inlines, string $path): array
    {
        $read = $this->w->read;
        $texts = [];
        foreach ($inlines as $at => $inline) {
            $type = $read->kind($inline);
            if ($type === NodeType::CaptionNumber) {
                break;
            }
            if ($type === NodeType::Text && str_contains($read->value($inline), '#')) {
                $texts[$path . '/' . $at] = true;
            }
        }

        return $texts;
    }

    /**
     * The lines of a verbatim value. C2-W-033: a value with no final line break is written with one.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<string>
     */
    private function valueLines(AstNode $node, string $path): array
    {
        $value = $this->w->read->value($node);
        if ($value === '') {
            return [];
        }
        $lines = explode("\n", $value);
        if (end($lines) === '') {
            array_pop($lines);
        } else {
            $this->w->lose($path, Kinds::name($node), 'value');
        }

        return $lines;
    }
}
