<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-035 (carve-php#7997): a line break behind the marker of a heading is reported, and the heading reads back.
 */
final class HeadingLeadBreaks7997Test extends TestCase
{
    /**
     * @var string
     */
    private const SOFT = '{"type":"soft_break"}';

    /**
     * @var string
     */
    private const A = '{"type":"text","value":"a"}';

    /**
     * @var string
     */
    private const LINK = '{"type":"link","href":"/u","key":"","namespace":"link","refForm":"collapsed","children":[]}';

    /**
     * @var string
     */
    private const METADATA = '"metadata":{"title":[{"type":"text","value":"q"}]}';

    /**
     * @param string $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheHeadingReadsBack(string $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":["s"]}],'
            . '"children":[' . $blocks . ']}',
        );
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame([...UnusedExtensionList::losses($blocks, 'field-unspellable /extensions'), ...$losses], array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
        $headings = 0;
        foreach ((new NodeWalker(Carve::parse($written->source)))->all() as $node) {
            $headings += $node instanceof Heading ? 1 : 0;
        }
        $this->assertSame(substr_count($blocks, '"heading"'), $headings);
    }

    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $lost = 'structure-unspellable /children/0/children/';
        $x = '{"type":"paragraph","children":[{"type":"text","value":"x"}]}';
        $a = self::heading(self::SOFT, self::A);

        yield 'ticket' => [$a, "== a\n", [$lost . '0']];
        yield 'strong' => [
            self::heading(self::SOFT, '{"type":"strong","children":[' . self::A . ']}'),
            "== *a*\n",
            [$lost . '0'],
        ];

        yield 'hard break' => [self::heading(self::SOFT, '{"type":"hard_break"}', self::A), "== \\\n   a\n", [$lost . '0']];
        yield 'two breaks' => [self::heading(self::SOFT, self::SOFT, self::A), "== a\n", [$lost . '0', $lost . '1']];
        yield 'break behind the content' => [
            self::heading(self::SOFT, self::A, self::SOFT, self::A),
            "== a\n   a\n",
            [$lost . '0'],
        ];

        yield 'blank and empty texts' => [
            self::heading('{"type":"text","value":""}', self::SOFT, '{"type":"text","value":" "}', self::SOFT, self::A),
            "== a\n",
            [$lost . '1', $lost . '3'],
        ];

        yield 'line feed in the text' => [
            self::heading('{"type":"text","value":"\na"}'),
            "== a\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'CRLF in the text' => [
            self::heading('{"type":"text","value":"\r\na"}'),
            "== a\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'ruby without content' => [
            self::heading('{"type":"ruby","pairs":[]}', self::SOFT, self::A),
            "== a\n",
            [$lost . '0', $lost . '1'],
        ];

        yield 'break with a language in a list item' => [
            self::item(self::heading('{"type":"soft_break","lang":"fr"}', self::A)),
            "- == a\n",
            [$lost . '0/children/0/children/0', 'field-unspellable /children/0/children/0/children/0/children/0/lang'],
        ];

        yield 'break in small caps in a list item' => [
            self::item(self::heading('{"type":"small_caps","children":[' . self::SOFT . ',' . self::A . ']}')),
            "- == a\n",
            [$lost . '0/children/0/children/0'],
        ];

        yield 'pair without content' => [
            self::heading('{"type":"strong","children":[]}', self::SOFT, self::A),
            "== a\n",
            [$lost . '0', $lost . '1'],
        ];

        yield 'break in small caps' => [
            self::heading('{"type":"small_caps","children":[' . self::SOFT . ',' . self::A . ']}'),
            "== a\n",
            [$lost . '0', $lost . '0/children/0'],
        ];

        yield 'break in a fallback' => [
            self::heading(
                '{"type":"inline_extension","name":"x.y","version":"1","children":[],"fallback":[' . self::SOFT . ',' . self::A . ']}',
            ),
            "== a\n",
            [$lost . '0', $lost . '0/fallback/0'],
        ];

        yield 'break with attributes and a language' => [
            self::heading('{"type":"soft_break","attrs":{"id":"b"},"lang":"fr"}', self::A),
            "== a\n",
            [$lost . '0', 'field-unspellable /children/0/children/0/attrs'],
        ];

        yield 'loss behind the break' => [
            self::heading(self::SOFT, '{"type":"text","value":" a"}'),
            "==  a\n",
            [$lost . '0', 'field-unspellable /children/0/children/1/value'],
        ];

        yield 'reference without content' => [
            self::heading(self::LINK, self::SOFT, self::A),
            "== a\n",
            [$lost . '0', $lost . '1'],
        ];

        yield 'CRLF over two texts' => [
            self::heading('{"type":"text","value":"\n\r"}', '{"type":"text","value":""}', '{"type":"text","value":"\na"}'),
            "== a\n",
            ['field-unspellable /children/0/children/0/value', 'field-unspellable /children/0/children/2/value'],
        ];

        yield 'CRLF around nodes without content' => [
            self::heading('{"type":"text","value":"\r"}', '{"type":"ruby","pairs":[]}', '{"type":"text","value":"\na"}'),
            "== a\n",
            ['field-unspellable /children/0/children/0/value', $lost . '1', 'field-unspellable /children/0/children/2/value'],
        ];

        yield 'direction of a reference without content' => [
            self::heading(str_replace('"key"', '"dir":"rtl","key"', self::LINK), self::SOFT, self::A),
            "== a\n",
            [$lost . '0', 'field-unspellable /children/0/children/0/dir', $lost . '1'],
        ];

        yield 'direction of a ruby without content' => [
            self::heading('{"type":"ruby","pairs":[],"dir":"rtl"}', self::SOFT, self::A),
            "== a\n",
            [$lost . '0', 'field-unspellable /children/0/children/0/dir', $lost . '1'],
        ];

        yield 'metadata of an empty text behind the break' => [
            self::heading(self::SOFT, '{"type":"text","value":"",' . self::METADATA . '}', self::A),
            "== a\n",
            [$lost . '0', 'field-unspellable /children/0/children/1/metadata'],
        ];

        yield 'CR without a line feed' => [
            self::heading(self::SOFT, '{"type":"text","value":"\r"}', self::A),
            "== \ra\n",
            [$lost . '0'],
        ];

        yield 'metadata of a blank text' => [
            self::heading('{"type":"text","value":" ",' . self::METADATA . '}', self::SOFT, self::A),
            "== a\n",
            ['field-unspellable /children/0/children/0/metadata', $lost . '1'],
        ];

        yield 'field in the slot of an extension' => [
            self::heading(
                '{"type":"inline_extension","name":"x.y","version":"1","children":[],"slots":{"s":[{"type":"strong","dir":"rtl",'
                . '"children":[' . self::A . ']}]},"fallback":[' . self::SOFT . ']}',
                self::A,
            ),
            "== a\n",
            [$lost . '0', 'field-unspellable /children/0/children/0/slots/s/0/dir', $lost . '0/fallback/0'],
        ];

        yield 'heading with attributes' => [
            '{"type":"heading","level":2,"attrs":{"id":"i"},"children":[' . self::SOFT . ',' . self::A . ']}',
            "{#i}\n== a\n",
            [$lost . '0'],
        ];

        yield 'two headings' => [$a . ',' . $a, "== a\n\n== a\n", [$lost . '0', 'structure-unspellable /children/1/children/0']];
        yield 'in a quote' => ['{"type":"block_quote","children":[' . $x . ',' . $a . ']}', "> x\n>\n> == a\n", [$lost . '1/children/0']];
        yield 'in a div' => ['{"type":"div","children":[' . $a . ']}', ":::\n== a\n:::\n", [$lost . '0/children/0']];
        yield 'first in a list item' => [self::item($a), "- == a\n", [$lost . '0/children/0/children/0']];
        yield 'CRLF first in a list item' => [
            self::item(self::heading('{"type":"text","value":"\r\na"}')),
            "- == a\n",
            ['field-unspellable /children/0/children/0/children/0/children/0/value'],
        ];

        yield 'second in a list item' => [self::item($x . ',' . $a), "- x\n\n  == a\n", [$lost . '0/children/1/children/0']];
    }

    /**
     * C2-W-057: a heading without content is left out and reported.
     */
    #[DataProvider('blanks')]
    public function testLosesABlankHeading(string ...$inlines): void
    {
        $tree = '{"type":"document","astVersion":"3.0","children":[' . self::heading(...$inlines) . ']}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree));

        $this->assertSame("\n", $written->source);
        $this->assertSame(
            ['/children/0'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    public function testABlankHeadingBehindARefusedSourceIsLeftOut(): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"block_extension","name":"x.y","version":"1","children":[],"source":{"form":"div","name":"foo",'
            . '"body":":::\nq\n"},"fallback":[' . self::heading('{"type":"text","value":"\n"}') . ']}]}',
        ));

        $this->assertSame("\n", $written->source);
        $paths = array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics);
        $this->assertSame(['/children/0', '/children/0/fallback/0'], $paths);
    }

    public function testManyLineFeedsLeaveTheHeading(): void
    {
        $heading = new Heading([new Text(str_repeat("\n", 1000000) . 'a')], 2);

        $this->assertSame("== a\n", Carve::writeWithDiagnostics(new Document([$heading]))->source);
    }

    public function testAnItemWithABlankHeadingIsEmpty(): void
    {
        $item = self::item(self::heading('{"type":"ruby","pairs":[]}'));
        $written = Carve::writeWithDiagnostics(
            Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $item . ']}'),
        );

        $this->assertSame("- %%\n", $written->source);
    }

    public function testABlankHeadingNamesItsReference(): void
    {
        foreach ([[self::LINK], [self::SOFT, self::LINK], ['{"type":"text","value":"\n"}', self::LINK]] as $inlines) {
            $written = Carve::writeWithDiagnostics(
                Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . self::heading(...$inlines) . ']}'),
            );

            $this->assertSame("\n", $written->source);
            $this->assertSame(
                ['/children/0', '/children/0/children/' . (count($inlines) - 1)],
                array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
            );
        }
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function blanks(): iterable
    {
        yield 'line feed' => ['{"type":"text","value":"\n"}'];
        yield 'CRLF' => ['{"type":"text","value":"\r\n"}'];
        yield 'break and line feed' => [self::SOFT, '{"type":"text","value":" \n"}'];
        yield 'line feed in small caps' => ['{"type":"small_caps","children":[{"type":"text","value":"\n"}]}'];
        yield 'CRLF over two texts' => ['{"type":"text","value":"\r"}', '{"type":"text","value":"\n"}'];
        yield 'text with metadata' => ['{"type":"text","value":" ",' . self::METADATA . '}', self::SOFT];
        yield 'ruby' => ['{"type":"ruby","pairs":[]}'];
    }

    /**
     * A cell holds no heading, so the text is written and the loss of the heading covers the break.
     */
    public function testACellKeepsTheTextOfAHeading(): void
    {
        $cell = static fn (string $heading): string => '{"type":"document","astVersion":"3.0","children":[{"type":"table",'
            . '"columns":[{"type":"table_column"}],"children":[{"type":"table_body","children":[{"type":"table_row","children":'
            . '[{"type":"table_cell","header":false,"children":[' . $heading . ']}]}]}]}]}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($cell(self::heading(self::SOFT, self::A))));

        $this->assertSame("| a |\n", $written->source);
        $this->assertSame(
            ['/children/0/children/0/children/0/children/0'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    private static function heading(string ...$inlines): string
    {
        return '{"type":"heading","level":2,"children":[' . implode(',', $inlines) . ']}';
    }

    private static function item(string $blocks): string
    {
        return '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":'
            . '[{"type":"list_item","children":[' . $blocks . ']}]}';
    }
}
