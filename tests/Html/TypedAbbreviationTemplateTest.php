<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-178 to C2-H-181: abbreviation templates under `roundtrip`, written from the readonly nodes.
 */
final class TypedAbbreviationTemplateTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options}>
     */
    public static function documents(): array
    {
        return [
            'one run' => ["*[HTML]: Hyper Text\n*[CSS]: Style Sheets\n\nUse HTML and CSS.\n", new Options(roundtrip: true)],
            'two runs' => ["*[A]: Alpha\n\nA and B.\n\n{#b .x lang=de}\n*[B]: Beta\n", new Options(roundtrip: true)],
            'sections' => ["# One\n\n*[A]: Alpha\n\n## Two\n\nA.\n\n*[B]: Beta\n", new Options(roundtrip: true, sections: true)],
        ];
    }

    #[DataProvider('documents')]
    public function testARunIsOneTemplateOfItsSource(string $source, Options $options): void
    {
        $doc = Carve::parse($source);

        $html = (new TypedHtmlRenderer((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])))->render($doc);

        self::assertNotNull($html);
        self::assertStringContainsString('<template data-carve-abbreviations>', $html);
        self::assertSame(Engine::render(TypedSources::input($doc), $options), $html);
        $host = new PhpRender(xhtml: true);
        self::assertSame(Engine::render(TypedSources::input($doc), $options, $host), Carve::render($doc, $options, $host));
    }

    /**
     * C2-W-117: a definition with no exact spelling is reported: written in its nearest spelling, and a render that
     * reports losses takes the engine path. No source spells it, so the tree is decoded.
     */
    public function testAnUnspellableDefinitionIsALoss(): void
    {
        $json = str_replace('"expansion":"Alpha"', '"expansion":"Alpha "', Engine::toJson("*[A]: Alpha\n\nA.\n"));
        $doc = Carve::decodeTree($json);
        $options = new Options(roundtrip: true);

        $html = (new TypedHtmlRenderer((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])))->render($doc);
        $strict = new Options(roundtrip: true, strictLosses: true);

        self::assertSame(Engine::render(TypedSources::input($doc), $options), $html);
        self::assertStringContainsString('*[A]: Alpha</template>', (string)$html);
        $internal = (new OptionsConverter($strict))->toInternalFor(['parse', 'resolve', 'render']);
        self::assertNull((new TypedHtmlRenderer($internal))->render($doc));
    }
}
