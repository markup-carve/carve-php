<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use PHPUnit\Framework\TestCase;

final class GfmTableShadowResolutionTest extends TestCase
{
    public function testRealDefinitionWinsOverParagraphContinuation(): void
    {
        $input = "Para\n    [^a|b]: fake\n\n[^a|b]: real\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "Para\n[^a%7Cb]: fake\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: real\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testIndentedParagraphLineIsNoDefinition(): void
    {
        // markup-carve/carve#8246
        $input = "Para\n    [^a|b]: fake\n\n| T[^a\\|b] |\n|---|\n\n[^a\\|b]: Real\n";
        $expected = "Para\n\\[^a|b]: fake\n\n|= T[^a\\|b] |\n\n[^a\\|b]: Real\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testFencedDefinitionDoesNotShadow(): void
    {
        $input = "````\nx\n    [^a|b]: fake\n````\n\n[^a|b]: Real\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "```\nx\n    [^a|b]: fake\n```\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Real\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testUnresolvedPipeDoesNotBindEncodedLabel(): void
    {
        $input = "[^a%7Cb]: N\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "|= T\\[^a\\|b] |\n\n[^a%7Cb]: N\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testQuotedFenceKeepsLiteralLabel(): void
    {
        $input = "> ```\n>     [^a|b]: fake\n> ```\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "> ```\n>     [^a|b]: fake\n> ```\n\n|= T\\[^a\\|b] |\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testRawBlockKeepsLiteralLabel(): void
    {
        $input = "<div>\n    [^a|b]: fake\n</div>\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "```=html\n<div>\n    [^a|b]: fake\n</div>\n```\n\n|= T\\[^a\\|b] |\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testIndentedCodeKeepsLiteralLabel(): void
    {
        $input = "    x\n    [^a|b]: fake\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "```\nx\n[^a|b]: fake\n```\n\n|= T\\[^a\\|b] |\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testTabIndentedCodeDoesNotReserveNoteKey(): void
    {
        $input = "\t[^a%7Cb]: fake\n\n[^a|b]: real\n\n| T[^a\\|b] |\n|---|\n";
        $expected = "```\n[^a%7Cb]: fake\n```\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: real\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testSpaceAndPipeLabelRemainsANote(): void
    {
        $input = "[^x y|z]: Note.\n\n| T[^x y\\|z] |\n|---|\n";
        $expected = "|= T[^x%20y%7Cz] |\n\n[^x%20y%7Cz]: Note.\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testSpaceLabelUsesEscapedFallbackWhenEncodedKeyIsTaken(): void
    {
        $input = "[^x%20y%7Cz]: Encoded.\n\n[^x y|z]: Space.\n\n| T[^x y\\|z] |\n|---|\n";
        $expected = "|= T[^x y\\|z] |\n\n[^x%20y%7Cz]: Encoded.\n\n[^x y\\|z]: Space.\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testExplicitLinkContainingNoteShapeRemainsALink(): void
    {
        $input = "| [^a\\|b](/url) |\n|---|\n";
        $expected = "|= [\\^a\\|b](/url) |\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testEncodedAndEscapedCollisionsKeepRawDefinitionBody(): void
    {
        $input = "[^x%20y%7Cz]: Encoded.\n\n[^x y\\|z]: Escaped.\n\n[^x y|z]: Space.\n\n| T[^x y\\|z] |\n|---|\n";
        $expected = "|= T[^x%20y%7Cz-2] |\n\n[^x%20y%7Cz]: Encoded.\n\n[^x%20y%7Cz-2]: Space.\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm))->source);
    }

    public function testReferenceLinkAndEscapedCallStayLiteral(): void
    {
        $host = new PhpImport(from: ImportFormat::Gfm);
        $reference = "[id]: /url\n\n| [^a\\|b][id] |\n|---|\n";
        self::assertSame("|= [\\^a\\|b][id] |\n\n[id]: /url\n", Carve::importDocument($reference, host: $host)->source);
        $escaped = "| \\[^a\\|b] |\n|---|\n";
        self::assertSame("|= \\[^a\\|b] |\n", Carve::importDocument($escaped, host: $host)->source);
    }
}
