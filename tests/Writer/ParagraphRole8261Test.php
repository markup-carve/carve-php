<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ParagraphRole8261Test extends TestCase
{
    public function testFinalCarriageReturnPromotesTheParagraphOnReadBack(): void
    {
        foreach (["![]()\r" => "![]()\r", "![a](u) \r" => "![a](u)\r", "\$\$`x`\r" => "\$\$`x`\r"] as $source => $written) {
            $result = Carve::formatWithDiagnostics($source);
            self::assertSame($written . "\n", $result->source);
            self::assertSame(['/children/0', '/children/0/children/1/value'], array_column($result->diagnostics, 'path'));
            foreach ($result->diagnostics as $loss) {
                self::assertSame('field-unspellable', $loss->code->value);
            }
        }
    }

    public function testOnlyOneCarriageReturnJoinsTheLineFeed(): void
    {
        $result = Carve::formatWithDiagnostics("![]()\r\r");
        self::assertSame(['/children/0/children/1/value'], array_column($result->diagnostics, 'path'));
        self::assertSame([], Carve::formatWithDiagnostics("![]()\r\n")->diagnostics);
    }

    public function testCommentLinesKeepTheFirstLineRole(): void
    {
        $result = Carve::formatWithDiagnostics("![]()\r \n%% x\n");
        self::assertSame("![]()\r\n%% x\n", $result->source);
        self::assertSame(['/children/0', '/children/0/children/1/value'], array_column($result->diagnostics, 'path'));
    }

    public function testSuppliedTextIsTrimmedBeforeTheLineEndingIsRead(): void
    {
        $tree = new Document([new Paragraph([new Image('', ''), new Text("\r \t")])]);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame("![]()\r\n", $result->source);
        self::assertSame(['/children/0', '/children/0/children/1/value'], array_column($result->diagnostics, 'path'));
    }
}
