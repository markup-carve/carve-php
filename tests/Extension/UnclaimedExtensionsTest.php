<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-005: registered extensions that can claim no node of a source leave its parse and render to the typed parse
 * and the readonly renderer; a source a matcher can reach, and a registration that transforms the document, take the
 * engine path.
 */
final class UnclaimedExtensionsTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "# Title\n\nSome *text* with a [link](/u) and a note[^n].\n\n- a\n- b\n\n[^n]: Note.\n";

    public function testASourceNoMatcherReachesTakesTheTypedParseAndTheReadonlyRender(): void
    {
        $options = new Options(extensions: Opts::standard('carve.tabs', 'carve.details', 'carve.wiki'));
        $engine = Engine::parseWithDiagnostics(self::SOURCE, $options);

        self::assertTrue((new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])))->takes(self::SOURCE));
        $doc = Carve::parse(self::SOURCE, $options);
        self::assertSame(Carve::encodeTree(TypedSources::typed($engine->tree, self::SOURCE)), Carve::encodeTree($doc));
        self::assertNotNull((new ReadonlyHtml())->of($doc, $options, false));
        self::assertSame(Engine::render(self::SOURCE, $options), Carve::render($doc, $options));
        self::assertSame(Engine::render(self::SOURCE, $options), Carve::render(self::SOURCE, $options));
    }

    /**
     * The fourth value: the readonly renderer writes the tree (carve-php#6658, stage X1c); a document transform still
     * takes the engine path.
     *
     * @return array<string, array{0: string, 1: array<string>, 2: bool}>
     */
    public static function enginePathDocuments(): array
    {
        return [
            'a tabs div' => ["::: tabs\n::: tab \"One\"\nfirst\n:::\n:::\n\n" . self::SOURCE, ['carve.tabs'], true],
            'a math fence' => ["``` math\nx^2\n```\n\n" . self::SOURCE, ['carve.mathBlock'], true],
            'a matcher name in prose' => ['The details follow.' . "\n\n" . self::SOURCE, ['carve.details'], true],
            'a document transform' => [self::SOURCE, ['carve.toc'], false],
            'a leaf extension under a registration' => ["::note[A label]\n\n" . self::SOURCE, ['carve.tabs'], true],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $extensions
     * @param bool $readonly
     */
    #[DataProvider('enginePathDocuments')]
    public function testWhatAnExtensionCanReachTakesTheEnginePath(string $source, array $extensions, bool $readonly): void
    {
        $options = new Options(extensions: Opts::standard(...$extensions));
        $doc = Carve::parse($source, $options);
        $engine = Engine::render(TypedSources::input($doc), $options);

        self::assertSame($readonly ? $engine : null, (new ReadonlyHtml())->of($doc, $options, false));
        self::assertSame(Engine::render($source, $options), Carve::render($source, $options));
        self::assertSame($engine, Carve::render($doc, $options));
    }
}
