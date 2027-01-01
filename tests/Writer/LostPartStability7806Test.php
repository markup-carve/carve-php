<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-003, C2-W-117, C2-W-166: beside a loss a text keeps its escapes, in the form that a second write leaves as it is.
 */
final class LostPartStability7806Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('stable')]
    public function testASecondWriteChangesNothing(array $blocks, string $source, array $losses): void
    {
        $this->testWritesTheText($blocks, $source, $losses);
        $this->assertSame($source, Carve::format($source));
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('texts')]
    public function testWritesTheText(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function stable(): iterable
    {
        $break = ['type' => 'soft_break'];
        $quote = ['type' => 'code', 'value' => '"'];
        $span = static fn (array $child, string $value): array => self::node(
            'paragraph',
            ['attrs' => ['keyValues' => [['k', $value]]]] + self::node('span', $child),
        );

        yield 'text in a superscript below joined code' => [
            [self::node('paragraph', $quote, $quote), $span(self::node('superscript', self::text(']{k=1}')), 'ab')],
            "`\"\"`\n\n[{^\\]\\{k=1}^}]{k=ab}\n",
            ['structure-unspellable /children/0/children/1'],
        ];

        yield 'line below a lost break' => [
            [self::node('line_block', self::node('line', $break), self::node('line', self::text('[^[a]')))],
            "::: |\n\n\\[^\\[a]\n:::\n",
            ['structure-unspellable /children/0/children/0/children/0'],
        ];

        yield 'span below a line block with a lost break' => [
            [self::node('line_block', self::node('line', $break)), $span(self::text('^[a]'), 'v')],
            "::: |\n\n:::\n\n[\\^[a]]{k=v}\n",
            ['structure-unspellable /children/0/children/0/children/0'],
        ];
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function texts(): iterable
    {
        $cell = ['header' => false] + self::node('table_cell', self::node('cell_paragraph', self::text('a')));
        $caption = self::node('paragraph', self::text("b\r"), ['type' => 'soft_break'], self::text('%% x'));
        $table = ['columns' => [['type' => 'table_column']], 'caption' => self::node('caption', $caption)]
            + self::node('table', self::node('table_body', self::node('table_row', $cell)));

        yield 'comment text in a caption in a section' => [
            [self::node('section', $table)],
            "| a |\n^ b\r\n  \\%% x\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/0/children/0/caption/children/0/children/0/value'],
        ];

        yield 'comment text in a caption in two sections' => [
            [self::node('section', self::node('section', $table)), self::node('paragraph', self::text('z'))],
            "| a |\n^ b\r\n  \\%% x\n\nz\n",
            [
                'structure-unspellable /children/0',
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/0/children/0/children/0/caption/children/0/children/0/value',
            ],
        ];

        $comment = static fn (string $value, string $form = 'line'): array => ['type' => 'comment', 'form' => $form, 'value' => $value];

        yield 'second comment opener in front of a lost line comment' => [
            [self::node('paragraph', self::node('insert', self::text('{% {%'), $comment('k %} S')))],
            "{+\\{% \\{% %% k %} S+}\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/0',
                'field-unspellable /children/0/children/0/children/1/value',
            ],
        ];

        $image = ['type' => 'image', 'src' => 'u', 'alt' => 'x'];

        yield 'caption mark behind a lost blank below an image' => [
            [['attrs' => ['id' => 'a']] + self::node('paragraph', $image, ['type' => 'soft_break'], self::text(' ^ c'))],
            "{#a}\n![x](u)\n \\^ c\n",
            ['field-unspellable /children/0/children/2/value'],
        ];

        yield 'comments of the tree beside a loss' => [
            [self::node('paragraph', self::text("\r"), ['type' => 'soft_break'], self::text('a {% y'), $comment('b', 'braced'))],
            "\r\na \\{% y{% b %}\n",
            ['field-unspellable /children/0/children/0/value'],
        ];
    }

    /**
     * @return array{type: string, children: array<array<string, mixed>>}
     */
    private static function node(string $type, array ...$children): array
    {
        return ['type' => $type, 'children' => $children];
    }

    /**
     * @return array{type: string, value: string}
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
