<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\ExportTarget;

/**
 * The registration of an extension (C2-X-001, C2-X-002, C2-X-033): its qualified name and version, the slots in the
 * order of its declaration, an optional matcher with its transform (C2-X-005 to C2-X-015), the slot of the extension
 * that alone may hold it, and an optional renderer, which is trusted host code (C2-X-034).
 */
final class ExtensionDefinition
{
    public readonly ?ClaimTransform $transform;

    public readonly ?NodeRenderer $renderer;

    public readonly ?NodeRenderer $buildTimeRenderer;

    public readonly ?ViewTransform $documentTransform;

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\NodeExporter>
     */
    public readonly array $exporters;

    /**
     * @param string $name
     * @param string $version
     * @param array<string> $slots The slot names in declaration order.
     * @param \MarkupCarve\Carve\Extension\Matcher|null $matcher The core form and source name this extension claims.
     * @param \MarkupCarve\Carve\Extension\ParentSlot|null $parent The extension slot that alone may hold this node.
     * @param \MarkupCarve\Carve\Extension\ClaimTransform|\Closure|null $transform A closure has the shape of
     *   `ClaimTransform::transform()`.
     * @param \MarkupCarve\Carve\Extension\NodeRenderer|\Closure|null $renderer A closure has the shape of
     *   `NodeRenderer::render()`.
     * @param \MarkupCarve\Carve\Extension\NodeRenderer|\Closure|null $buildTimeRenderer
     * @param array<\MarkupCarve\Carve\Extension\SemanticKey>|null $semanticKeys C2-X-066: the semantic span keys from
     *   inside out; holds `abbr`, `time` and `kbd` and replaces their order (C2-H-075).
     * @param \MarkupCarve\Carve\Extension\QuoteGlyphs|null $quotes C2-X-075: the quote glyphs smart typography writes.
     * @param \MarkupCarve\Carve\Extension\ViewTransform|\Closure|null $documentTransform C2-X-053: a document transform the
     *   extension registers; `render()` runs it, in registration order, on the render view. A closure has the shape of
     *   `ViewTransform::transform()`.
     * @param array<string, \MarkupCarve\Carve\Extension\NodeExporter|\Closure> $exporters Target-specific output of this
     *   registered extension, keyed by an `ExportTarget` value; a closure has the shape of `NodeExporter::export()`.
     *   Other targets write its core fallback.
     * @param string|null $apostrophe C2-I-105: the glyph of the apostrophe while `quotes` is set; `’` when it is not
     *   given (C2-X-075).
     * @param bool $trustedRaw C2-X-086: the host vouches for the `Raw` output nodes of both renderers.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly array $slots = [],
        public readonly ?Matcher $matcher = null,
        public readonly ?ParentSlot $parent = null,
        ClaimTransform|Closure|null $transform = null,
        NodeRenderer|Closure|null $renderer = null,
        NodeRenderer|Closure|null $buildTimeRenderer = null,
        public readonly ?array $semanticKeys = null,
        public readonly ?QuoteGlyphs $quotes = null,
        ViewTransform|Closure|null $documentTransform = null,
        array $exporters = [],
        public readonly ?string $apostrophe = null,
        public readonly bool $trustedRaw = false,
    ) {
        $this->transform = $transform instanceof Closure ? new ClosureTransform($transform) : $transform;
        $this->renderer = self::renderer($renderer, $trustedRaw);
        $this->buildTimeRenderer = self::renderer($buildTimeRenderer, $trustedRaw);
        $this->documentTransform = $documentTransform instanceof Closure
            ? new ClosureViewTransform($documentTransform)
            : $documentTransform;
        foreach (array_keys($exporters) as $target) {
            if (ExportTarget::tryFrom((string)$target) === null) {
                throw new CarveOptionError('exporters', 'unknown export target ' . $target, below: '/' . $target);
            }
        }
        $this->exporters = array_map(
            static fn (NodeExporter|Closure $exporter): NodeExporter => $exporter instanceof Closure
                ? new ClosureExporter($exporter) : $exporter,
            $exporters,
        );
    }

    /**
     * The same registration with a renderer.
     *
     * @param \MarkupCarve\Carve\Extension\NodeRenderer|\Closure $renderer A closure has the shape of `NodeRenderer::render()`.
     *
     * @return self
     */
    public function withRenderer(NodeRenderer|Closure $renderer): self
    {
        return new self(
            $this->name,
            $this->version,
            $this->slots,
            $this->matcher,
            $this->parent,
            $this->transform,
            $renderer,
            $this->buildTimeRenderer,
            $this->semanticKeys,
            $this->quotes,
            $this->documentTransform,
            $this->exporters,
            $this->apostrophe,
            $this->trustedRaw,
        );
    }

    /**
     * The same registration without its renderers, so its nodes write the fallback (C2-X-035).
     */
    public function withoutRenderers(): self
    {
        return new self(
            $this->name,
            $this->version,
            $this->slots,
            $this->matcher,
            $this->parent,
            $this->transform,
            semanticKeys: $this->semanticKeys,
            quotes: $this->quotes,
            documentTransform: $this->documentTransform,
            exporters: $this->exporters,
            apostrophe: $this->apostrophe,
            trustedRaw: $this->trustedRaw,
        );
    }

    /**
     * Register the renderer used only in static mode (C2-X-052).
     *
     * @param \MarkupCarve\Carve\Extension\NodeRenderer|\Closure $renderer A closure has the shape of `NodeRenderer::render()`.
     */
    public function withBuildTimeRenderer(NodeRenderer|Closure $renderer): self
    {
        return new self(
            $this->name,
            $this->version,
            $this->slots,
            $this->matcher,
            $this->parent,
            $this->transform,
            $this->renderer,
            $renderer,
            $this->semanticKeys,
            $this->quotes,
            $this->documentTransform,
            $this->exporters,
            $this->apostrophe,
            $this->trustedRaw,
        );
    }

    /**
     * Register an exporter for one export target. Its output is trusted host text.
     *
     * @param \MarkupCarve\Carve\Export\ExportTarget $target
     * @param \MarkupCarve\Carve\Extension\NodeExporter|\Closure $exporter A closure has the shape of
     *   `NodeExporter::export()`: it gets the readonly node.
     */
    public function withExporter(ExportTarget $target, NodeExporter|Closure $exporter): self
    {
        $exporters = $this->exporters;
        $exporters[$target->value] = $exporter;

        return new self(
            $this->name,
            $this->version,
            $this->slots,
            $this->matcher,
            $this->parent,
            $this->transform,
            $this->renderer,
            $this->buildTimeRenderer,
            $this->semanticKeys,
            $this->quotes,
            $this->documentTransform,
            $exporters,
            $this->apostrophe,
            $this->trustedRaw,
        );
    }

    /**
     * @phpstan-return ($renderer is null ? null : \MarkupCarve\Carve\Extension\NodeRenderer)
     */
    private static function renderer(NodeRenderer|Closure|null $renderer, bool $trustedRaw): ?NodeRenderer
    {
        if ($renderer === null || $renderer instanceof TrustedRawRenderer) {
            return $renderer;
        }
        if ($trustedRaw) {
            return new TrustedRawRenderer($renderer);
        }

        return $renderer instanceof Closure ? new ClosureRenderer($renderer) : $renderer;
    }
}
