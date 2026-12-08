<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;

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
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LIST_LIST_ITEM_BLOCK_QUOTE = [NodeType::ListNode, NodeType::ListItem, NodeType::BlockQuote];

    /**
     * C2-B-157, C2-B-158, C2-B-198: the role a paragraph written as `$text` reads back with. The reader gives it to a
     * paragraph of one line that is a block image or display math, and keeps it when that is its one child besides
     * the comments of comment-only lines.
     *
     * @param string $text
     * @param array<mixed> $node
     *
     * @return string|null
     */
    private function readRole(string $text, \MarkupCarve\Carve\Ast\Node|array $node): ?string
    {
        $lines = explode("\n", rtrim($text, "\n"));
        $line = ltrim(array_shift($lines), " \t");
        $n = strlen($line);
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
        $read = $this->w->read;
        // A break, or text of only spaces and tabs, is no child of a one-line paragraph on read-back.
        $children = array_values(array_filter(
            $read->childList($node),
            fn (mixed $child): bool => !($child instanceof \MarkupCarve\Carve\Ast\Node || is_array($child)) || !$this->vanishes($child),
        ));
        $only = array_shift($children);
        foreach ($children as $child) {
            if (!$child instanceof \MarkupCarve\Carve\Ast\Node && !is_array($child) || !$read->is($child, NodeType::Comment)) {
                return null;
            }
        }

        return ($only instanceof \MarkupCarve\Carve\Ast\Node || is_array($only)) && $role !== null
            && $read->is($only, NodeType::from($role)) ? $role : null;
    }

    /**
     * @param array<mixed> $child
     *
     * @return bool
     */
    private function vanishes(\MarkupCarve\Carve\Ast\Node|array $child): bool
    {
        $read = $this->w->read;
        $type = $read->kind($child);
        $value = $read->string($child, 'value');

        return $type === NodeType::SoftBreak || $type === NodeType::HardBreak
            || ($type === NodeType::Text && $value !== null && trim($value, " \t") === '');
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param string $mark
     * @param string $indent
     *
     * @return string|null The written content, null when the leaf is lost.
     */
    private function textLeaf(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix, string $mark, string $indent): ?string
    {
        $read = $this->w->read;
        $children = $read->childList($node);
        $type = Kinds::name($node);
        // C2-W-151: content of only spaces and tabs that end its line is dropped, which leaves the leaf empty.
        if ($this->onlyBlankText($children)) {
            $this->w->lose($path, $type, null);

            return null;
        }
        if ($mark !== '') {
            $this->loseLeadingBlank($children, $path, $this->w);
        }
        $lines = count($this->w->lines);
        $this->attributeLine($node, $path, $prefix);
        if ($read->is($node, NodeType::Heading)) {
            // C2-B-154: behind a lead wider than the body column, a continuation still stands past the marker.
            $indent = str_repeat(' ', $this->leadColumns($prefix)) . $indent;
        }
        $this->w->lead = ($this->w->lead ?? $prefix) . $mark;
        $c = $this->context($children, $mark === '', $prefix);
        $c->headingHost = $type === 'heading';
        $outer = $this->w->takeSmartRun();
        $text = $this->inline->content($children, $path . '/children', $c, -1);
        if (Inline::endsInLoneEmptyText($children)) {
            $this->w->lose($path, $type, null);
        }
        if ($mark === '') {
            $idAbove = $this->w->read->hasId($node);
            $protected = FirstLine::lead($text, $children, $this->w->lead, $path, $this->w->repairTrace === null, $idAbove, $this->w->text);
            $kind = $this->w->repairTrace === null && $protected !== $text ? FirstLine::kind($text, $protected) : null;
            if ($kind !== null) {
                $c = $this->context($children, true, $prefix);
                $c->headingHost = $type === 'heading';
                $c->kinds = [$kind => true];
                $text = $this->inline->content($children, $path . '/children', $c, -1);
                $protected = FirstLine::lead($text, $children, $this->w->lead, $path, true, $idAbove, $this->w->text);
            }
            $this->recordLead($text, $protected, $children, $path, $idAbove);
            $text = $protected;
        }
        $text = $this->endContent($text, $children, $c);
        if ($mark === '' && $read->is($node, NodeType::Paragraph) && $this->metadataLead($children, $path, $text)) {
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
     * @param array<mixed> $children
     * @param string $path
     * @param bool $idAbove
     */
    private function recordLead(string $text, string $protected, array $children, string $path, bool $idAbove): void
    {
        if ($protected !== $text) {
            $this->w->text->unrecorded = true;
        }
        $first = $path . '/children/0';
        if (
            !$this->w->text->suppliedTree || $this->w->text->unrecorded || !isset($this->w->text->recorded[$first][0])
            || isset($this->w->text->recordedOwn[$first][0]) || !str_starts_with($text, '\\')
        ) {
            return;
        }
        $bare = substr($text, 1);
        if (FirstLine::lead($bare, $children, $this->w->lead, $path, false, $idAbove, $this->w->text) === $text) {
            $this->w->text->recordedSpelling[$first][0] = true;
        }
    }

    /**
     * A block opener can form across inline nodes, after their individual escape decisions. Try the earliest text
     * punctuation that keeps the whole emitted line a paragraph with the same children.
     *
     * @param string $text
     * @param array<mixed> $children
     * @param string|null $head
     * @param string $path
     * @param bool $idAbove Whether the attribute line above the paragraph holds an id.
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $context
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
    ): string {
        if (!self::mayOpenBlock($text)) {
            return $text;
        }
        // C2-W-092: a caret opens a caption line only with a following gap.
        // Its other continuations cannot change the paragraph's block kind.
        if ($text[0] === '^' && !in_array($text[1] ?? '', [' ', "\t", ''], true)) {
            return $text;
        }
        if (self::definitionOutOfPlace($text, $path, $idAbove)) {
            return $text;
        }
        $head ??= '';
        $key = null;
        if ($context?->leadMemo !== null) {
            $key = self::leadKey($head, $text, $children);
            if (isset($context->leadMemo[$key])) {
                return $context->leadMemo[$key];
            }
        }
        $first = $children[0] ?? null;
        $first = $first instanceof \MarkupCarve\Carve\Ast\Node || is_array($first) ? $first : [];
        $referenceLead = self::isReferenceLead($first, $text);
        $afterReference = $referenceLead ? (int)strpos($text, ']') + 1 : 0;
        $nested = $head === '' ? [] : self::containers($head . 'x', $context);
        $lead = self::readsAsParagraph($head . $text, $children, true, $nested)
            ? $text
            : self::escapedLead($text, $children, $head, $referenceLead, $afterReference, $nested);
        if ($key !== null) {
            $context->leadMemo[$key] = $lead;
        }

        return $lead;
    }

    /**
     * @param string $text
     */
    private static function isReferenceLead(\MarkupCarve\Carve\Ast\Node|array $first, string $text): bool
    {
        $read = new NodeRead();

        return $read->isAny($first, self::KINDS_FOOTNOTE_REF_LINK)
            && str_starts_with($text, '[') && str_contains($text, ']');
    }

    /**
     * Definition lines open only at document column zero, never inside a container (C2-B-081). Only a snippet
     * definition starts with `{$`, and an id on the attribute line above refuses it (C2-B-236).
     */
    public static function definitionOutOfPlace(string $text, string $path, bool $idAbove): bool
    {
        if ($text[0] !== '[' && !str_starts_with($text, '{$')) {
            return false;
        }

        return ($idAbove && $text[0] === '{') || preg_match('#^/children/[0-9]+$#', $path) !== 1;
    }

    /**
     * The memo key of a lead decision. The children are hashed one at a time: the serialized list of a long paragraph
     * is a string of several megabytes (carve-php#5722).
     *
     * @param string $head
     * @param string $text
     * @param array<mixed> $children
     *
     * @return string
     */
    private static function leadKey(string $head, string $text, array $children): string
    {
        $hash = hash_init('xxh128');
        hash_update($hash, $head . "\0" . $text . "\0" . count($children) . "\0");
        foreach ($children as $at => $child) {
            hash_update($hash, serialize($at) . serialize($child));
        }

        return hash_final($hash);
    }

    /**
     * The earliest escape of a text punctuation that keeps the line a paragraph with the same children.
     *
     * @param string $text
     * @param array<mixed> $children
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
        $leadText = ($first instanceof \MarkupCarve\Carve\Ast\Node || is_array($first)) && $read->is($first, NodeType::Text);
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            if ($i < $afterReference || !Text::isPunct($text[$i]) || ($i > 0 && $text[$i - 1] === '\\')) {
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
     * @param array<mixed> $children
     * @param string $head
     * @param bool $referenceLead
     * @param array<string> $nested
     *
     * @return string|null
     */
    private static function bothColons(string $candidate, array $children, string $head, bool $referenceLead, array $nested): ?string
    {
        if (!str_starts_with($candidate, '\\::')) {
            return null;
        }
        $both = '\\:\\:' . substr($candidate, 3);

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
     * @param array<mixed> $children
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
            $isParagraph = self::firstBlockIsParagraph(self::blocksOf($line . "\n"), $containers);

            return $isParagraph;
        }
        $parsed = Engine::parse($line . "\n");
        $tree = TreeEncoder::decoded($parsed, kinds: true);
        unset($parsed);
        $read = new NodeRead();
        $node = $read->childList($tree)[0] ?? null;
        foreach ($containers as $type) {
            if (!is_array($node) || $read->kind($node)?->value !== $type) {
                return false;
            }
            $node = $read->childList($node)[0] ?? null;
        }

        $isParagraph = $read->is($node, NodeType::Paragraph);

        if (!$isParagraph) {
            return false;
        }
        $actual = $read->childList($node);
        if (count($actual) !== count($children)) {
            return false;
        }
        foreach ($actual as $at => $child) {
            $expected = $children[$at] ?? null;
            if (!$expected instanceof \MarkupCarve\Carve\Ast\Node && !is_array($expected)
                || !$read->equal($child, $expected)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The block tree of a source without its inline pass: no later stage changes a block's kind, and the inline nodes
     * of a long paragraph cost far more than its blocks (carve-php#5664).
     */
    public static function blocksOf(string $source): Node
    {
        $sink = new TreeSink($source);
        (new BlockParser($sink))->parse($source);
        assert($sink->root !== null);

        return $sink->root;
    }

    /**
     * Whether the first block of a parsed line is a paragraph inside the given containers, outermost first.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param array<string> $containers
     */
    public static function firstBlockIsParagraph(Node $root, array $containers): bool
    {
        $node = $root->children[0] ?? null;
        foreach ($containers as $type) {
            if ($node === null || $node->type !== $type) {
                return false;
            }
            $node = $node->children[0] ?? null;
        }

        return $node !== null && $node->type === 'paragraph';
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
        if ($at === strlen($line) || ($line[$at] !== '>' && Markers::quickReject($line, $at, strlen($line)))) {
            if ($context !== null) {
                $context->containerMemo[$line] = [];
            }

            return [];
        }
        $tree = TreeEncoder::decoded(Engine::parse($line . "\n"), kinds: true);
        $read = new NodeRead();
        $node = $read->childList($tree)[0] ?? null;
        $types = [];
        while (is_array($node)) {
            $kind = $read->kind($node);
            if ($kind === null || !in_array($kind, self::KINDS_LIST_LIST_ITEM_BLOCK_QUOTE, true)) {
                break;
            }
            $types[] = $kind->value;
            $node = $read->childList($node)[0] ?? null;
        }

        if ($context !== null) {
            $context->containerMemo[$line] = $types;
        }

        return $types;
    }

    /**
     * C2-W-022: the line ending of a hard break at the end of the content is the line ending of the leaf.
     *
     * @param string $text
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function endContent(string $text, array $children, Context $c): string
    {
        $last = end($children);
        if (!is_array($last) || !$this->w->read->is($last, NodeType::HardBreak) || !str_ends_with($text, "\n")) {
            return $text;
        }
        // C2-I-102: in a hard-break block a line ending alone is no break at the end of the content.
        $spelled = str_ends_with($text, "\\\n") && (strlen($text) === 2 || $text[strlen($text) - 3] === "\n");

        return $c->bareBreaks && !$spelled ? substr($text, 0, -1) . '\\' : substr($text, 0, -1);
    }

    /**
     * C2-W-035: `=`, one per level, and one space; a continuation line stands at the content column.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function heading(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $level = $this->w->read->int($node, 'level') ?? 1;
        if ($level > 6) {
            $this->w->lose($path, 'heading', 'level');
            $level = 6;
        }
        $this->textLeaf($node, $path, $prefix, str_repeat('=', max(1, $level)) . ' ', str_repeat(' ', max(1, $level) + 1));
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

        return max(0, mb_strlen($lead, 'UTF-8') - mb_strlen(substr($lead, 0, $this->w->leadSkip), 'UTF-8') - mb_strlen($prefix, 'UTF-8'));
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
        if (!$node instanceof \MarkupCarve\Carve\Ast\Node && !is_array($node)) {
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
        $inlines = $block instanceof \MarkupCarve\Carve\Ast\Node || is_array($block) ? $read->childList($block) : [];
        $c = $this->context($inlines, false);
        $outer = $this->w->takeSmartRun();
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
        $this->w->lead = ($this->w->lead ?? $prefix) . '^ ';
        $this->w->emitLines($prefix, '  ', $content);
    }

    /**
     * C2-B-207: the top-level texts of a caption before its number mark that hold a `#`.
     *
     * @param array<mixed> $inlines
     * @param string $path
     *
     * @return array<string, true>
     */
    private function captionTexts(array $inlines, string $path): array
    {
        $read = $this->w->read;
        $texts = [];
        foreach ($inlines as $at => $inline) {
            $type = is_array($inline) ? $read->kind($inline) : null;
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
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<string>
     */
    private function valueLines(\MarkupCarve\Carve\Ast\Node|array $node, string $path): array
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
