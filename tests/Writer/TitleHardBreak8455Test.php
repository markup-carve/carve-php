<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-040, C2-I-102: a title that ends in a hard break has a spelling, any other title with a break has none (carve#8455).
 */
final class TitleHardBreak8455Test extends TestCase
{
    public function testAFinalHardBreakIsABackslashAndASpace(): void
    {
        self::assertSame(["::: \"\\ \"\na\n:::\n", []], $this->written([new HardBreak()]));
        self::assertSame(["::: \"x\\ \"\na\n:::\n", []], $this->written([new Text('x'), new HardBreak()]));
        self::assertSame("::: \"\\ \"\na\n:::\n", Carve::format("::: \"\\ \"\na"));
    }

    public function testATitleInAHardBreakBlockKeepsTheBackslash(): void
    {
        $inner = new Div([new Paragraph([new Text('a')])], title: [new Text('x'), new HardBreak()]);
        $written = Carve::writeWithDiagnostics(new Document([
            new Div([$inner], attrs: new Attributes(classes: ['hardbreaks'])),
        ]));

        self::assertSame([":::: \\\n::: \"x\\ \"\na\n:::\n::::\n", []], [$written->source, $written->diagnostics]);
    }

    public function testAnyOtherBreakLosesTheTitle(): void
    {
        $lost = [":::\na\n:::\n", ['field-unspellable /children/0/title']];
        self::assertSame($lost, $this->written([new Text('x'), new SoftBreak()]));
        self::assertSame($lost, $this->written([new Text('x'), new HardBreak(), new Text('y')]));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $title
     *
     * @return array{string, list<string>}
     */
    private function written(array $title): array
    {
        $written = Carve::writeWithDiagnostics(new Document([new Div([new Paragraph([new Text('a')])], title: $title)]));

        return [
            $written->source,
            array_values(array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics)),
        ];
    }
}
