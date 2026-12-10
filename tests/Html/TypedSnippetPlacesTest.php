<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-090, C2-H-022 to C2-H-024: snippet uses in table cells, notes and headings are written from the readonly nodes;
 * a heading's id is derived from its copy as the engine derives it.
 */
final class TypedSnippetPlacesTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function documents(): array
    {
        return [
            'a cell' => ['{$v}: X' . "\n\n{body-rows=0,1}\n" . '| {{ $v }} |' . "\n"],
            'a header cell' => ['{$v}: *X*' . "\n\n" . '| {{ $v }} | b |' . "\n|---|---|\n| 1 | 2 |\n"],
            'a note' => ['{$v}: X' . "\n\nRef[^q].\n\n" . '[^q]: note {{ $v }}' . "\n"],
            'a heading' => ['{$v}: 2.4.0' . "\n\n" . '= Upgrade {{ $v }}' . "\n"],
            'a heading with an authored id' => ['{$v}: 2.4.0' . "\n\n{#upgrade}\n" . '= Upgrade {{ $v }}' . "\n"],
            'a use nested in a heading' => ['{$v}: 2.4.0' . "\n\n" . '= A *{{ $v }}* and {{ $v }}' . "\n"],
            'a later heading takes the next suffix' => ['{$v}: Upgrade' . "\n\n" . '= {{ $v }}' . "\n\n== Upgrade\n\n{#Upgrade-2}\nPara\n"],
            'a heading in a quote' => ['{$v}: 2' . "\n\n" . '> = Quoted {{ $v }}' . "\n\n= Quoted 2\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testTheReadonlyRendererWritesTheEnginesBytes(string $source): void
    {
        foreach ([new Options(), new Options(sections: false), new Options(idPrefix: 'p-', sourceLines: true)] as $i => $options) {
            $doc = Carve::parse($source);

            $html = (new TypedHtmlRenderer((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])))->render($doc);

            self::assertNotNull($html);
            self::assertSame(EngineOracleFixture::load('TypedSnippetPlacesTest/html')[$i . ':' . $source], $html);
        }
    }

    public function testTheHeadingIdComesFromTheCopy(): void
    {
        self::assertSame(
            "<section id=\"Upgrade-2-4-0\">\n  <h1>Upgrade 2.4.0</h1>\n</section>",
            Carve::render(Carve::parse('{$v}: 2.4.0' . "\n\n" . '= Upgrade {{ $v }}' . "\n")),
        );
    }

    /**
     * A cross-reference resolved against the ids of the parse takes the engine path, which resolves it again.
     */
    public function testACrossReferenceBesideARetitledHeadingTakesTheEnginePath(): void
    {
        $doc = Carve::parse('{$v}: 2' . "\n\n" . '= Upgrade {{ $v }}' . "\n\nSee </#Upgrade-2>.\n");

        $internal = (new OptionsConverter(new Options()))->toInternalFor(['parse', 'resolve', 'render']);
        self::assertNull((new TypedHtmlRenderer($internal))->render($doc));
        self::assertSame(
            EngineOracleFixture::load('TypedSnippetPlacesTest/html')['cross-reference'],
            Carve::render($doc),
        );
    }
}
