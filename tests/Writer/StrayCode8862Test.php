<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: the backticks of a text beside a node without a spelling take a backslash each.
 */
final class StrayCode8862Test extends TestCase
{
    /**
     * @var string
     */
    private const FENCED = '``[z](u)`c`';

    /**
     * @var string
     */
    private const ESCAPED = '\\`\\`\\[z](u)\\`c\\`';

    /**
     * @var array{type: string, form: string, value: string}
     */
    private const LOST = ['type' => 'comment', 'form' => 'braced', 'value' => 'q %} r'];

    public function testInFrontOfAComment(): void
    {
        $this->assertSame(
            [
                self::ESCAPED . "{% q %} r %}y\n", [
                    'field-unspellable /children/0/children/1/value',
                    'field-unspellable /children/0/children/2/value',
                ],
            ],
            $this->write($this->paragraph($this->text(self::FENCED), self::LOST, $this->text('y'))),
        );
    }

    public function testInStrongTextAndBehindTheComment(): void
    {
        $this->assertSame(
            [
                "*$\\`m\\`*{% q %} r %}c\\` d\n", [
                    'field-unspellable /children/0/children/1/value',
                    'field-unspellable /children/0/children/2/value',
                ],
            ],
            $this->write($this->paragraph($this->strong('$`m`'), self::LOST, $this->text('c` d'))),
        );
    }

    public function testABlockWhoseStraySpanStaysKeepsItsSpelling(): void
    {
        $line = $this->paragraph(['type' => 'code', 'value' => 'q'], ['type' => 'code', 'value' => 'z'], $this->text(' a `b'));
        $this->assertSame(
            '`qz` a `b' . "\n\n" . self::ESCAPED . "\n",
            $this->write($line, $this->paragraph($this->text(self::FENCED), ['type' => 'soft_break']))[0],
        );
    }

    /**
     * C2-W-068: an escape counts for the width of its cell.
     */
    public function testInAnAlignedTable(): void
    {
        $lossy = [$this->text(self::FENCED), ['type' => 'symbol', 'name' => 'a b'], $this->text(self::FENCED)];
        $rows = [];
        foreach ([$lossy, [$this->text('x')]] as $children) {
            $cell = ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'cell_paragraph', 'children' => $children]]];
            $rows[] = ['type' => 'table_row', 'children' => [$cell]];
        }
        $body = ['type' => 'table_body', 'children' => $rows];
        $table = ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]];
        $options = new Options(alignTables: true);
        $source = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)), $options)->source;
        $line = self::ESCAPED . ':a b:' . self::ESCAPED;
        $this->assertSame("| $line |\n| " . str_pad('x', strlen($line)) . " |\n", $source);
    }

    public function testInFrontOfABreakThatEndsTheParagraph(): void
    {
        $this->assertSame(
            [self::ESCAPED . "\n", ['structure-unspellable /children/0/children/1']],
            $this->write($this->paragraph($this->text(self::FENCED), ['type' => 'soft_break'])),
        );
    }

    /**
     * `param array<string, mixed> $node
     */
    #[DataProvider('lostNodes')]
    public function testNoSpanInFrontOfANode(array $node): void
    {
        $source = $this->write($this->paragraph($this->text(self::FENCED), $node))[0];

        $this->assertStringNotContainsString('<code>', Carve::render($source));
    }

    /**
     * `return iterable<string, array{array<string, mixed>}>
     */
    public static function lostNodes(): iterable
    {
        $text = ['type' => 'text', 'value' => 'a'];

        yield 'a symbol' => [['type' => 'symbol', 'name' => 'a b']];
        yield 'a link' => [['type' => 'link', 'href' => "a\nb", 'children' => [$text]]];
        yield 'a text with a line feed' => [['type' => 'text', 'value' => "a\nb"]];
        yield 'small caps' => [['type' => 'small_caps', 'children' => [$text]]];
    }

    public function testInACaptionATitleAndARubyBase(): void
    {
        $break = ['type' => 'soft_break'];
        $caption = ['type' => 'caption', 'children' => [$this->paragraph($this->text(self::FENCED), $break)]];
        $body = [$this->paragraph($this->text('q'))];
        $base = [$this->text(self::FENCED), self::LOST];
        $ruby = ['type' => 'ruby', 'pairs' => [['type' => 'ruby_pair', 'base' => $base, 'annotation' => [$this->text('a')]]]];

        $this->assertSame(
            "> q\n^ " . self::ESCAPED . "\n",
            $this->write(['type' => 'block_quote', 'children' => $body, 'caption' => $caption])[0],
        );
        $this->assertStringContainsString(
            self::ESCAPED . '{% q %} r %}',
            $this->write(['type' => 'admonition', 'kind' => 'note', 'title' => $base, 'children' => $body])[0],
        );
        $this->assertStringContainsString(self::ESCAPED . '{% q %} r %}', $this->write($this->paragraph($ruby))[0]);
    }

    public function testTheKeyOfACollapsedReferenceStays(): void
    {
        $key = ['key' => 'a```b', 'namespace' => 'link'];
        $link = ['type' => 'link', 'href' => '/u', 'refForm' => 'collapsed', 'children' => [$this->text('a```b')]] + $key;
        [$source, $losses] = $this->write(
            $this->paragraph($this->text(self::FENCED . ' '), $link, self::LOST),
            ['type' => 'link_reference_definition', 'href' => '/u'] + $key,
        );

        $this->assertStringContainsString('[a```b][]', $source);
        $this->assertSame([], preg_grep('~/key$~', $losses));
    }

    public function testInTheLabelOfAFullReference(): void
    {
        $key = ['key' => 'a', 'namespace' => 'link'];
        $link = ['type' => 'link', 'href' => '/u', 'refForm' => 'full', 'children' => [$this->text(self::FENCED)]] + $key;
        [$source] = $this->write(
            $this->paragraph($link, self::LOST),
            ['type' => 'link_reference_definition', 'href' => '/u'] + $key,
        );

        $this->assertStringNotContainsString('<code>', Carve::render($source));
    }

    public function testTheReportOfAnotherTextHoldsNoEscapeBack(): void
    {
        $line = $this->paragraph($this->text(self::FENCED), self::LOST, $this->text('```'));

        $this->assertStringStartsWith(self::ESCAPED . '{% q %} r %}', $this->write($line)[0]);
    }

    public function testTheSegmentsOfAParagraphAreNoLeaf(): void
    {
        $line = ['segments' => []] + $this->paragraph($this->text(self::FENCED), self::LOST);
        $other = $this->paragraph($this->text('a `b'), self::LOST);

        $this->assertSame(self::ESCAPED . "{% q %} r %}\n\na `b{% q %} r %}\n", $this->write($line, $other)[0]);
    }

    public function testALossOfTheDocumentHasNoLeaf(): void
    {
        $line = static fn (array $node): array => ['type' => 'line', 'children' => [$node]];
        $block = [
            'type' => 'line_block',
            'children' => [$line($this->text("\t:::")), $line(['type' => 'code', 'value' => 'x'])],
        ];

        $this->assertNotSame([], $this->write($block)[1]);
    }

    public function testTheReportOfAnotherBlockHoldsNoEscapeBack(): void
    {
        $line = $this->paragraph($this->text(self::FENCED), ['type' => 'soft_break']);
        $comment = ['type' => 'comment', 'form' => 'braced', 'value' => 'q `` %} r'];
        $taken = [$this->text('x'), ['type' => 'comment', 'form' => 'line', 'value' => 'q'], ['type' => 'code', 'value' => '\\']];

        $this->assertStringStartsWith(self::ESCAPED . "\n\n", $this->write($line, $this->paragraph($this->text('a'), $comment))[0]);
        $this->assertStringStartsWith(
            self::ESCAPED . "{% q %} r %}\n\n",
            $this->write($this->paragraph($this->text(self::FENCED), self::LOST), $this->paragraph(...$taken))[0],
        );
    }

    public function testInAListItemAndInASplitText(): void
    {
        $line = $this->paragraph($this->text('``[z](u)'), $this->text('`c`'), self::LOST);
        $list = [

            'type' => 'list',
            'marker' => [
                'kind' => 'bullet',
                'char' => '-',
            ],
            'spacing' => 'tight',
            'children' => [['type' => 'list_item', 'children' => [$line]]],
        ];

        $this->assertSame(self::ESCAPED . "{% q %} r %}\n", $this->write($line)[0]);
        $this->assertSame('- ' . self::ESCAPED . "{% q %} r %}\n", $this->write($list)[0]);
    }

    public function testTheOtherBlocksStayAsTheyAre(): void
    {
        $blocks = [
            $this->paragraph($this->text('a `b')), $this->paragraph($this->text(self::FENCED), self::LOST),
            $this->paragraph($this->text('c `d')),
        ];

        $this->assertSame("a `b\n\n" . self::ESCAPED . "{% q %} r %}\n\nc `d\n", $this->write(...$blocks)[0]);
    }

    public function testACodeSpanOfTheTreeStays(): void
    {
        $code = ['type' => 'code', 'value' => 'x'];

        $this->assertSame(
            '`x` ' . self::ESCAPED . "{% q %} r %}\n",
            $this->write($this->paragraph($code, $this->text(' ' . self::FENCED), self::LOST))[0],
        );
    }

    /**
     * C2-W-069: the form of a pair comes from what the comment leaves as text.
     */
    #[DataProvider('comments')]
    public function testThePairInFrontOfAComment(string $value, string $source): void
    {
        $comment = ['type' => 'comment', 'form' => 'braced', 'value' => $value];

        $this->assertSame($source, $this->write($this->paragraph($this->strong('m'), $comment, $this->text('c')))[0]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function comments(): iterable
    {
        yield 'a blank behind the closer' => ['q %} r', "*m*{% q %} r %}c\n"];
        yield 'a letter behind the closer' => ['q %}r', "{*m*}{% q %}r %}c\n"];
        yield 'another comment behind the closer' => ['q %}{% r', "{*m*}{% q %}{% r %}c\n"];
        yield 'a wide letter behind the closer' => ['q %}א', "{*m*}{% q %}א %}c\n"];
        yield 'no closer' => ['q', "{*m*}{% q %}c\n"];
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array{string, array<string>}
     */
    private function write(array ...$blocks): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        return [
            $written->source, array_map(
                static fn ($entry): string => $entry->code->value . ' ' . $entry->path,
                $written->diagnostics,
            ),
        ];
    }

    /**
     * @param array<string, mixed> ...$inlines
     *
     * @return array<string, mixed>
     */
    private function paragraph(array ...$inlines): array
    {
        return ['type' => 'paragraph', 'children' => $inlines];
    }

    /**
     * @return array<string, mixed>
     */
    private function strong(string $value): array
    {
        return ['type' => 'strong', 'children' => [$this->text($value)]];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
