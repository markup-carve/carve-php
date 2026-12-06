<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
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
            if ($node instanceof IncludeNode && $node->children !== null) {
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
     * C2-H-133: the directive as text in a paragraph. It is reported as unresolved, which under `strictLosses` the
     * engine path does.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function unexpanded(IncludeNode $node, int $depth, bool $bare): string
    {
        if ($this->r->strict()) {
            throw new UnsupportedNode();
        }
        $text = Escape::text($this->text($node));

        if ($bare) {
            return $this->r->pad($depth) . $text;
        }
        // C2-H-016: the paragraph of an unexpanded include is the element of a block node.
        $line = $this->r->line($node->pos);

        return $this->r->pad($depth) . ($line === null ? '<p>' : '<p data-source-line="' . $line . '">') . $text . '</p>';
    }

    /**
     * HtmlRenderer::includeText(): the path, the section, the options in their order, then the invalid options.
     */
    private function text(IncludeNode $node): string
    {
        $parts = ['{{', $this->path($node->path)];
        if ($node->section !== null) {
            $parts[] = '#' . $node->section;
        }
        if ($node->options !== null) {
            array_push($parts, ...$this->options($node->options));
        }
        foreach ($node->invalid ?? [] as $invalid) {
            $parts[] = $invalid;
        }
        $parts[] = '}}';

        return implode(' ', $parts);
    }

    /**
     * C2-W-058: the options as the tree holds them, in the order of Tables::INCLUDE_OPTIONS.
     *
     * @return array<string>
     */
    private function options(IncludeNodeOptions $options): array
    {
        $out = [];
        if ($options->code !== null) {
            $out[] = $options->code === true ? '@code' : '@code:' . $this->value((string)$options->code, false);
        }
        foreach (['lines' => $options->lines, 'region' => $options->region] as $name => $value) {
            if ($value !== null) {
                $out[] = '@' . $name . ':' . $this->value($value, false);
            }
        }
        if ($options->rows !== null) {
            $out[] = $options->rows === '' ? '@rows' : '@rows:' . $this->value($options->rows, false);
        }
        if ($options->cols !== null) {
            $out[] = $this->cols($options->cols);
        }
        if ($options->shift !== null) {
            $out[] = '@shift:' . $this->value((string)$options->shift, false);
        }

        return $out;
    }

    /**
     * C2-A-181: only a quoted `cols` value becomes a list, so a list is written quoted.
     *
     * @param array<string>|string $cols
     */
    private function cols(array|string $cols): string
    {
        if (is_array($cols)) {
            return '@cols:"' . implode(',', array_map(static fn (string $name): string => addcslashes($name, '\\",'), $cols)) . '"';
        }

        return $cols === '' ? '@cols' : '@cols:' . $this->value($cols, true);
    }

    /**
     * C2-B-202, C2-W-058: a tab may stand in a bare include path.
     */
    private function path(string $path): string
    {
        if ($path !== '' && strpbrk($path, ' #@}"') === false && !str_contains($path, "\u{201C}")) {
            return $path;
        }

        return '"' . addcslashes($path, '\\"') . '"';
    }

    /**
     * @param string $value
     * @param bool $stored A `cols` value that kept its quotes is written as stored.
     */
    private function value(string $value, bool $stored): string
    {
        if ($stored && strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            return $value;
        }
        if ($value === '' || strpbrk($value, " \t@}") !== false || $value[0] === '"' || $value[0] === "'") {
            return '"' . $value . '"';
        }

        return $value;
    }
}
