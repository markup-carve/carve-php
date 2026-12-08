<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\StreamOutcome;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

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

        try {
            (new CarveEngine(new Options(profile: RenderProfile::Article)))->format("Text.\n");
            self::fail('a render option must be refused by format');
        } catch (CarveOptionError $error) {
            self::assertSame(['profile', '/profile', OptionErrorReason::UnreadOption], [$error->option, $error->path, $error->reason]);
            self::assertSame('option profile: not read by this call', $error->getMessage());
        }
    }

    /**
     * Every `Carve` call that takes options has a `CarveEngine` call of the same name. `applyPatch` waits for the typed
     * patch of carve-php#6881.
     */
    public function testEveryCallThatTakesOptionsIsMirrored(): void
    {
        $missing = [];
        foreach ((new ReflectionClass(Carve::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (
                    $type instanceof ReflectionNamedType && $type->getName() === Options::class
                    && $method->getName() !== 'applyPatch' && !method_exists(CarveEngine::class, $method->getName())
                ) {
                    $missing[] = $method->getName();
                }
            }
        }
        self::assertSame([], $missing);
    }

    public function testMirroredCallsNarrowTheEngineOptions(): void
    {
        $engine = new CarveEngine(new Options(headingIds: HeadingIds::Lower));
        $before = $engine->parse("a\n");
        $after = $engine->parse("b\n");

        $quoted = $engine->decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[{"type":"text","value":"\\"a\\""}]}]}',
        );
        self::assertSame("\u{201C}a\u{201D}\n", Carve::write($engine->smartTypographyTree($quoted, 'en')));
        self::assertNotSame([], $engine->summarizeTreeChanges($before, $after));
        self::assertSame(Carve::encodeTree($after), Carve::encodeTree($engine->applyReversibleTreePatch(
            $before,
            $engine->createReversibleTreePatch($before, $after),
            PatchDirection::Forward,
        )));
        self::assertSame(Carve::encodeTree($after), Carve::encodeTree($engine->decodeTree(Carve::encodeTree($after))));
        self::assertSame(StreamOutcome::Complete, $engine->tryRenderHtmlStreaming("hi\n", static function (string $html): void {
            self::assertSame('<p>hi</p>', $html);
        }));
        self::assertSame('<p>hi</p>', $engine->writeTo('html', $engine->parse("hi\n")));
    }
}
