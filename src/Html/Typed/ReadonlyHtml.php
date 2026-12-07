<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\CoreLayout;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\InputError;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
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

        return $opts->headingIds === $origin->headingIds
            ? (new TypedHtmlRenderer($opts))->render($input, $origin->includes, $lossless, snippets: $origin->snippets) : null;
    }

    /**
     * The render of Carve source: the typed parse with the render options, then the readonly renderer. The parse
     * entries are the record's only entries, since a lossless render has no loss and a typed parse no include.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $lossless Null for a render with a loss too, for a caller that reports losses.
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     *
     * @throws \MarkupCarve\Carve\InputError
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
        // Expanded includes still render through the engine from source (stage R2).
        if (!$renderer->supports() || !$parse->takes($source) || $opts->includeResolver !== null) {
            return null;
        }
        if (!$lossless && ($options === null || $options->isUnselected())) {
            $html = $host === null ? CoreLayout::render($source) : null;
            if ($html !== null) {
                return new RenderResult($html, []);
            }
        }
        $ownLines = $opts->sourceLines ? new OwnLines() : null;
        // A host code block renderer reads the positions of the nodes it is handed.
        $positions = $opts->sourceLines || $opts->typedCodeBlockRenderer !== null;
        $parsed = $parse->parse($source, $positions, $ownLines);
        $snippets = TypedSources::origin($parsed->tree)->snippets ?? true;
        $html = $renderer->render($parsed->tree, false, $lossless, $ownLines, $snippets);

        return $html === null ? null : new RenderResult($html, $parsed->diagnostics, $parsed->suppressedDiagnostics);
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
