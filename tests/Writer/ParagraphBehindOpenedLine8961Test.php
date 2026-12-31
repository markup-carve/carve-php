<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-166 (carve#8961): a line that opens a block in the bare text takes the escape, and the paragraph behind
 * the blank line takes none.
 */
final class ParagraphBehindOpenedLine8961Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function forms(): iterable
    {
        yield 'authored text of the issue' => ["[^a]: a\\---->\n- (*\n\n  -= {{ \$v }} [a](javascript:a) +\n"];
        yield 'authored text, short' => ["[^a]: a\\---->\n- b\n\n  -= x\n"];
        yield 'reported hyphen in a footnote' => ["[^a]: a\n  \\- b\n\n  -= x\n"];
        yield 'reported hyphen in an item' => ["- a\n  \\- b\n\n  -x\n"];
        yield 'another opener character' => ["- a\n  \\- b\n\n  +x\n"];
        yield 'number sign' => ["- a\n  \\- b\n\n  #x\n"];
        yield 'reported star, and a star that is escaped on its own' => ["- a\n  \\* b\n\n  \\*x\n"];
        yield 'two paragraphs behind' => ["- a\n  \\- b\n\n  -x\n\n  -y\n"];
        yield 'two lines behind' => ["- a\n  \\- b\n\n  -x\n  -y\n"];
        yield 'quote around' => ["> - a\n>   \\- b\n>\n>   -x\n"];
        yield 'group behind another block' => ["= h\n\n- a\n  \\- b\n\n  -x\n"];
        yield 'later paragraph that opens a block too' => ["- a\n  \\- b\n\n  \\- c\n"];
    }

    #[DataProvider('forms')]
    public function testKeepsTheParagraphBehindBare(string $source): void
    {
        $written = Carve::formatWithDiagnostics($source);
        self::assertSame([$source, []], [$written->source, $written->diagnostics]);
    }
}
