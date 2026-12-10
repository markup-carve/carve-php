<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Export\MarkdownAutolinks;

/**
 * MarkdownAutolinks over readonly inlines: the byte positions of literal text that would open a GFM autolink.
 *
 * @internal
 */
final class TypedMarkdownAutolinks
{
    private string $view = '';

    /**
     * @var array<array{0: \MarkupCarve\Carve\Ast\InlineContent, 1: int, 2: int}>
     */
    private array $spots = [];

    public function __construct(private TypedMarkdownNodes $nodes)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     *
     * @return array<int, array<int, true>>|null Positions by the `spl_object_id` of their node.
     */
    public function escapes(array $list): ?array
    {
        if (!$this->hasCandidate($list)) {
            return null;
        }
        $this->view = '';
        $this->spots = [];
        foreach ($list as $node) {
            $this->addInline($node);
        }
        $escapes = [];
        foreach ($this->spots as [$node, $local, $global]) {
            if (MarkdownAutolinks::opensAutolink($this->view, $global)) {
                $escapes[spl_object_id($node)][$local] = true;
            }
        }

        return $escapes === [] ? null : $escapes;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    private function hasCandidate(array $list): bool
    {
        foreach ($list as $node) {
            $value = $this->nodes->candidateText($node);
            $inner = $value !== null ? [] : ($this->nodes->extensions && $node instanceof InlineExtension
                ? $this->nodes->extensionContent($node) : $this->nodes->children($node) ?? []);
            if ($value !== null ? MarkdownAutolinks::isCandidate($value) : $this->hasCandidate($inner)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Markdown::flattenedInlines(): the inlines a span or an inline extension writes with no markup around them.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flat(InlineContent $node): ?array
    {
        return match (true) {
            $node instanceof Span => $node->children,
            $node instanceof InlineExtension => $this->nodes->extensionContent($node),
            default => null,
        };
    }

    private function addLiteral(InlineContent $node, string $value): void
    {
        // A symbol keeps its colons: 0.1 wrote `:name:` as it stands.
        if (!$node instanceof Symbol && MarkdownAutolinks::isCandidate($value)) {
            preg_match_all('/[:.@]/', $value, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $at]) {
                $this->spots[] = [$node, $at, strlen($this->view) + $at];
            }
        }
        $this->view .= $value;
    }

    private function addInline(InlineContent $node): void
    {
        $value = $this->nodes->literal($node);
        if ($value !== null) {
            $this->addLiteral($node, $value);

            return;
        }
        if ($node instanceof SoftBreak || $node instanceof HardBreak) {
            $this->view .= "\n";

            return;
        }
        if ($node instanceof Comment) {
            return;
        }
        $opaque = $node instanceof Link || $node instanceof Image || $node instanceof Autolink;
        $children = $opaque ? null : $this->nodes->children($node);
        $flat = $node instanceof Span || ($this->nodes->extensions && $node instanceof InlineExtension) ? $this->flat($node) : null;
        if ($flat !== null) {
            foreach ($flat as $child) {
                $this->addInline($child);
            }
        } elseif ($children === null) {
            $this->view .= '~';
        } else {
            $delimited = $this->nodes->delimiter($node) !== null;
            $this->view .= $delimited ? '*' : '<';
            foreach ($children as $child) {
                $this->addInline($child);
            }
            $this->view .= $delimited ? '*' : '>';
        }
    }
}
