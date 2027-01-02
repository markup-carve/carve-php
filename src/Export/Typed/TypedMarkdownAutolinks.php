<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Export\MarkdownAutolinks;
use MarkupCarve\Carve\Export\MarkdownSyntax;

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

    private TypedMarkdownNodes $nodes;

    public function __construct(private TypedMarkdownRun $run)
    {
        $this->nodes = $run->nodes;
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
     * The escapes of one line of text that no inline node holds.
     *
     * @return array<int, true>|null
     */
    public function ofText(string $text): ?array
    {
        $line = MarkdownSyntax::clean($text);
        if (!MarkdownAutolinks::isCandidate($line)) {
            return null;
        }
        preg_match_all('/[:.@]/', $line, $matches, PREG_OFFSET_CAPTURE);
        $escapes = [];
        foreach ($matches[0] as [, $at]) {
            if (MarkdownAutolinks::opensAutolink($line, $at)) {
                $escapes[$at] = true;
            }
        }

        return $escapes === [] ? null : $escapes;
    }

    /**
     * The text of a node that the profile does not admit.
     */
    private function degradedText(InlineContent $node): ?string
    {
        $profile = $this->run->profile;

        return $profile === null || !$node instanceof Node || $profile->allowsInline($node)
            ? null : MarkdownSyntax::clean($profile->inlineText($node));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    private function hasCandidate(array $list): bool
    {
        foreach ($list as $node) {
            $value = $this->degradedText($node) ?? $this->nodes->candidateText($node);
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
        $value = $this->degradedText($node) ?? $this->nodes->literal($node);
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
