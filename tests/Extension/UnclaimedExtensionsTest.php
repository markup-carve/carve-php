<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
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
        $options = new Options(extensions: ['carve.tabs', 'carve.details', 'carve.wiki']);
        $engine = Engine::parseWithDiagnostics(self::SOURCE, $options);

        self::assertTrue((new TypedParse($options->toInternalFor(['parse', 'resolve'])))->takes(self::SOURCE));
        $doc = Carve::parse(self::SOURCE, $options);
        self::assertSame(Carve::encodeTree(TypedSources::typed($engine->tree, self::SOURCE)), Carve::encodeTree($doc));
        self::assertNotNull((new ReadonlyHtml())->of($doc, $options, false));
        self::assertSame(Engine::render(self::SOURCE, $options), Carve::render($doc, $options));
        self::assertSame(Engine::render(self::SOURCE, $options), Carve::render(self::SOURCE, $options));
    }

    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function enginePathDocuments(): array
    {
        return [
            'a tabs div' => ["::: tabs\n::: tab \"One\"\nfirst\n:::\n:::\n\n" . self::SOURCE, ['carve.tabs']],
            'a math fence' => ["``` math\nx^2\n```\n\n" . self::SOURCE, ['carve.mathBlock']],
            'a matcher name in prose' => ['The details follow.' . "\n\n" . self::SOURCE, ['carve.details']],
            'a document transform' => [self::SOURCE, ['carve.toc']],
            'a leaf extension under a registration' => ["::note[A label]\n\n" . self::SOURCE, ['carve.tabs']],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $extensions
     */
    #[DataProvider('enginePathDocuments')]
    public function testWhatAnExtensionCanReachTakesTheEnginePath(string $source, array $extensions): void
    {
        $options = new Options(extensions: $extensions);
        $doc = Carve::parse($source, $options);

        self::assertNull((new ReadonlyHtml())->of($doc, $options, false));
        self::assertSame(Engine::render($source, $options), Carve::render($source, $options));
        self::assertSame(Engine::render(TypedSources::input($doc), $options), Carve::render($doc, $options));
    }
}
