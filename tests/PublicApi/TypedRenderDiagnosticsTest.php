<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class TypedRenderDiagnosticsTest extends TestCase
{
    public function testTypedOptionsKeepDetailedRenderAndViewOutputs(): void
    {
        $source = "= Heading\n\nText *here*.\n";
        $legacy = ['profile' => 'article', 'headingShift' => 1];
        $typed = new Options(profile: RenderProfile::Article, headingShift: 1);

        self::assertEquals(Carve::renderWithDiagnostics($source, $legacy), Carve::renderWithDiagnostics($source, $typed));
        self::assertSame(Carve::encodeTree(Carve::renderView($source, $legacy)), Carve::encodeTree(Carve::renderView($source, $typed)));
        self::assertEquals(
            Carve::renderWithDocumentTransforms($source, [], $legacy),
            Carve::renderWithDocumentTransforms($source, [], $typed),
        );
    }

    public function testDetailedRenderRefusesAnExplicitFormatOption(): void
    {
        try {
            Carve::renderWithDiagnostics('Text.', new Options(alignTables: true));
            self::fail('a formatter option must be refused by render');
        } catch (OptionError $error) {
            self::assertSame('/alignTables', $error->path);
        }
    }

    public function testTypedOptionsKeepPlainRenderOutputs(): void
    {
        $source = "= Heading\n\nText *here*.\n";
        $legacy = ['profile' => 'article', 'headingShift' => 1];
        $typed = new Options(profile: RenderProfile::Article, headingShift: 1);

        self::assertSame(Carve::render($source, $legacy), Carve::render($source, $typed));
        self::assertSame(Carve::render(Carve::parse($source), $legacy), Carve::render(Carve::parse($source), $typed));
        self::assertSame(Carve::toHtml($source, []), Carve::toHtml($source, Options::defaults()));
    }

    public function testTypedOptionsKeepJsonAndIncludeDependencyOutputs(): void
    {
        $source = "= Heading\n\nText.\n";
        $typed = new Options(headingShift: 0);

        self::assertSame(Carve::toJson($source, []), Carve::toJson($source, Options::defaults()));
        self::assertSame(
            Carve::includeDependencies($source, []),
            Carve::includeDependencies($source, Options::defaults()),
        );
        $this->expectException(OptionError::class);
        Carve::includeDependencies($source, $typed);
    }

    public function testPhpRenderCompanionKeepsXhtmlForAllRenderPaths(): void
    {
        $source = "![x](a.png)\n";
        $typed = new Options();
        $host = new PhpRender(xhtml: true);
        $legacy = ['xhtml' => true];

        self::assertSame(Carve::render($source, $legacy), Carve::render($source, $typed, $host));
        self::assertSame(Carve::toHtml($source, $legacy), Carve::toHtml($source, $typed, $host));
        self::assertEquals(
            Carve::renderWithDiagnostics($source, $legacy),
            Carve::renderWithDiagnostics($source, $typed, $host),
        );
        self::assertEquals(
            Carve::renderWithDocumentTransforms($source, [], $legacy),
            Carve::renderWithDocumentTransforms($source, [], $typed, $host),
        );
        $streamed = '';
        self::assertSame(
            'complete',
            Carve::tryRenderHtmlStreaming($source, static function (string $html) use (&$streamed): void {
                $streamed = $html;
            }, $typed, $host),
        );
        self::assertSame(Carve::render($source, $legacy), $streamed);
    }
}
