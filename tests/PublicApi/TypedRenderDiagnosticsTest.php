<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\StreamOutcome;
use MarkupCarve\Carve\Test\Support\DependencyArrays;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class TypedRenderDiagnosticsTest extends TestCase
{
    public function testTypedOptionsKeepDetailedRenderAndViewOutputs(): void
    {
        $source = "= Heading\n\nText *here*.\n";
        $legacy = ['profile' => 'article', 'headingShift' => 1];
        $typed = new Options(profile: RenderProfile::Article, headingShift: 1);

        self::assertEquals(
            Carve::renderWithDiagnostics($source, ...Opts::render($legacy)),
            Carve::renderWithDiagnostics($source, ...Opts::render($typed)),
        );
        self::assertSame(
            Carve::renderView($source, ...Opts::render($legacy))->json(),
            Carve::renderView($source, ...Opts::render($typed))->json(),
        );
        self::assertEquals(
            Carve::renderWithDocumentTransforms($source, [], ...Opts::render($legacy)),
            Carve::renderWithDocumentTransforms($source, [], ...Opts::render($typed)),
        );
    }

    public function testDetailedRenderRefusesAnExplicitFormatOption(): void
    {
        try {
            Carve::renderWithDiagnostics('Text.', new Options(alignTables: true));
            self::fail('a formatter option must be refused by render');
        } catch (CarveOptionError $error) {
            self::assertSame('/alignTables', $error->path);
        }
    }

    public function testTypedOptionsKeepPlainRenderOutputs(): void
    {
        $source = "= Heading\n\nText *here*.\n";
        $legacy = ['profile' => 'article', 'headingShift' => 1];
        $typed = new Options(profile: RenderProfile::Article, headingShift: 1);

        self::assertSame(Carve::render($source, ...Opts::render($legacy)), Carve::render($source, ...Opts::render($typed)));
        self::assertSame(
            Carve::render(Carve::parse($source), ...Opts::render($legacy)),
            Carve::render(Carve::parse($source), ...Opts::render($typed)),
        );
        self::assertSame(Carve::render($source, ...Opts::render([])), Carve::render($source, Options::defaults()));
    }

    public function testTypedOptionsKeepJsonAndIncludeDependencyOutputs(): void
    {
        $source = "= Heading\n\nText.\n";
        $typed = new Options(headingShift: 0);

        self::assertSame(Engine::toJson($source, Opts::of([])), Engine::toJson($source, Options::defaults()));
        self::assertSame(
            DependencyArrays::of(Carve::includeDependencies($source, Opts::of([]))),
            DependencyArrays::of(Carve::includeDependencies($source, Options::defaults())),
        );
        $this->expectException(CarveOptionError::class);
        Carve::includeDependencies($source, Opts::of($typed));
    }

    public function testPhpRenderCompanionKeepsXhtmlForAllRenderPaths(): void
    {
        $source = "![x](a.png)\n";
        $typed = new Options();
        $host = new PhpRender(xhtml: true);
        $legacy = ['xhtml' => true];

        self::assertSame(Carve::render($source, ...Opts::render($legacy)), Carve::render($source, Opts::of($typed), $host));
        self::assertSame(Carve::render($source, ...Opts::render($legacy)), Carve::render($source, Opts::of($typed), $host));
        self::assertEquals(
            Carve::renderWithDiagnostics($source, ...Opts::render($legacy)),
            Carve::renderWithDiagnostics($source, Opts::of($typed), $host),
        );
        self::assertEquals(
            Carve::renderWithDocumentTransforms($source, [], ...Opts::render($legacy)),
            Carve::renderWithDocumentTransforms($source, [], Opts::of($typed), $host),
        );
        $streamed = '';
        self::assertSame(
            StreamOutcome::Complete,
            Carve::tryRenderHtmlStreaming($source, static function (string $html) use (&$streamed): void {
                $streamed = $html;
            }, Opts::of($typed), $host),
        );
        self::assertSame(Carve::render($source, ...Opts::render($legacy)), $streamed);
    }
}
