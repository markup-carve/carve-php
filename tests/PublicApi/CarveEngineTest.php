<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\CarveEngine;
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
