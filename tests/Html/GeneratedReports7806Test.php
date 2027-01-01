<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-129, C2-H-205, C2-N-079: what a render reports, and in which order.
 */
final class GeneratedReports7806Test extends TestCase
{
    /**
     * @param string $source
     * @param array<string, mixed> $map
     * @param array<string> $expected
     */
    #[DataProvider('sources')]
    public function testReportsInTheOrderTheRenderReachesThem(string $source, array $map, array $expected): void
    {
        [$options, $host] = Opts::render(Corpus::caseOptions(['options' => $map, 'files' => ['b.crv' => ['text' => "x\n"]]]));
        $rendered = Carve::renderWithDiagnostics($source, $options, $host);

        $this->assertSame($expected, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $rendered->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string>}>
     */
    public static function sources(): iterable
    {
        yield 'two expanded includes' => [
            "{{ b.crv }}\n\n{{ b.crv }}\n",
            ['roundtrip' => true],
            ['include-expanded-roundtrip /children/0', 'include-expanded-roundtrip /children/1'],
        ];
    }
}
