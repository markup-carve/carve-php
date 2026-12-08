<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\TreeTypography;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\WriteResult;

/**
 * An engine with reusable, validated options: the calls of `Carve` (C2-T-005) without an options argument.
 */
final readonly class CarveEngine
{
    private Options $options;

    public function __construct(?Options $options = null)
    {
        $this->options = $options ?? Options::defaults();
    }

    /**
     * @param string $source
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public function parse(string $source, bool $positions = true): Document
    {
        return Carve::parse($source, $this->options, $positions);
    }

    /**
     * @param string $source
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public function parseWithDiagnostics(string $source, bool $positions = true): ParseResult
    {
        return Carve::parseWithDiagnostics($source, $this->options, $positions);
    }

    public function render(Document|string $input, ?PhpRender $host = null): string
    {
        return Carve::render($input, $this->options, $host);
    }

    public function renderWithDiagnostics(Document|string $input, ?PhpRender $host = null): RenderResult
    {
        return Carve::renderWithDiagnostics($input, $this->options, $host);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout The source-layout record (C2-L-046).
     */
    public function write(Document $tree, ?Layout $layout = null): string
    {
        return Carve::write($tree, $layout, $this->options);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout The source-layout record (C2-L-046).
     */
    public function writeWithDiagnostics(Document $tree, ?Layout $layout = null): WriteResult
    {
        return Carve::writeWithDiagnostics($tree, $layout, $this->options);
    }

    public function format(string $source): string
    {
        return Carve::format($source, $this->options);
    }

    public function formatWithDiagnostics(string $source): WriteResult
    {
        return Carve::formatWithDiagnostics($source, $this->options);
    }

    /**
     * The lint diagnostics in source order.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function lint(PreparedLint|string $source): array
    {
        return $source instanceof PreparedLint
            ? Carve::lint($source)
            : Carve::lint($source, $this->options);
    }

    public function prepareLint(string $source): PreparedLint
    {
        return Carve::prepareLint($source, $this->options);
    }

    /**
     * C2-T-061 (staged): a fresh tree with literal Unicode punctuation in its prose text; `$document` is unchanged. The
     * engine's `extensions` read the tree.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $document
     * @param string $locale Matched as C2-X-075.
     */
    public function smartTypographyTree(Document $document, string $locale = 'en'): Document
    {
        $reader = Engine::readerOptions($this->options->extensions === [] ? [] : ['extensions' => $this->options->extensions]);
        $copy = TreeReader::read(Carve::encodeTree($document), $reader);
        (new TreeTypography($locale))->apply($copy);

        return TreeReader::document(TreeEncoder::json($copy, null), $reader);
    }

    public function importDocument(string $input, ?PhpImport $host = null): ImportResult
    {
        return Carve::importDocument($input, $this->options, $host);
    }
}
