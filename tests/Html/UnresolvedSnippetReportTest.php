<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-093: when losses are reported and no snippet use expands, each unresolved use is reported first, in document
 * order, on the readonly path. The expected records are the engine path's on typed-api 259e6920.
 */
final class UnresolvedSnippetReportTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<array{0: string, 1: string}>}>
     */
    public static function cases(): array
    {
        return [
            'one use' => [
                'a {{ $missing }}' . "\n",
                '<p>a {{ $missing }}</p>',
                [['/children/0/children/1', 'No snippet is named "$missing". Wrote the use as text.']],
            ],
            'two uses and a paragraph' => [
                'a {{ $x }} b {{ $y }}' . "\n\n" . 'c' . "\n",
                '<p>a {{ $x }} b {{ $y }}</p>' . "\n" . '<p>c</p>',
                [
                    ['/children/0/children/1', 'No snippet is named "$x". Wrote the use as text.'],
                    ['/children/0/children/3', 'No snippet is named "$y". Wrote the use as text.'],
                ],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<array{0: string, 1: string}> $entries
     */
    #[DataProvider('cases')]
    public function testUnresolvedUsesAreReportedOnTheReadonlyPath(string $source, string $html, array $entries): void
    {
        $result = Carve::renderWithDiagnostics($source);

        $this->assertNotNull((new ReadonlyHtml())->ofSource($source, null, true));
        $this->assertSame($html, $result->html);
        $this->assertSame($entries, array_map(
            static fn (Diagnostic $d): array => [$d->path, $d->message],
            $result->diagnostics,
        ));
    }
}
