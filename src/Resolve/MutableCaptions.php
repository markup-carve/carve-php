<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Extension\ClaimedFence;
use MarkupCarve\Carve\Node;
use function count;
use function in_array;
use function is_string;

/**
 * Resolution methods for the mutable tree.
 *
 * @internal
 */
trait MutableCaptions
{
    /**
     * C2-H-149, C2-H-150, C2-H-170: caption numbers per sequence key, in document order, a node before
     * the nodes inside it; footnote bodies after the body in note order.
     *
     * @return void
     */
    private function captions(): void
    {
        foreach ($this->body as [$from, $to]) {
            $this->captionsIn($from, $to);
        }
        foreach ($this->notes as $note) {
            if ($note->kind === NodeType::Footnote) {
                $at = $this->pos[spl_object_id($note)];
                foreach ($this->noteRanges->ofNote($at, $this->end[$at]) as [$from, $to]) {
                    $this->captionsIn($from, $to);
                }
            }
        }
    }

    /**
     * C2-H-151: inside a captioned block or group whose caption has a mark, an equation's number
     * belongs to that caption.
     *
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function captionsIn(int $at, int $to): void
    {
        $panels = [];
        $ownedUntil = $at;
        $list = $this->numbered;
        $count = count($list);
        for ($c = Walk::firstAtOrAfter($list, $at); $c < $count && $list[$c] < $to; $c++) {
            $i = $list[$c];
            $node = $this->nodes[$i];
            $kind = $node->kind;
            $caption = $kind === NodeType::BlockExtension ? ClaimedFence::caption($node) : $node->caption();
            if ($caption instanceof Node) {
                $mark = self::captionMark($caption);
                if ($mark !== null) {
                    if (!isset($panels[spl_object_id($node)])) {
                        $mark[0]->f['n'] = $this->next(self::labelKey($mark[1], $this->o->symbols, $this->o->textQuotes()));
                        $id = $node->kind === NodeType::IncludeNode ? null : self::idOf($node);
                        if ($id !== null) {
                            $this->referenceTargets->id($id);
                        }
                    }
                    if ($this->end[$i] > $ownedUntil) {
                        $ownedUntil = $this->end[$i];
                    }
                }
            }
            if (
                $kind === NodeType::Math && $i >= $ownedUntil && ($node->f['display'] ?? false) === true
                && is_string($node->f['numberPrefix'] ?? null)
            ) {
                $node->f['number'] = $this->next($node->f['numberPrefix']);
            }
            if ($kind === NodeType::FigureGroup) {
                $this->markPanels($node, $panels);
            }
        }
    }

    /**
     * C2-H-066: a panel of a figure group takes no number.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int, bool> $panels
     */
    private function markPanels(Node $node, array &$panels): void
    {
        $caption = $node->caption();
        $numbered = $caption instanceof Node && self::captionMark($caption) !== null;
        foreach ($node->children ?? [] as $child) {
            if (self::isPanel($child)) {
                $panels[spl_object_id($child)] = true;
                if ($numbered) {
                    $id = self::idOf($child);
                    if ($id !== null) {
                        $this->referenceTargets->id($id);
                    }
                }
            }
        }
    }

    public static function isPanel(Node $node): bool
    {
        $kinds = [NodeType::Paragraph, NodeType::CodeBlock, NodeType::BlockQuote, NodeType::Math, NodeType::BlockExtension];

        return $node->kind === NodeType::Table || in_array($node->kind, $kinds, true)
            && ($node->kind === NodeType::BlockExtension ? ClaimedFence::caption($node) : $node->caption()) instanceof Node;
    }

    /**
     * @param string $key
     *
     * @return int
     */
    private function next(string $key): int
    {
        $this->sequence[$key] = ($this->sequence[$key] ?? 0) + 1;

        return $this->sequence[$key];
    }

    /**
     * The caption number mark and the label before it (C2-B-207): the first `caption_number` in the
     * top-level inline content of the caption.
     *
     * @param \MarkupCarve\Carve\Node $caption
     *
     * @return array{0: \MarkupCarve\Carve\Node, 1: array<\MarkupCarve\Carve\Node>}|null
     */
    public static function captionMark(Node $caption): ?array
    {
        foreach ($caption->children ?? [] as $block) {
            $before = [];
            foreach ($block->children ?? [] as $inline) {
                if ($inline->kind === NodeType::CaptionNumber) {
                    return [$inline, $before];
                }
                $before[] = $inline;
            }
        }

        return null;
    }

    /**
     * C2-B-208: the plain text of the label without trailing whitespace.
     *
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $label
     * @param array<string, string> $symbols
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     *
     * @return string
     */
    public static function labelKey(array $label, array $symbols, ?array $quotes = null): string
    {
        return rtrim(PlainText::of($label, $symbols, quotes: $quotes), " \t\n\r\u{00A0}");
    }
}
