<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Export\MarkdownSyntax;

/**
 * The literal underscores of a readonly inline list that could pair across its nodes (Markdown::inlineUnderscorePairs()).
 *
 * @internal
 */
final class TypedMarkdownUnderscores
{
    private string $view = '';

    /**
     * @var array<array{int, int, int}>
     */
    private array $marks = [];

    public function __construct(private TypedMarkdownNodes $nodes)
    {
    }

    /**
     * Markdown::underscoreScan(): the underscores of the literals and raw HTML of `$children`, counted up to 2.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param bool $opaque Set where the scan meets an inline extension, whose fallback may write lists it does not reach.
     * @param int $count
     */
    public function count(array $children, bool &$opaque, int $count = 0): int
    {
        foreach ($children as $node) {
            $value = match (true) {
                $node instanceof Text, $node instanceof LiteralInline => $node->value,
                $node instanceof Tag, $node instanceof Symbol => $node->name,
                $node instanceof CitationGroup => $node->raw,
                $node instanceof Mention => $node->label ?? '@' . $node->target,
                $node instanceof RawInline => $node->format === 'html' ? $node->value : '',
                default => null,
            };
            if ($value !== null) {
                $count += substr_count($value, '_');
            } else {
                $opaque = $opaque || ($this->nodes->extensions && $node instanceof InlineExtension);
                $count = $this->count($this->nodes->children($node) ?? [], $opaque, $count);
            }
            if ($count > 1) {
                return $count;
            }
        }

        return $count;
    }

    /**
     * Byte positions of the underscores that need an escape, by the `spl_object_id` of their node.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     *
     * @return array<int, array<int, true>>|null
     */
    public function pairs(array $list): ?array
    {
        $this->view = '';
        $this->marks = [];
        $this->add($list);
        if ($this->marks === []) {
            return null;
        }
        $paired = MarkdownSyntax::pairedUnderscores($this->view);
        if ($paired === []) {
            return null;
        }
        $byNode = [];
        foreach ($this->marks as [$id, $local, $global]) {
            if (isset($paired[$global])) {
                $byNode[$id][$local] = true;
            }
        }

        return $byNode;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private function add(array $children): void
    {
        foreach ($children as $node) {
            $value = $this->nodes->literal($node);
            if ($value !== null) {
                $id = spl_object_id($node);
                for ($at = strpos($value, '_'); $at !== false; $at = strpos($value, '_', $at + 1)) {
                    $this->marks[] = [$id, $at, strlen($this->view) + $at];
                }
                $this->view .= $value;
            } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
                $this->view .= "\n";
            } elseif ($node instanceof RawInline && $node->format === 'html') {
                $this->view .= MarkdownSyntax::underscorePairingView(MarkdownSyntax::escapeRawHtml($node->value));
            } elseif (!$node instanceof Comment) {
                $this->addContainer($node);
            }
        }
    }

    private function addContainer(InlineContent $node): void
    {
        $children = $this->nodes->children($node);
        if ($children === null) {
            // A generated inline may end in punctuation; its unknown edge counts as punctuation so marks cannot pair.
            $this->view .= '~';

            return;
        }
        $flattened = $node instanceof Span || ($this->nodes->extensions && $node instanceof InlineExtension);
        $this->view .= $flattened ? '' : '~';
        $this->add($children);
        $this->view .= $flattened ? '' : '~';
    }
}
