<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-102, C2-W-160: a hard break that ends the label of a leaf extension keeps its one-line form without a layout.
 */
final class LeafLabelEndBreak7806Test extends TestCase
{
    #[DataProvider('sources')]
    public function testTheTreeIsWrittenOnOneLine(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        $this->assertSame($source, $written->source);
        $this->assertSame([], $written->diagnostics);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'behind text' => ["::foo[a\\ ]\n"];
        yield 'alone' => ["::foo[\\ ]\n"];
        yield 'behind a reference' => ["::foo[[a][none]\\ ]\n"];
        yield 'with attributes' => ["::foo[a\\ ]{#i .k}\n"];
        yield 'behind another break' => ["::foo[a\\ b\\ ]\n"];
        yield 'behind a backslash' => ["::foo[a\\\\\\ ]\n"];
        yield 'in a hard-break block' => ["::: \\\n::foo[a\\ ]\n:::\n"];
        yield 'behind a backslash in a hard-break block' => ["::: \\\n::foo[a\\\\\\ b\\ ]\n:::\n"];
    }
}
