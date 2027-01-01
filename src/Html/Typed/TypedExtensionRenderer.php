<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Extension\BoundRenderer;
use MarkupCarve\Carve\Extension\HostServices;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Content;
use MarkupCarve\Carve\Extension\Output\OutputWriter;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\BlankedDestinations;
use MarkupCarve\Carve\Html\LineOptions;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Option\UrlPolicy as UrlPolicyOption;
use Throwable;

/**
 * C2-H-076, C2-X-033 to C2-X-035: extension nodes through their registered renderer or their fallback, as
 * `HtmlRenderer::blockExtension()` and `InlineRenderer::extension()` write them.
 *
 * @internal
 */
final class TypedExtensionRenderer implements HostServices
{
    public readonly TypedExtensionView $view;

    private ?TypedPlainText $plain = null;

    private ?OutputWriter $writer = null;

    private readonly BlankedDestinations $blanked;

    private ?UrlPolicyOption $urlPolicy = null;

    public function __construct(
        private readonly TypedHtmlRenderer $r,
        private readonly TypedInlineRenderer $inline,
        private readonly AttrWriter $aw,
        private readonly RenderLog $log,
        private readonly TypedFigures $figures,
    ) {
        $this->view = new TypedExtensionView($r->o->rendered);
        $this->blanked = new BlankedDestinations($r->o);
    }

    public function block(BlockExtension $node, int $depth): ?string
    {
        $fence = $this->view->captionedFence($node);
        if ($fence !== null) {
            return $this->captioned($node, $fence, $depth);
        }
        if ($this->log->tracking && $this->view->renderer($node) === null) {
            // C2-X-052: an extension node no renderer claims writes its fallback, reported as a loss.
            $this->log->loss('extension-fallback-rendered', 'warning', ['name' => $node->name], $node->pos?->file, at: $node);
        } else {
            $html = $this->rendered($node, $depth);
            if ($html !== null) {
                return $html;
            }
        }
        $fallback = $node->fallback;
        $attrs = $this->inline->attrsOf($node->attrs);
        if ($this->aw->hasWrapper($attrs, $node->lang, $node->dir?->value)) {
            $line = $this->r->line($node->pos);
            $written = $this->aw->build([], null, $attrs, $node->lang, sourceLine: $line, dir: $node->dir?->value);

            return $this->r->container('<div' . $written . '>', '</div>', $this->r->blocks($fallback, $depth + 1), $depth);
        }
        $blocks = $this->r->blocks($fallback, $depth);

        return $blocks === [] ? null : implode("\n", $blocks);
    }

    /**
     * C2-H-064: a captioned claimed fence as a panel of a figure group.
     */
    public function panel(BlockExtension $node, CodeBlock $fence, int $depth): string
    {
        return $this->captioned($node, $fence, $depth, true);
    }

    /**
     * `HtmlRenderer::captionedExtension()`: the claimed fence of a caption renders inside the figure with the line options
     * of the extension node, the figure keeps the rest; without a renderer the fence is a captioned code block.
     */
    private function captioned(BlockExtension $node, CodeBlock $fence, int $depth, bool $panel = false): string
    {
        $attrs = $this->inline->attrsOf($node->attrs);
        [$outer, $kept] = $attrs === null ? [null, null] : LineOptions::split($attrs, LineOptions::RENDERER_KEYS);
        $inner = $node->withAttrs($this->inline->attributesOf($kept))->withFallback([$fence->withCaption(null)])
            ->withLang(null)->withDir(null)->withPos($this->innerPosition($node, $fence));
        if ($this->log->tracking) {
            // C2-A-173: a loss of the claimed fence names the extension node of the tree.
            $this->log->standIn($inner, $node);
        }
        $html = $this->rendered($inner, $depth + 1, true);
        $caption = $fence->caption;
        if ($html === null || $caption === null) {
            $core = $fence->withAttrs($node->attrs)->withPos($node->pos)->withLang($node->lang ?? $fence->lang)
                ->withDir($node->dir ?? $fence->dir);

            return $this->figures->captioned($core, $depth, $panel);
        }
        $line = $this->r->line($node->pos);
        $base = $panel ? ['carve-figure-panel'] : [];
        $open = '<figure' . $this->aw->build([], null, $outer, $node->lang, $base, sourceLine: $line, dir: $node->dir?->value) . '>';

        return $this->r->container(
            $open,
            '</figure>',
            [$html, $this->figures->caption('figcaption', $caption, $depth + 1)],
            $depth,
        );
    }

    /**
     * A qualified inline extension.
     */
    public function inline(InlineExtension $node): string
    {
        $html = $this->rendered($node, 0);
        if ($html !== null) {
            return $html;
        }
        $attrs = $this->inline->attrsOf($node->attrs);
        $content = $this->inline->inlines($node->fallback ?? $node->children, true);
        if (!$this->aw->hasWrapper($attrs, $node->lang, $node->dir?->value)) {
            return $content;
        }

        return '<span' . $this->aw->build([], null, $attrs, $node->lang, dir: $node->dir?->value) . '>' . $content . '</span>';
    }

    /**
     * The inner copy starts below the attribute lines and ends where the extension node does, as on the engine path.
     */
    private function innerPosition(BlockExtension $node, CodeBlock $fence): ?Position
    {
        $own = $this->r->ownPosition($fence->pos);
        $end = $node->pos;
        if ($own === null || $end === null || $own === $end) {
            return $own;
        }

        return $own->withEndLine($end->endLine)->withEndColumn($end->endColumn)->withEndOffset($end->endOffset);
    }

    /**
     * The HTML of the registered renderer, or null for the fallback, reported as a loss as the engine reports it: the
     * engine path would call the host code again (carve-php#6860).
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rendered(
        BlockExtension|InlineExtension $node,
        int $depth,
        bool $captioned = false,
    ): ?string {
        $renderer = $this->view->renderer($node);
        if ($renderer === null) {
            if ($this->log->tracking) {
                $this->log->loss(
                    'extension-fallback-rendered',
                    'warning',
                    ['name' => $node->name],
                    $node->pos?->file,
                    at: $node,
                );
            }

            return null;
        }
        try {
            $this->log->enterRenderer($node);
            // C2-X-034, C2-X-084: the host checks the whole output before it writes any of it.
            $output = (new BoundRenderer($renderer, $this))->render($node, $this->host($depth, $captioned));

            return ($this->writer ??= new OutputWriter($this->r->o, $this->log, $this->content(...), $this->blanked))
                ->write(
                    $output,
                    $renderer instanceof TrustedRawRenderer,
                    str_starts_with($node->name, 'carve.imgFence.'),
                    $node,
                    $node instanceof BlockExtension ? $this->r->pad($depth) : '',
                );
        } catch (UnsupportedNode $refused) {
            throw $refused;
        } catch (Throwable $error) {
            if ($this->log->tracking) {
                $this->log->loss('extension-renderer-failed', 'warning', ['name' => $node->name], $node->pos?->file, at: $node);
                $this->log->lastMessage('the extension ' . $node->name . ' renderer failed: ' . $error->getMessage()
                    . '; its fallback is written unresolved');
            }

            return null;
        } finally {
            $this->log->leaveRenderer();
        }
    }

    private function host(int $depth, bool $captioned): RenderHost
    {
        $o = $this->r->o;

        return new RenderHost(
            $this,
            $o->typedLabels(),
            $o->profile,
            $this->urlPolicy ??= $o->urlPolicyOption(),
            $o->mode,
            $o->sourceLines,
            $depth,
            $captioned,
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function writtenText(array $nodes): string
    {
        return $this->inline->plain->of($nodes);
    }

    public function holdsSnippet(TypedNode $node): bool
    {
        return ($this->inline->copyCarriers?->of($node) ?? '') !== '';
    }

    public function reportCoreOutput(string $name, TypedNode $at, string $message): void
    {
        if ($this->log->tracking) {
            $pos = get_object_vars($at)['pos'] ?? null;
            $file = $pos instanceof Position ? $pos->file : null;
            $this->log->loss('extension-fallback-rendered', 'warning', ['name' => $name], $file, at: $at);
            $this->log->lastMessage($message);
        }
    }

    public function nextId(string $prefix, ?array $writtenSuffixes): string
    {
        return $writtenSuffixes === null
            ? $this->inline->notes()->nextExtensionId($prefix)
            : $this->inline->notes()->nextSuffixedId($prefix, $writtenSuffixes);
    }

    private function content(Content $content): string
    {
        return $content->block ? $this->blocks($content->nodes, $content->depth) : $this->inlines($content->nodes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $depth
     */
    private function blocks(array $nodes, int $depth = 0): string
    {
        $outer = $this->inline->longImages;
        $this->inline->longImages = [];
        try {
            $content = array_filter($nodes, static fn (BlockContent|InlineContent|TypedNode $node): bool => $node instanceof BlockContent);
            $blocks = $this->r->blocks(array_values($content), $depth);

            return implode("\n", $depth === 0 ? $blocks : array_filter($blocks, static fn (string $block): bool => $block !== ''));
        } finally {
            $this->inline->longImages = $outer;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function inlines(array $nodes): string
    {
        return $this->inline->placedInlines(array_values(array_filter($nodes, static fn (object $n): bool => $n instanceof InlineContent)));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function plainText(array $nodes): string
    {
        $o = $this->r->o;
        $plain = $this->plain ??= new TypedPlainText(false, $o->smartTypography ? $o->quotes : null);
        $out = '';
        foreach ($nodes as $node) {
            // `PlainText::of()`: a block gives the text of its children.
            $out .= $node instanceof InlineContent ? $plain->of([$node]) : $this->plainText($this->blockChildren($node));
        }

        return $out;
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function blockChildren(object $node): array
    {
        $out = [];
        $children = get_object_vars($node)['children'] ?? [];
        foreach (is_array($children) ? $children : [] as $child) {
            if ($child instanceof TypedNode) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * C2-X-033: `HtmlRenderer::attrs()` of any node a renderer hands back, as pairs; `$bare` gives only the source line
     * of a block.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $block
     * @param bool $bare
     * @param string|null $style
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public function attributes(TypedNode $node, bool $block, bool $bare, ?string $style): array
    {
        $vars = get_object_vars($node);
        $pos = $vars['pos'] ?? null;
        $line = $block && $pos instanceof Position ? $this->r->line($pos) : null;
        if ($bare) {
            return $line === null ? [] : [new Attribute('data-source-line', (string)$line)];
        }
        $attributes = $vars['attrs'] ?? null;
        $lang = $vars['lang'] ?? null;
        $dir = $vars['dir'] ?? null;
        $authored = $this->inline->attrsOf($attributes instanceof Attributes ? $attributes : null);
        $pairs = $this->aw->pairs(
            $authored,
            is_string($lang) ? $lang : null,
            $style,
            $line,
            $dir instanceof Dir ? $dir->value : null,
        );

        return $this->blanked->attributes($pairs, $authored);
    }
}
