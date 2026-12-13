<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\ReadbackPrint;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadbackPrintProvenTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pairs(): iterable
    {
        yield 'same paragraph' => ["Some *strong* and `code`.\n", "Some *strong* and `code`.\n"];
        yield 'other text' => ["Some *strong* text.\n", "Some *strong* test.\n"];
        yield 'other mark' => ["Some *strong* text.\n", "Some _strong_ text.\n"];
        yield 'escaped mark' => ["a \\*b\\* c\n", "a *b* c\n"];
        yield 'same table' => ["|= a |= b |\n| 1 | 2 |\n", "|= a |= b |\n| 1 | 2 |\n"];
        yield 'table cell header' => ["|= a |= b |\n| 1 | 2 |\n", "| a | b |\n| 1 | 2 |\n"];
        yield 'list spacing' => ["- a\n- b\n", "- a\n\n- b\n"];
        yield 'heading level' => ["= Title\n", "== Title\n"];
        yield 'heading attributes' => ["{#a}\n= Title\n", "{#b}\n= Title\n"];
        yield 'code block language' => ["```php\nx\n```\n", "```js\nx\n```\n"];
        yield 'link and text' => ["[a](https://x.test)\n", "\\[a\\](https://x.test)\n"];
        yield 'abbreviation' => ["*[HTML]: Hyper\n\nAn HTML page.\n", "*[HTML]: Hyper\n\nAn HTML page.\n"];
    }

    /**
     * The walk proves only what the prints agree on.
     *
     * @param string $a
     * @param string $b
     *
     * @return void
     */
    #[DataProvider('pairs')]
    public function testProvenOnlyWhenPrintsAgree(string $a, string $b): void
    {
        $left = Carve::parse($a);
        $right = Carve::parse($b);
        $printsAgree = $this->print($left) === $this->print($right);

        $proven = $this->walk()->proven($left, $right);

        self::assertTrue(!$proven || $printsAgree);
        if ($a === $b && !str_contains($a, '*[')) {
            self::assertTrue($proven);
        }
    }

    /**
     * Two adjacent text nodes print as one, so a split text is left to the prints.
     *
     * @return void
     */
    public function testAdjacentTextIsLeftToThePrints(): void
    {
        $split = new Document([new Paragraph([new Text('ab'), new Text('c')])]);
        $joined = new Document([new Paragraph([new Text('abc')])]);

        self::assertFalse($this->walk()->proven($split, $joined));
    }

    /**
     * A generated tree whose first write needs its escapes still writes the canonical source.
     *
     * @return void
     */
    public function testGeneratedWriteKeepsItsSource(): void
    {
        $tree = new Document([new Paragraph([new Text('a *b* [c] `d` {e}')])]);

        self::assertSame("a \\*b* [c] \\`d\\` {e}\n", Writer::writeWithDiagnostics($tree, readsSupplied: false)->source);
    }

    private function print(Document $tree): string
    {
        return $this->walk()->print($tree);
    }

    private function walk(): ReadbackPrint
    {
        return new ReadbackPrint(new ReadonlyInput(kinds: true, readBack: true, nodeIds: false));
    }
}
