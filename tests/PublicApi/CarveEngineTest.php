<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class CarveEngineTest extends TestCase
{
    public function testConfiguredSourceOperationsAndPreparedLint(): void
    {
        $engine = new CarveEngine(new Options(profile: RenderProfile::Article));

        self::assertSame('<p>hi</p>', $engine->render("hi\n"));
        self::assertSame('<p>hi</p>', $engine->renderWithDiagnostics("hi\n")->html);

        $lint = new CarveEngine();
        self::assertSame("hi\n", $lint->format("hi  \n"));
        self::assertSame("hi\n", $lint->formatWithDiagnostics("hi  \n")->source);
        $source = "{#same}\na\n\n{#same}\nb\n";
        self::assertEquals($lint->lint($source), $lint->lint($lint->prepareLint($source)));
    }

    public function testTreeOperationsUseTheTypedDocument(): void
    {
        $engine = new CarveEngine(new Options(headingIds: HeadingIds::Lower));
        $tree = $engine->parse("= Title\n\nSome *x*.\n");
        $heading = $tree->children[0];
        self::assertInstanceOf(Heading::class, $heading);
        self::assertSame(1, $heading->level);
        self::assertSame('title', $heading->generatedId);
        self::assertNotNull($heading->pos);
        self::assertNull($engine->parse("= Title\n", positions: false)->children[0]->pos);
        self::assertSame([], $engine->parseWithDiagnostics("= Title\n")->diagnostics);

        $writer = new CarveEngine();
        self::assertSame("= Title\n\nSome *x*.\n", $writer->write($tree));
        self::assertSame("= Title\n\nSome *x*.\n", $writer->writeWithDiagnostics($tree)->source);
        self::assertSame("Hi /there/\n", $writer->importDocument('<p>Hi <em>there</em></p>')->source);
    }

    public function testHostRenderCompanionAndOperationStageValidation(): void
    {
        $engine = new CarveEngine();
        self::assertSame(
            '<img src="x.png" alt="alt" />',
            $engine->render("![alt](x.png)\n", new PhpRender(xhtml: true)),
        );

        $this->expectException(OptionError::class);
        $this->expectExceptionMessage('option profile is not read by this call');
        (new CarveEngine(new Options(profile: RenderProfile::Article)))->format("Text.\n");
    }
}
