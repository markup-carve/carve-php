<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Supplied trees whose source or losses several engines got wrong. A row states the children of the document, the
 * source and every loss.
 */
final class SharedCases8736Test extends TestCase
{
    /**
     * @return array<string, array{array<int, array<string, mixed>>, string|null, array<int, string>}>
     */
    public static function lostBreaks(): array
    {
        $break = ['type' => 'soft_break', 'attrs' => ['classes' => ['x']], 'lang' => 'en'];

        return [
            'at the end of a paragraph' => [
                [self::node('paragraph', [self::text('w'), $break])],
                "w\n",
                ['structure-unspellable /children/0/children/1'],
            ],
            'at the start of a paragraph' => [
                [self::node('paragraph', [$break, self::text('w')])],
                null,
                ['structure-unspellable /children/0/children/0'],
            ],
        ];
    }

    /**
     * C2-W-124: the report of a break that does not read back covers its fields.
     *
     * @param array<int, array<string, mixed>> $children
     * @param string|null $source
     * @param array<int, string> $losses
     */
    #[DataProvider('lostBreaks')]
    public function testALostBreakIsReportedOnce(array $children, ?string $source, array $losses): void
    {
        $this->assertWritten($children, $source, $losses);
    }

    public function testEveryFieldOfAWrittenBreakIsReported(): void
    {
        $break = ['attrs' => ['classes' => ['x']], 'lang' => 'en', 'dir' => 'rtl'];
        foreach (['hard_break' => "q\\\nw\n", 'soft_break' => "q\nw\n"] as $type => $source) {
            $this->assertWritten(
                [self::node('paragraph', [self::text('q'), ['type' => $type, ...$break], self::text('w')])],
                $source,
                [
                    'field-unspellable /children/0/children/1/attrs',
                    'field-unspellable /children/0/children/1/lang',
                    'field-unspellable /children/0/children/1/dir',
                ],
            );
        }
    }

    /**
     * C2-W-088, C2-W-124: an empty text at the end or between breaks is the only loss. The nodes in front of it keep the
     * escapes that they take without it.
     */
    public function testALoneEmptyTextHidesNoOtherNode(): void
    {
        $span = self::node('span', [self::text('^{t="^["}^[a]')], ['attrs' => ['classes' => ['c']]]);
        $source = 'x[\\^\\{t\\=\\"\\^\\[\\"\\}\\^\\[a\\]]{.c}' . "\n";
        $this->assertWritten([self::node('paragraph', [self::text('x'), $span])], $source, []);
        $this->assertWritten(
            [self::node('paragraph', [self::text('x'), $span, self::text('')])],
            $source,
            ['structure-unspellable /children/0/children/2'],
        );
        $break = ['type' => 'soft_break'];
        $this->assertWritten(
            [self::node('paragraph', [self::text('a'), $break, self::text(''), $break, self::text('b')])],
            "a\n\nb\n",
            ['structure-unspellable /children/0/children/2', 'structure-unspellable /children/0/children/3'],
        );
    }

    /**
     * C2-W-088: a text of blanks that starts a line counts as absent, so what stands behind it keeps its escapes.
     */
    public function testALostBlankAtTheStartOfALineHidesNoOtherNode(): void
    {
        $break = ['type' => 'soft_break'];
        $span = self::node('span', [self::text('^{t="^["}^[a]')], ['attrs' => ['classes' => ['c']]]);
        $form = 'x[\\^\\{t\\=\\"\\^\\[\\"\\}\\^\\[a\\]]{.c}' . "\n";
        $description = self::node('definition_description', [self::node('paragraph', [self::text('a')])]);
        $term = static fn (array ...$inlines): array => self::node(
            'definition_list',
            [self::node('definition_term', array_values($inlines)), $description],
        );
        $blank = self::text(' ');
        $x = self::text('x');
        $first = ['field-unspellable /children/0/children/0/value'];
        $second = ['field-unspellable /children/0/children/2/value'];
        $this->assertWritten([self::node('heading', [$blank, $x, $span], ['level' => 1])], '=  ' . $form, $first);
        $this->assertWritten([self::node('heading', [$x, $break, $blank, $x, $span], ['level' => 1])], "= x\n   " . $form, $second);
        $this->assertWritten([self::node('paragraph', [$x, $break, $blank, $x, $span])], "x\n " . $form, $second);
        $this->assertWritten([$term($blank, $x, $span)], '::  ' . $form . ": a\n", [
            'field-unspellable /children/0/children/0/children/0/value',
        ]);
        $this->assertWritten([self::node('heading', [$blank, $break], ['level' => 1])], "\n", ['structure-unspellable /children/0']);
    }

    /**
     * C2-W-002, C2-W-117: a break that opens a paragraph is left out, with no blank line in its place.
     */
    public function testALostBreakLeavesNoBlankLineInFrontOfAParagraph(): void
    {
        $break = ['type' => 'soft_break'];
        $text = self::text('<===>');
        $lost = ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/1'];
        $this->assertWritten([self::node('paragraph', [$break, $break, $text])], "\\<\\=\\=\\=\\>\n", $lost);
        $this->assertWritten(
            [self::node('paragraph', [self::text('a')]), self::node('paragraph', [$break, self::text('b')])],
            "a\n\nb\n",
            ['structure-unspellable /children/1/children/0'],
        );
    }

    /**
     * C2-W-057, C2-W-117: the line ending takes the CR, so the heading around the small caps is lost as well.
     */
    public function testAHeadingOfACarriageReturnInSmallCapsIsReported(): void
    {
        $caps = self::node('small_caps', [self::text("\r")]);
        $this->assertWritten([self::node('heading', [$caps], ['level' => 2])], "== \r\n", [
            'structure-unspellable /children/0',
            'structure-unspellable /children/0/children/0',
            'field-unspellable /children/0/children/0/children/0/value',
        ]);
        $caps = self::node('small_caps', [self::text("a\r")]);
        $this->assertWritten([self::node('heading', [$caps], ['level' => 2])], "== a\r\n", [
            'structure-unspellable /children/0/children/0',
            'field-unspellable /children/0/children/0/children/0/value',
        ]);
    }

    /**
     * C2-W-022: a no-break space that ends a cell is written as the character, and one in front of more as an escape.
     */
    public function testANoBreakSpaceAtTheEndOfACellIsNoEscape(): void
    {
        $space = ['type' => 'non_breaking_space'];
        $table = static function (array ...$inlines): array {
            $cell = self::node('table_cell', [self::node('cell_paragraph', array_values($inlines))], ['header' => false]);
            $body = self::node('table_body', [self::node('table_row', [$cell])]);

            return self::node('table', [$body], ['columns' => [['type' => 'table_column']]]);
        };
        $this->assertWritten(
            [$table(self::text('x'), $space)],
            "| x\u{00A0} |\n",
            ['structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/1'],
        );
        $this->assertWritten([$table(self::text('x'), $space, self::text('y'))], "| x\\ y |\n", []);
    }

    /**
     * C2-W-117: a soft break in front of the content of a term costs the break and not the list.
     */
    public function testALostBreakAtTheStartOfATermKeepsTheList(): void
    {
        $break = ['type' => 'soft_break'];
        $at = 'structure-unspellable /children/0/children/0/children/';
        $list = static fn (array ...$inlines): array => self::node('definition_list', [
            self::node('definition_term', array_values($inlines)),
            self::node('definition_description', [self::node('paragraph', [self::text('c')])]),
        ]);
        $this->assertWritten([$list($break, self::text('b'))], ":: b\n: c\n", [$at . '0']);
        $this->assertWritten([$list($break, $break, self::text('b'))], ":: b\n: c\n", [$at . '0', $at . '1']);
        $this->assertWritten([$list(self::text('a'), $break, self::text('b'))], ":: a\n   b\n: c\n", []);
    }

    /**
     * C2-W-124: an include whose path no source holds reads back as a paragraph, so the node is the loss.
     */
    public function testAnIncludeWithoutAPathIsReportedAsANode(): void
    {
        $lost = ['structure-unspellable /children/0'];
        $this->assertWritten([['type' => 'include', 'path' => '']], "{{ \"\" }}\n", $lost);
        $this->assertWritten([['type' => 'include', 'path' => "a\nb"]], "{{ a\nb }}\n", $lost);
    }

    /**
     * C2-W-117, C2-W-124: raw HTML with a format that no marker spells is lost beside its attributes too.
     */
    public function testARawInlineThatReadsBackAsCodeIsReportedBesideItsAttributes(): void
    {
        $raw = ['type' => 'raw_inline', 'format' => '=1', 'value' => '<b>'];
        $lost = 'structure-unspellable /children/0/children/0';
        $this->assertWritten([self::node('paragraph', [$raw])], "`<b>`{==1}\n", [$lost]);
        $raw['attrs'] = ['classes' => ['c']];
        $this->assertWritten(
            [self::node('paragraph', [$raw])],
            "`<b>`{==1}\n",
            [$lost, 'field-unspellable /children/0/children/0/attrs'],
        );
        $raw['format'] = 'html';
        $this->assertWritten(
            [self::node('paragraph', [$raw])],
            "`<b>`{=html}\n",
            ['field-unspellable /children/0/children/0/attrs'],
        );
    }

    /**
     * C2-I-025, C2-I-047, C2-W-069: the comment ends at the first closer, and no bare mark opens in front of the blank
     * that its source leaves behind it.
     */
    public function testAPairAroundACommentWithACloserTakesItsBracedForm(): void
    {
        foreach (['emphasis' => '/', 'strong' => '*'] as $type => $mark) {
            $pair = self::node($type, [['type' => 'comment', 'form' => 'braced', 'value' => '%}']]);
            $this->assertWritten(
                [self::node('paragraph', [$pair])],
                '{' . $mark . '{% %} %}' . $mark . "}\n",
                ['field-unspellable /children/0/children/0/children/0/value'],
            );
            $plain = self::node($type, [['type' => 'comment', 'form' => 'braced', 'value' => 'c'], self::text('x')]);
            $this->assertWritten([self::node('paragraph', [$plain])], $mark . '{% c %}x' . $mark . "\n", []);
        }
    }

    /**
     * @param string $type
     * @param array<int, array<string, mixed>> $children
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function node(string $type, array $children, array $fields = []): array
    {
        return ['type' => $type, ...$fields, 'children' => $children];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<int, array<string, mixed>> $children
     * @param string|null $source
     * @param array<int, string> $losses
     */
    private function assertWritten(array $children, ?string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $children]));
        $result = Carve::writeWithDiagnostics($tree);
        if ($source !== null) {
            $this->assertSame($source, $result->source);
        }
        $this->assertSame($losses, array_map(
            static fn ($loss): string => $loss->code->value . ' ' . $loss->path,
            $result->diagnostics,
        ));
    }
}
