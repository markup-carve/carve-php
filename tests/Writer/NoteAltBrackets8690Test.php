<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-097 (carve#8690, carve#8700): the clause alone decides which brackets of an alt text take a backslash, also behind
 * an open `^[`.
 */
final class NoteAltBrackets8690Test extends TestCase
{
    #[DataProvider('alts')]
    public function testFormat(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame([$expected, []], [$result->source, $result->diagnostics]);
        $this->assertSame($expected, Carve::format($expected));
        $this->assertSame($expected, Carve::write(Carve::parse($source)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function alts(): iterable
    {
        yield 'balanced pair (CC-8929)' => ["![[^ %%]]()\n", "![[^ %%]]()\n"];
        yield 'lone bracket behind a pair (CC-8930)' => ["^[![[^ %%][^]()\n", "^[![[^ %%]\\[^]()\n"];
        yield 'three lines (CC-8931)' => [
            "^[![[][[^ %%]\n![[^] %%](u)\n![[^] %%](u)\n",
            "^[![[]\\[[^ %%]\n!\\[[^\\] %%](u)\n!\\[\\[^\\] %%](u)\n",
        ];

        yield 'lone bracket (CC-8932)' => ["^[![[^]()\n", "^[![\\[^]()\n"];
        yield 'a note opener in the alt' => ["x ![\\[^[]\\[^](u) y\n", "x ![\\[^[]\\[^](u) y\n"];
        yield 'the pair takes the escape (carve#8700)' => ["^[![[^ x\\][]]xx](u)\n", "^[![[^ x\\][]]xx](u)\n"];
        yield 'every bracket has a partner (carve#8700)' => ["^[![[^ x][^y[x]]](u)\n", "^[![[^ x][^y[x]]](u)\n"];
        yield 'in a cell' => ["| a | ^[![[^ x\\][]]xx](u) |\n", "| a | ^[![[^ x\\][]]xx](u) |\n"];
    }
}
