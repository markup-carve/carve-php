<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Image;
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

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     *
     * @return array<int, array<int, true>>|null Positions by the `spl_object_id` of their node.
     */
    public static function escapes(array $list): ?array
    {
        $line = new self();
        if (!$line->hasCandidate($list)) {
            return null;
        }
        foreach ($list as $node) {
            $line->addInline($node);
        }
        $escapes = [];
        foreach ($line->spots as [$node, $local, $global]) {
            if (MarkdownAutolinks::opensAutolink($line->view, $global)) {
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
            $value = TypedMarkdownNodes::candidateText($node);
            if ($value !== null ? MarkdownAutolinks::isCandidate($value) : $this->hasCandidate(TypedMarkdownNodes::children($node) ?? [])) {
                return true;
            }
        }

        return false;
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
        $value = TypedMarkdownNodes::literal($node);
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
        $children = $opaque ? null : TypedMarkdownNodes::children($node);
        if ($node instanceof Span) {
            foreach ($children ?? [] as $child) {
                $this->addInline($child);
            }
        } elseif ($children === null) {
            $this->view .= '~';
        } else {
            $delimited = TypedMarkdownNodes::delimiter($node) !== null;
            $this->view .= $delimited ? '*' : '<';
            foreach ($children as $child) {
                $this->addInline($child);
            }
            $this->view .= $delimited ? '*' : '>';
        }
    }
}
