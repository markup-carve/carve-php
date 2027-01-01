<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-138, C2-N-063: the range of a dropped attribute is the attribute, in an included file too, counted in that file.
 */
final class IncludedAttributeRange8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function files(): iterable
    {
        yield 'a paragraph' => ["{a=b data-carve-raw=x}\np\n", 'data-carve-raw=x'];
        yield 'a span' => ["p [t]{data-carve-raw=x}\n", 'data-carve-raw=x'];
        yield 'an equal attribute in the content' => ["[`{data-carve-raw=x}`]{.a data-carve-raw=x}\n", 'data-carve-raw=x'];
        yield 'a code block' => ["{data-carve-raw=x}\n```\n{data-carve-raw=x}\n```\n", 'data-carve-raw=x'];
    }

    #[DataProvider('files')]
    public function testRange(string $part, string $attribute): void
    {
        $alone = $this->ranges($part, Carve::renderWithDiagnostics($part)->diagnostics);
        self::assertStringStartsWith($attribute . ' ', $alone[0] ?? '');

        $options = new Options(includes: new Includes(static fn (): IncludeResponse => new IncludeResponse($part, 'e.crv')));
        foreach (["{{ e.crv }}\n", "padding {data-carve-raw=x}\n\n> {{ e.crv }}\n"] as $main) {
            $included = Carve::renderWithDiagnostics($main, $options)->diagnostics;
            self::assertSame($alone, $this->ranges($part, $included));
            self::assertEquals($included, Engine::renderWithDiagnostics($main, $options)->diagnostics);
        }
    }

    public function testAReferenceTakesNoRangeOfTheIncludingFile(): void
    {
        $options = new Options(
            includes: new Includes(static fn (): IncludeResponse => new IncludeResponse("p [t][k]\n", 'e.crv')),
        );
        $found = Carve::renderWithDiagnostics("{data-carve-raw=x}\n[k]: /u\n\n{{ e.crv }}\n", $options)->diagnostics;

        self::assertSame(['[t][k] 2'], $this->ranges("p [t][k]\n", $found));
    }

    /**
     * @param string $file
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<string>
     */
    private function ranges(string $file, array $entries): array
    {
        return array_values(array_map(static function (Diagnostic $entry) use ($file): string {
            $start = $entry->range->startOffset ?? 0;

            return substr($file, $start, ($entry->range->endOffset ?? 0) - $start) . ' ' . $start;
        }, $entries));
    }
}
