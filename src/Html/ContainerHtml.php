<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Extension\BoundRenderer;
use MarkupCarve\Carve\Extension\ClaimedFence;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\OutputWriter;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Extension\TypedRenderHelpers;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Placement;
use MarkupCarve\Carve\Writer\IncludeDirective;
use Throwable;
use WeakMap;

/**
 * HTML rendering methods for the mutable tree.
 *
 * @internal
 */
trait ContainerHtml
{
    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function div(Node $node, int $depth): string
    {
        $children = array_merge($this->titleAndLabel($node, $depth + 1, null), $this->blocks($node->children ?? [], $depth + 1));
        $attrs = $this->attrs($node, style: ['align' => true]);

        return $this->container($this->aw->divOpen($attrs), '</div>', $children, $depth);
    }

    /**
     * C2-H-154 to C2-H-156.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function admonition(Node $node, int $depth): string
    {
        $kind = PlainText::str($node->f['kind'] ?? '');
        $titleId = $this->state->admonitionIds[spl_object_id($node)] ?? null;
        $generated = [];
        if (!RenderState::namedByAuthor($node)) {
            $generated[] = $titleId !== null
                ? ['aria-labelledby', $titleId]
                : ['aria-label', $this->o->label('admonition' . ucfirst($kind))];
        }
        $children = array_merge($this->titleAndLabel($node, $depth + 1, $titleId), $this->blocks($node->children ?? [], $depth + 1));

        return $this->container(
            '<aside' . $this->attrs($node, ['admonition', $kind], [], [], $generated) . '>',
            '</aside>',
            $children,
            $depth,
        );
    }

    /**
     * C2-H-158: a directive that places nothing is a div of its kind.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function directive(Node $node, int $depth): string
    {
        $kind = PlainText::str($node->f['kind'] ?? '');
        $children = array_merge($this->titleAndLabel($node, $depth + 1, null), $this->blocks($node->children ?? [], $depth + 1));

        return $this->container('<div' . $this->attrs($node, [$kind], [], [], [], ['align' => true]) . '>', '</div>', $children, $depth);
    }

    /**
     * C2-H-043, C2-H-136.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function lineBlock(Node $node, int $depth): string
    {
        $break = $this->o->xhtml ? "<br />\n" : "<br>\n";
        $stanzas = [];
        $lines = [];
        $previous = null;
        foreach ($node->children ?? [] as $line) {
            if ($line->type !== 'line') {
                continue;
            }
            if ($line->children === null || $line->children === []) {
                if ($lines !== []) {
                    $stanzas[] = $lines;
                }
                $lines = [];
                $previous = null;

                continue;
            }
            if ($previous instanceof Node && $lines !== [] && self::endsWithHardBreak($previous)) {
                $last = count($lines) - 1;
                if (str_ends_with($lines[$last], $break)) {
                    $lines[$last] = substr($lines[$last], 0, -strlen($break));
                }
            }
            $lines[] = $this->lineHtml($line, $depth);
            $previous = $line;
        }
        if ($lines !== []) {
            $stanzas[] = $lines;
        }
        $children = [];
        foreach ($stanzas as $stanza) {
            $children[] = $this->state->pad($depth + 1) . '<p>' . implode($break, $stanza) . '</p>';
        }
        $structural = $this->o->roundtrip ? [['data-carve-line-block', null]] : [];

        return $this->container(
            '<div' . $this->attrs($node, [], ['line-block'], $structural, [], ['align' => true]) . '>',
            '</div>',
            $children,
            $depth,
        );
    }

    private static function endsWithHardBreak(Node $line): bool
    {
        $children = $line->children ?? [];

        return $children !== [] && $children[count($children) - 1]->type === 'hard_break';
    }

    /**
     * @param \MarkupCarve\Carve\Node $line
     * @param int $depth
     *
     * @return string
     */
    private function lineHtml(Node $line, int $depth): string
    {
        return $this->inline->verseLine($line->children ?? [], $depth + 2);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function figureGroup(Node $node, int $depth): string
    {
        $children = [];
        foreach ($node->children ?? [] as $child) {
            $this->log->currentNode = $child;
            $html = match ($child->type) {
                'paragraph', 'code_block', 'block_quote' => self::hasFigureCaption($child) && $this->allowed($child, $depth + 1)
                    ? $this->captionedBlock($child, $depth + 1, true)
                    : $this->block($child, $depth + 1),
                // D-render-1: C2-H-064 makes every panel a panel figure; the oracle writes a table panel bare.
                'table' => $this->allowed($child, $depth + 1)
                    ? $this->container(
                        '<figure' . $this->panelAttrs($child) . '>',
                        '</figure>',
                        [$this->tables->table($child, $depth + 2)],
                        $depth + 1,
                    )
                    : $this->block($child, $depth + 1),
                'block_extension' => $this->allowed($child, $depth + 1)
                    ? $this->captionedExtension($child, $depth + 1, true) ?? $this->block($child, $depth + 1)
                    : $this->block($child, $depth + 1),
                default => $this->block($child, $depth + 1),
            };
            if ($html !== null) {
                $children[] = $html;
            }
        }
        $this->log->currentNode = $node;
        $caption = $node->caption();
        if ($caption instanceof Node) {
            $children[] = $this->caption('figcaption', $caption, $depth + 1);
        }

        return $this->container('<figure' . $this->attrs($node, ['carve-figure-group']) . '>', '</figure>', $children, $depth);
    }

    /**
     * C2-H-064: the panel wrapper has a class and source line, while the table keeps its own attributes.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return string
     */
    private function panelAttrs(Node $table): string
    {
        return $this->aw->build([], null, null, null, ['carve-figure-panel'], sourceLine: $this->line($table));
    }

    /**
     * C2-H-065: one paragraph is written bare, several blocks each get their element.
     *
     * @param string $tag `figcaption` or `caption`.
     * @param \MarkupCarve\Carve\Node $caption
     * @param int $depth
     *
     * @return string
     */
    public function caption(string $tag, Node $caption, int $depth): string
    {
        $open = '<' . $tag . $this->attrs($caption, block: false) . '>';
        $visible = $this->visibleOf($caption->children ?? []);
        if (count($visible) === 1 && $visible[0]->type === 'paragraph' && !self::hasFigureCaption($visible[0])) {
            return $this->state->pad($depth) . $open . $this->inline->leaf($visible[0]->children ?? [], $depth + 1) . '</' . $tag . '>';
        }
        $blocks = [];
        foreach ($visible as $block) {
            $html = $block->type === 'paragraph' && !self::hasFigureCaption($block)
                ? $this->paragraph($block, $depth + 1, false)
                : $this->block($block, $depth + 1);
            if ($html !== null && $html !== '') {
                $blocks[] = $html;
            }
        }
        if ($blocks === []) {
            // C2-H-069: a caption whose blocks write nothing holds no empty line.
            return $this->state->pad($depth) . $open . "\n" . $this->state->pad($depth) . '</' . $tag . '>';
        }

        return $this->container($open, '</' . $tag . '>', $blocks, $depth);
    }

    /**
     * C2-H-133, C2-H-171: the directive as text.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string>|null $spelling C2-L-055: an option's source spelling, kept where it decodes to the value.
     *
     * @return string
     */
    public static function includeText(Node $node, ?array $spelling = null): string
    {
        return (new IncludeDirective())->text($node->f, $spelling);
    }

    /**
     * The source texts by file, for the positions of the readonly nodes a host callback receives.
     *
     * @return array<string, string>
     */
    private function sourceTexts(): array
    {
        return $this->source === null ? [] : ['' => $this->source] + $this->doc->includeSources;
    }

    /**
     * C2-X-033: a registered renderer reads the readonly form of an extension node; each node it hands back to a helper
     * is the engine node it came from.
     */
    private function renderExtension(
        NodeRenderer $renderer,
        Node $node,
        int $depth = 0,
        bool $captioned = false,
        bool $block = false,
    ): string {
        $map = new TypedNodeMap(
            $this->sourceTexts(),
            encoder: $this->extensionEncoder ??= new TreeEncoder(),
            seen: $this->rendererNodes ??= new WeakMap(),
        );
        $services = $this->services($map);
        $host = new RenderHost(
            $services,
            $this->o->typedLabels(),
            $this->o->profile,
            $this->urlPolicy ??= $this->o->urlPolicyOption(),
            $this->o->mode,
            $this->o->sourceLines,
            $depth,
            $captioned,
        );
        try {
            $this->log->enterRenderer($node);
            $output = (new BoundRenderer($renderer, $services))->render($map->typed($node), $host);
            $svgImage = str_starts_with(PlainText::str($node->f['name'] ?? ''), 'carve.imgFence.');
            $pad = $block ? $this->state->pad($depth) : '';

            // C2-X-084: the whole output is checked before any of it is written.
            return (new OutputWriter($this->o, $this->log, $services->content(...), $services->blanked))
                ->write($output, $renderer instanceof TrustedRawRenderer, $svgImage, pad: $pad);
        } finally {
            $this->log->leaveRenderer();
        }
    }

    private function services(TypedNodeMap $map): TypedRenderHelpers
    {
        return new TypedRenderHelpers(
            $this->hostBlocks(...),
            $this->hostInlines(...),
            fn (array $nodes): string => PlainText::of($nodes, quotes: $this->o->textQuotes()),
            $this->hostAttributes(...),
            $this->hostNextId(...),
            $this->hostWrittenText(...),
            $this->hostReport(...),
            $map,
            new BlankedDestinations($this->o),
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private function hostWrittenText(array $nodes): string
    {
        return PlainText::written($nodes, $this->o->smartTypography, $this->o->textQuotes());
    }

    private function hostReport(string $name, Node $at, string $message): void
    {
        $this->log->loss('extension-fallback-rendered', 'warning', ['name' => $name], $at->file, node: $at);
        $this->log->lastMessage($message);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $depth
     */
    private function hostBlocks(array $nodes, int $depth = 0): string
    {
        $outer = $this->state->descriptions;
        $this->state->descriptions = [];
        try {
            if ($depth === 0) {
                return implode("\n", $this->blocks($nodes, 0));
            }

            return implode("\n", array_filter($this->blocks($nodes, $depth), static fn (string $block): bool => $block !== ''));
        } finally {
            $this->state->descriptions = $outer;
        }
    }

    /**
     * C2-H-043: text that a renderer places never leads a line of a line block, as the text of an element does not.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private function hostInlines(array $nodes): string
    {
        return $this->inline->inlines($nodes, 0, insideElement: true);
    }

    /**
     * @return array<array{0: string, 1: string|null}>
     */
    private function hostAttributes(Node $node, bool $block, bool $bare, ?string $style): array
    {
        $line = $block ? $this->line($node) : null;
        if ($bare) {
            return $line === null ? [] : [['data-source-line', (string)$line]];
        }
        $attrs = $node->attrs();
        $lang = $node->f['lang'] ?? null;
        $lang = is_string($lang) ? $lang : null;

        return $this->aw->pairs($attrs instanceof Attrs ? $attrs : null, $lang, $style, $line, AttrWriter::dirOf($node));
    }

    /**
     * @param string $prefix
     * @param array<string>|null $suffixes
     */
    private function hostNextId(string $prefix, ?array $suffixes): string
    {
        return $suffixes === null
            ? $this->state->nextExtensionId($prefix)
            : $this->state->nextSuffixedId($prefix, $suffixes);
    }

    /**
     * C2-H-076, C2-A-127: a block extension renders through its registered renderer (C2-X-034) or its
     * fallback (C2-X-035).
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param bool $panel
     *
     * @return string|null
     */
    private function captionedExtension(Node $node, int $depth, bool $panel): ?string
    {
        $fence = ClaimedFence::captioned($node);
        if ($fence === null) {
            return null;
        }
        $inner = clone $node;
        $inner->layout[Placement::STANDS_FOR] ??= $node;
        $figure = clone $node;
        $figure->layout[Placement::STANDS_FOR] ??= $node;
        $attrs = $node->attrs();
        if ($attrs instanceof Attrs) {
            [$outer, $kept] = LineOptions::split($attrs, LineOptions::RENDERER_KEYS);
            $figure->f['attrs'] = $outer;
            if ($kept === null) {
                unset($inner->f['attrs']);
            } else {
                $inner->f['attrs'] = $kept;
            }
        }
        $innerFence = clone $fence;
        unset($innerFence->f['caption']);
        $inner->f['fallback'] = [$innerFence];
        unset($inner->f['lang'], $inner->f['dir']);
        if ($fence->ownStart >= 0) {
            $inner->start = $fence->ownStart;
        }
        $html = $this->extensionHtml($inner, $depth + 1, true);
        if ($html === null) {
            $core = clone $fence;
            $core->f['attrs'] = $attrs;
            $core->layout[Placement::STANDS_FOR] ??= $node;
            $core->start = $node->start;
            $core->end = $node->end;
            foreach (['lang', 'dir'] as $key) {
                if (isset($node->f[$key])) {
                    $core->f[$key] = $node->f[$key];
                }
            }

            return $this->captionedBlock($core, $depth, $panel);
        }
        $caption = $fence->f['caption'];
        assert($caption instanceof Node);

        return $this->container(
            '<figure' . $this->attrs($figure, $panel ? ['carve-figure-panel'] : []) . '>',
            '</figure>',
            [$html, $this->caption('figcaption', $caption, $depth + 1)],
            $depth,
        );
    }

    private function blockExtension(Node $node, int $depth): ?string
    {
        $captioned = $this->captionedExtension($node, $depth, false);
        if ($captioned !== null) {
            return $captioned;
        }
        $html = $this->extensionHtml($node, $depth, false);
        if ($html !== null) {
            return $html;
        }
        $fallback = PlainText::nodes($node->f['fallback'] ?? []);
        $lang = $node->f['lang'] ?? null;
        if ($this->aw->hasWrapper($node->attrs(), is_string($lang) ? $lang : null, AttrWriter::dirOf($node))) {
            return $this->container('<div' . $this->attrs($node) . '>', '</div>', $this->blocks($fallback, $depth + 1), $depth);
        }
        $blocks = $this->blocks($fallback, $depth);

        return $blocks === [] ? null : implode("\n", $blocks);
    }

    private function extensionHtml(Node $node, int $depth, bool $captioned): ?string
    {
        $renderer = $this->o->rendered[Walk::key($node)] ?? null;
        if ($renderer !== null) {
            // C2-X-034: trusted host code; its HTML is written unchanged.
            try {
                return $this->renderExtension($renderer, $node, $depth, $captioned, true);
            } catch (Throwable $error) {
                $this->log->rendererFailed($node, $error);
            }
        } else {
            $this->log->loss('extension-fallback-rendered', 'warning', ['name' => PlainText::str($node->f['name'] ?? '')]);
        }

        return null;
    }
}
