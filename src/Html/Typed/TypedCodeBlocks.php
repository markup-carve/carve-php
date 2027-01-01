<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;

/**
 * The code blocks of one readonly render: each `<pre>`, and the HTML a host `codeBlockRenderer` gives in its place
 * (C2-H-206, C2-H-207). The host is asked only once the whole render has stayed on this path, so a fallback to the
 * engine path never asks it twice.
 *
 * @internal
 */
final class TypedCodeBlocks
{
    /**
     * The code blocks for the `codeBlockRenderer`, with their default HTML.
     *
     * @var array<array{0: \MarkupCarve\Carve\Ast\Node\CodeBlock, 1: string}>
     */
    private array $hosted = [];

    /**
     * The HTML in the place of each code block, once the `codeBlockRenderer` was asked.
     *
     * @var array<string, string>
     */
    private array $written = [];

    public function __construct(private readonly TypedHtmlRenderer $r, private readonly AttrWriter $aw)
    {
    }

    public function code(CodeBlock $node, ?Attrs $attrs): string
    {
        $html = $this->pre($node, $attrs);
        if ($this->r->o->typedCodeBlockRenderer === null) {
            return $html;
        }
        $this->hosted[] = [$node, $html];

        return "\0" . (count($this->hosted) - 1) . "\0";
    }

    /**
     * Asks the `codeBlockRenderer` for each code block in render order and puts its HTML in the block's place.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function withHostedCode(string $html): string
    {
        if ($this->hosted === []) {
            return $html;
        }
        $renderer = $this->r->o->typedCodeBlockRenderer;
        foreach ($this->written === [] ? $this->hosted : [] as $at => [$node, $default]) {
            $host = $renderer === null ? null : $renderer($node, $default);
            if ($host !== null && !is_string($host)) {
                throw new CarveOptionError('codeBlockRenderer', 'returned a value that is neither text nor nothing');
            }
            $this->written["\0" . $at . "\0"] = $host ?? $default;
        }

        return strtr($html, $this->written);
    }

    /**
     * The `<pre>` of a code block with `$attrs` for its authored attributes; a title stands in `title` unless one is
     * authored.
     */
    private function pre(CodeBlock $node, ?Attrs $attrs): string
    {
        $structural = [];
        if ($node->title !== null) {
            $this->r->scanNotes();
        }
        if ($node->title !== null && $attrs?->get('title') === null) {
            $structural[] = ['title', $this->r->plainOf($node->title)];
        }
        if ($this->r->o->roundtrip && $node->groupLabel !== null) {
            $structural[] = ['data-carve-label', $node->groupLabel];
        }
        $syntax = $node->syntax;
        $class = $syntax !== null && $syntax !== '' ? ' class="' . Escape::attr('language-' . $syntax) . '"' : '';

        $built = $this->aw->build($structural, null, $attrs, $node->lang, sourceLine: $this->r->line($node->pos), dir: $node->dir?->value);

        return '<pre' . $built . '><code' . $class . '>'
            . Escape::text($node->value) . '</code></pre>';
    }
}
