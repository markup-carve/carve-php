<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-138: the report of a denied autolink names the node in a run on source and the field on a supplied tree.
 */
final class DeniedAutolinkPathTest extends TestCase
{
    /**
     * @param string $source
     * @param list<string> $paths
     * @param array<string, string> $options
     */
    #[TestWith(["<javascript:1>\n", ['/children/0/children/0'], ['profile' => 'comment']])]
    #[TestWith(["<javascript:1>\n", ['/children/0/children/0']])]
    #[TestWith(["x *<javascript:1>*\n", ['/children/0/children/1/children/0']])]
    #[TestWith(["[a](javascript:1)\n", ['/children/0/children/0/href']])]
    public function testNamesTheNodeOnSource(string $source, array $paths, array $options = []): void
    {
        self::assertSame($paths, self::paths(Carve::renderWithDiagnostics($source, ...Opts::render($options))->diagnostics));
    }

    /**
     * A file name in a position is no source text.
     */
    #[TestWith([''])]
    #[TestWith([',"pos":{"startLine":1,"startColumn":1,"endLine":1,"endColumn":5,"startOffset":0,"endOffset":4,"file":"a.crv"}'])]
    public function testNamesTheFieldOnSuppliedTree(string $position): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":['
            . '{"type":"autolink","href":"javascript:1"' . $position . '}]}]}');

        self::assertSame(['/children/0/children/0/href'], self::paths(Carve::renderWithDiagnostics($tree)->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string|null>
     */
    private static function paths(array $entries): array
    {
        return array_map(static fn (Diagnostic $entry): ?string => $entry->path, $entries);
    }
}
