<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-188: a `parse()` result rendered with options that resolve it otherwise is resolved again on its readonly
 * nodes, as a tree without a parse is.
 */
final class ParsedResolvedAgainTest extends TestCase
{
    /**
     * @return array<string, array{string, \MarkupCarve\Carve\Generated\Options}>
     */
    public static function documents(): array
    {
        $source = "# Intro Text\n\nSee [](#intro-text) and :a: here.\n\n## Intro Text\n";

        return [
            'lower heading ids' => [$source, new Options(headingIds: HeadingIds::Lower)],
            'no heading ids' => [$source, new Options(headingIds: HeadingIds::Off)],
            'symbols' => [$source, new Options(symbols: ['a' => 'A'])],
            'symbols with a loss under strictLosses' => ["x :a: {=raw=}\n", new Options(symbols: ['a' => 'A'], strictLosses: false)],
        ];
    }

    #[DataProvider('documents')]
    public function testTheParseIsResolvedAgainOnReadonlyNodes(string $source, Options $options): void
    {
        $tree = Carve::parse($source);
        $engine = Engine::renderWithDiagnostics(TypedSources::input($tree), $options);

        $result = (new ReadonlyHtml())->result($tree, $options);
        $html = (new ReadonlyHtml())->html($tree, $options);

        self::assertNotNull($result);
        self::assertSame($engine->html, $result->html);
        self::assertSame($engine->html, $html);
        self::assertSame(
            array_map(static fn ($d) => json_encode($d), $engine->diagnostics),
            array_map(static fn ($d) => json_encode($d), $result->diagnostics),
        );
    }
}
