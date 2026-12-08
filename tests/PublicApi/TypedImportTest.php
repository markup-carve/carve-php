<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class TypedImportTest extends TestCase
{
    public function testTypedHtmlOptionsKeepTheCurrentImportResult(): void
    {
        $html = '<p>Hello <strong>there</strong>.</p>';
        $legacy = ['adapter' => 'generic', 'rawHtml' => false, 'maxNodes' => 20];
        $typed = new Options(adapter: Adapter::Generic, rawHtml: false, maxNodes: 20);

        self::assertEquals(Carve::importDocument($html, Opts::of($legacy)), Carve::importDocument($html, Opts::of($typed)));
    }

    public function testHtmlImportRefusesASelectedRenderOption(): void
    {
        try {
            Carve::importDocument('<p>Text.</p>', new Options(sections: true));
            self::fail('a render-only option must be refused');
        } catch (CarveOptionError $error) {
            self::assertSame('/sections', $error->path);
        }
    }

    public function testTypedDocumentImportUsesPhpCompanionForFormatAndDepth(): void
    {
        $html = '<p>Hello <strong>there</strong>.</p>';
        self::assertEquals(
            Carve::importDocument($html, ...Opts::import(['from' => 'html', 'maxDepth' => 3])),
            Carve::importDocument($html, new Options(), new PhpImport(maxDepth: 3)),
        );

        $markdown = '**Bold** text.';
        self::assertEquals(
            Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm'])),
            Carve::importDocument($markdown, new Options(), new PhpImport(from: ImportFormat::Gfm)),
        );
    }

    public function testDefaultTypedGfmKeepsTheSingleTableImportPath(): void
    {
        $table = "| a | b |\n|---|---|\n| c | d |\n";
        $legacy = Carve::importDocument($table, ...Opts::import(['from' => 'gfm']));
        $typed = Carve::importDocument($table, new Options(), new PhpImport(from: ImportFormat::Gfm));

        self::assertEquals($legacy, $typed);
        self::assertSame("|= a |= b |\n| c | d |\n", $typed->source);
    }
}
