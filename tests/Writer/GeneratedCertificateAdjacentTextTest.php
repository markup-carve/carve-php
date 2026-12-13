<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeneratedCertificateAdjacentTextTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function adjacentRuns(): iterable
    {
        yield 'paired colons across two nodes' => [[':::a', ':b'], "\\::\\:a:b\n"];
        yield 'four colons across three nodes' => [[':', ':', '::a'], "\\::::a\n"];
    }

    /**
     * Adjacent source text can need a repair after the first successful read-back.
     *
     * @param list<string> $parts
     * @param string $expected
     *
     * @return void
     */
    #[DataProvider('adjacentRuns')]
    public function testGeneratedSourceKeepsCanonicalRepair(array $parts, string $expected): void
    {
        $tree = new Document([new Paragraph(array_map(static fn (string $part): Text => new Text($part), $parts))]);

        self::assertSame($expected, Writer::writeWithDiagnostics($tree, readsSupplied: false)->source);
    }
}
