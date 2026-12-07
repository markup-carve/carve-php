<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Html\Escape;

/**
 * Includes from readonly nodes: an expanded include writes its blocks in its place, an unexpanded one its directive as
 * a paragraph (C2-H-133, C2-H-171, C2-N-074).
 *
 * @internal
 */
final class TypedIncludes
{
    public function __construct(private TypedHtmlRenderer $r)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function flatten(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node instanceof IncludeNode && $node->children !== null && $this->r->flattens($node)) {
                $this->r->expandedInclude();
                array_push($out, ...$this->flatten($node->children));
            } else {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * C2-N-074: an expanded include writes its blocks; an unexpanded one its directive, then its caption as C2-H-165
     * writes the caption of a degraded block.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function block(IncludeNode $node, int $depth): string
    {
        // Lists of blocks flatten an expanded include; a figure group, a note or a cell meets it as one block.
        if ($node->children !== null) {
            $this->r->expandedInclude();

            return implode("\n", $this->r->blocks($node->children, $depth));
        }
        $html = $this->unexpanded($node, $depth, false);
        if ($node->caption !== null) {
            $this->r->scanNotes();
        }
        foreach ($node->caption->children ?? [] as $block) {
            $inlines = $block instanceof Paragraph ? $block->children : throw new UnsupportedNode();
            $html .= "\n" . $this->r->pad($depth) . '<p>' . Escape::text($this->r->plainOf($inlines)) . '</p>';
        }

        return $html;
    }

    /**
     * C2-H-133: the directive as text in a paragraph, reported as unresolved.
     */
    public function unexpanded(IncludeNode $node, int $depth, bool $bare): string
    {
        $spelled = new TypedIncludeText();
        $log = $this->r->log();
        if ($log->tracking) {
            $log->loss('include-unresolved', 'warning', ['path' => $spelled->shownPath($node)], $node->pos?->file);
        }
        $text = Escape::text($spelled->text($node));

        if ($bare) {
            return $this->r->pad($depth) . $text;
        }
        // C2-H-016: the paragraph of an unexpanded include is the element of a block node.
        $line = $this->r->line($node->pos);

        return $this->r->pad($depth) . ($line === null ? '<p>' : '<p data-source-line="' . $line . '">') . $text . '</p>';
    }
}
