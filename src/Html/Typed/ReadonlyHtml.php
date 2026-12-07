<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\CoreLayout;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Include\TypedIncludeFallback;
use MarkupCarve\Carve\InputError;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\RenderError;
use MarkupCarve\Carve\RenderResult;

/**
 * The HTML of an unchanged `parse()` result whose heading ids the options resolve alike, read from its readonly nodes,
 * and the HTML of Carve source through the typed parse (carve-php#6691, ruling A).
 *
 * @internal
 */
final class ReadonlyHtml
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $input
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $lossless Null for a render with a loss too, for a caller that reports losses.
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host `xhtml` and `stripAuthoredStyle`, which the
     *   shared attribute writer and the readonly writers read.
     *
     * @return string|null Null for the engine path.
     */
    public function of(Document $input, ?TypedOptions $options, bool $lossless, ?PhpRender $host = null): ?string
    {
        $origin = TypedSources::origin($input);
        if ($origin?->headingIds === null) {
            return null;
        }
        $opts = $this->options($options, $host);

        return $this->resolvedAlike($opts, $origin->headingIds)
            ? (new TypedHtmlRenderer($opts))->render($input, $origin->includes, $lossless, snippets: $origin->snippets) : null;
    }

    /**
     * `render()` of a tree from its readonly nodes; under `strictLosses` a counted loss refuses the render (C2-H-130).
     *
     * @return string|null Null for the engine path.
     */
    public function html(Document $input, ?TypedOptions $options, ?PhpRender $host = null): ?string
    {
        $result = $this->rendered($input, $this->options($options, $host), false);

        return $result?->html;
    }

    /**
     * `renderWithDiagnostics()` of a tree from its readonly nodes: a tree has no parse entries, only its losses.
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null for the engine path.
     */
    public function result(Document $input, ?TypedOptions $options, ?PhpRender $host = null): ?RenderResult
    {
        return $this->rendered($input, $this->options($options, $host), true);
    }

    private function rendered(Document $input, Options $opts, bool $diagnostics): ?RenderResult
    {
        $origin = TypedSources::origin($input);
        if ($origin?->headingIds === null || !$this->resolvedAlike($opts, $origin->headingIds)) {
            return null;
        }
        $out = (new TypedHtmlRenderer($opts))->renderLogged($input, $origin->includes, $diagnostics, snippets: $origin->snippets);

        return $out === null ? null : $this->withLosses($input, $out, $opts, $origin->source, $diagnostics, [], 0);
    }

    /**
     * The record of a render: the given entries, then the losses, capped once (C2-H-205); under `strictLosses` a
     * counted loss empties the HTML, or without entries refuses the render.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Html\Typed\TypedRendered $out
     * @param \MarkupCarve\Carve\Options $opts
     * @param string|null $source
     * @param bool $diagnostics
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     *
     * @throws \MarkupCarve\Carve\RenderError
     */
    private function withLosses(
        Document $doc,
        TypedRendered $out,
        Options $opts,
        ?string $source,
        bool $diagnostics,
        array $entries,
        int $suppressed,
    ): RenderResult {
        $losses = new TypedRenderLosses($opts);
        $counted = $losses->counted($out->losses);
        $refused = $opts->strictLosses && $counted !== [];
        if (!$diagnostics) {
            return $refused ? throw new RenderError() : new RenderResult($out->html, []);
        }
        if ($counted !== []) {
            [$entries, $capped] = Cap::apply([...$entries, ...$losses->diagnostics($doc, $counted, $source)], $opts, true);
            $suppressed += $capped;
        }

        return new RenderResult($refused ? '' : $out->html, $entries, $suppressed);
    }

    /**
     * The render of Carve source: the typed parse with the render options, then the readonly renderer. The record
     * holds the parse entries, then the losses; without `$lossless` it holds no entries.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $lossless The caller reports losses.
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     *
     * @throws \MarkupCarve\Carve\InputError
     * @throws \MarkupCarve\Carve\RenderError
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null for the engine path.
     */
    public function ofSource(string $source, ?TypedOptions $options, bool $lossless, ?PhpRender $host = null): ?RenderResult
    {
        $opts = $this->options($options, $host);
        $max = Profile::maxLength($opts->profile);
        if ($max !== null && strlen($source) > $max) {
            throw new InputError('the source exceeds the profile byte limit');
        }
        $renderer = new TypedHtmlRenderer($opts);
        $parse = new TypedParse($opts);
        if (!$renderer->supports() || !$parse->takes($source)) {
            return null;
        }
        if (!$lossless && ($options === null || $options->isUnselected())) {
            $html = $host === null ? CoreLayout::render($source) : null;
            if ($html !== null) {
                return new RenderResult($html, []);
            }
        }
        // A host code block renderer reads the positions of the nodes it is handed. A reported loss names the range of
        // its node; the host's include resolver is asked once, so its parse keeps positions from the start.
        $positions = $opts->sourceLines || $opts->typedCodeBlockRenderer !== null || ($lossless && $opts->includeResolver !== null);
        try {
            [$parsed, $out] = $this->parsedAndRendered($parse, $renderer, $source, $positions, $lossless);
            if ($out !== null && $out->losses !== [] && $lossless && !$positions) {
                [$parsed, $out] = $this->parsedAndRendered($parse, $renderer, $source, true, true);
            }
        } catch (TypedIncludeFallback) {
            return null;
        }
        if ($out === null) {
            return null;
        }

        return $this->withLosses(
            $parsed->tree,
            $out,
            $opts,
            $source,
            $lossless,
            $parsed->diagnostics,
            $parsed->suppressedDiagnostics,
        );
    }

    /**
     * @return array{0: \MarkupCarve\Carve\ParseResult, 1: \MarkupCarve\Carve\Html\Typed\TypedRendered|null}
     */
    private function parsedAndRendered(
        TypedParse $parse,
        TypedHtmlRenderer $renderer,
        string $source,
        bool $positions,
        bool $lossless,
    ): array {
        $ownLines = $renderer->o->sourceLines ? new OwnLines() : null;
        $parsed = $parse->parse($source, $positions, $ownLines);
        $origin = TypedSources::origin($parsed->tree);

        return [
            $parsed,
            $renderer->renderLogged($parsed->tree, $origin->includes ?? true, $lossless, $ownLines, $origin->snippets ?? true),
        ];
    }

    /**
     * Whether the render options resolve a `parse()` result as its parse did: the same heading ids, and the default
     * `symbols`, which a parse does not read, so caption numbers stay (C2-H-150, C2-B-208).
     */
    private function resolvedAlike(Options $opts, HeadingIds $parsed): bool
    {
        return $opts->headingIds === $parsed && $opts->symbols === [];
    }

    private function options(?TypedOptions $options, ?PhpRender $host): Options
    {
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : $options->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return $opts;
    }
}
