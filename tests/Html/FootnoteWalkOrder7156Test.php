<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\RenderState;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use PHPUnit\Framework\TestCase;

final class FootnoteWalkOrder7156Test extends TestCase
{
    public function testAnIncludedDefinitionIsVisitedOnlyWhenItsNoteIsNumbered(): void
    {
        $files = ['a.crv' => "X[^n].\n\n[^n]: Note with [^o] and [k].\n\n[k]: /inner\n"];
        $options = new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
        $source = "{{ a.crv }}\n\nMain [k] and [^n] HTML and [^o].\n\n[k]: /outer\n\n[^n]: Outer note.\n\n[^o]: Outer o.\n";
        $html = Carve::render($source, $options);

        self::assertSame(1, substr_count($html, 'id="fnref3"'));
        self::assertSame(1, substr_count($html, 'id="fnref3-2"'));
        self::assertSame(0, substr_count($html, 'id="fnref3-3"'));
        self::assertStringContainsString('href="#fnref3" role="doc-backlink"', $html);
        self::assertStringContainsString('href="#fnref3-2" role="doc-backlink"', $html);
        $parsed = Carve::parse($source, $options);
        self::assertSame($html, Carve::render($parsed, $options));
        self::assertSame($html, Carve::render(Carve::decodeTree(Carve::encodeTree($parsed)), $options));
    }

    public function testRenderStateWithoutResolverFactsStillFindsTheIncludedNote(): void
    {
        $files = ['a.crv' => "X[^n].\n\n[^n]: Note with [^o].\n"];
        $options = new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
        $source = "{{ a.crv }}\n\nMain [^o].\n\n[^o]: Outer note.\n";
        $internal = (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
        $engine = TreeReader::read(Carve::encodeTree(Carve::parse($source, $options)));
        Resolver::resolve($engine, null, $internal);

        self::assertSame(
            [1 => ['fnref1'], 2 => ['fnref2', 'fnref2-2']],
            (new RenderState($engine, $internal))->backlinks,
        );
    }
}
