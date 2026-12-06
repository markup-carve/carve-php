<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Writer\WriteResult;

/**
 * An engine with reusable, validated options for source operations.
 */
final readonly class CarveEngine
{
    private Options $options;

    public function __construct(?Options $options = null)
    {
        $this->options = $options ?? Options::defaults();
    }

    public function render(string $source, ?PhpRender $host = null): string
    {
        return Carve::render($source, $this->options, $host);
    }

    public function renderWithDiagnostics(string $source, ?PhpRender $host = null): RenderResult
    {
        return Carve::renderWithDiagnostics($source, $this->options, $host);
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
}
