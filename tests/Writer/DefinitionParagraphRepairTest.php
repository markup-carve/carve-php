<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class DefinitionParagraphRepairTest extends TestCase
{
    public function testTheBareGroupDecidesAllTheParagraphEscapes(): void
    {
        $source = "  [^1]: - a\n - x\n";
        $expected = "[^1]\\: - a\n\\- x\n";
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
        self::assertSame($expected, Carve::write(Carve::parse($source)));
        self::assertSame("[^1]\\: a\n- x\n", Carve::format("  [^1]: a\n - x\n"));
    }

    public function testGeneratedParagraphsAlsoReachVerification(): void
    {
        $source = "  [^1]: a\ntext\n";
        $doc = (new ProseMirrorRenderer())->renderJson(Carve::parse($source));
        $result = (new ProseMirrorToCarve())->convertWithDiagnostics($doc);
        self::assertSame(Carve::render($source), Carve::render($result->source));

        $html = '<p><a role="doc-noteref" href="#fn-1">1</a>: a<br>text</p>';
        $imported = Carve::importDocument($html, null, new PhpImport(ImportFormat::Html));
        self::assertSame(Carve::render("  [^1]: a\\\ntext\n"), Carve::render($imported->source));
    }

    public function testLossRecoveryPreservesTheDefinitionColon(): void
    {
        $html = '<p><a role="doc-noteref" href="#fn-1">1</a>: a<br>text</p><p><code>a</code><code>b</code></p>';
        $imported = Carve::importDocument($html, null, new PhpImport(ImportFormat::Html));
        self::assertStringStartsWith("[^1]\\: a\\\ntext\n", $imported->source);
        self::assertSame(['structure-unspellable'], $imported->codes());
        self::assertSame('/children/1/children/1', $imported->diagnostics[0]->path);
    }
}
