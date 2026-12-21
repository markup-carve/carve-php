<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-161, C2-W-090 (carve-php#6918): item text `+` that would be an effective marker-line plus takes `\+`, also
 * where only the import's own write, which reads nothing back, decides the escapes.
 */
final class MarkerLinePlusEscape6918Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function imports(): array
    {
        return [
            'ticket reproduction' => [
                "<blockquote>\n<ul>\n<li>+</li>\n<li>+\nq</li>\n</ul>\n</blockquote>",
                "> - +\n> - \\+\n>   q\n",
            ],
            'ordered item in a quote' => ["<blockquote><ol><li>+\nq</li></ol></blockquote>", "> . \\+\n>   q\n"],
            'task item in a quote' => [
                "<blockquote><ul><li><input type=checkbox>+\nq</li></ul></blockquote>",
                "> - [ ] \\+\n>   q\n",
            ],
            'nested item before the next outer item' => [
                '<ul><li><ul><li>+</li></ul></li><li>q</li></ul>',
                "- - \\+\n- q\n",
            ],
            'item before a quoted block' => [
                '<blockquote><ul><li>+</li></ul><p>z</p></blockquote>',
                "> - \\+\n>\n> z\n",
            ],
            'attached line starts with punctuation' => [
                "<blockquote><ul><li>+\n# q</li></ul></blockquote>",
                "> - \\+\n>   \\# q\n",
            ],
            'attached hyphen run' => ["<blockquote><ul><li>+\n-- q</li></ul></blockquote>", "> - \\+\n>   -\\- q\n"],
            'attached ordered shape' => ["<blockquote><ul><li>+\nab. q</li></ul></blockquote>", "> - \\+\n>   ab\\. q\n"],
            // carve-php#6935: the attached line reads as text once the plus is escaped (C2-W-161), as carve-js writes it.
            'escape that exposes a tag' => [
                "<blockquote><ul><li>+\n{#a}q</li></ul></blockquote>",
                "> - \\+\n>   {#a}q\n",
            ],
            'escaped marker item before a plus item' => [
                "<blockquote><ul><li>- +</li><li>+\nq</li></ul></blockquote>",
                "> - \\- +\n> - \\+\n>   q\n",
            ],
            'attached lone pipe stays' => ["<blockquote><ul><li>+\n|q</li></ul></blockquote>", "> - \\+\n>   \\|q\n"],
            'escaped marker with glued attributes' => [
                "<blockquote><ul><li><p>-{#x} +\n# q</p></li></ul></blockquote>",
                "> - \\-{#x} +\n>   \\# q\n",
            ],
            'escaped ordered task marker with glued attributes' => [
                "<blockquote><ul><li><p>1.{#x} [ ] +\n- q</p></li></ul></blockquote>",
                "> - 1\\.{#x} [ ] +\n>   \\- q\n",
            ],
            'escaped marker with two glued attribute blocks' => [
                "<blockquote><ul><li><p>-{#x}{.c} +\n# q</p></li></ul></blockquote>",
                "> - \\-{#x}{.c} +\n>   \\# q\n",
            ],
            'escaped marker with a brace in a quoted attribute' => [
                "<blockquote><ul><li><p>-{a=\"}\"} +\n# q</p></li></ul></blockquote>",
                "> - \\-{a=\"}\"} +\n>   \\# q\n",
            ],
            'stray brace text behind an escaped marker stays' => [
                "<blockquote><ul><li><p>-{a} b} +\n# q</p></li></ul></blockquote>",
                "> - \\-{a} b} +\n>   # q\n",
            ],
            'escaped marker line before an attached line' => [
                "<blockquote><ul><li>foo\n- +\n+ x</li></ul></blockquote>",
                "> - foo\n>   \\- +\n>   \\+ x\n",
            ],
            'refused plus behind an indented quote' => [
                "<ol><li><blockquote><p>* +\n- x</p></blockquote></li></ol>",
                ". > \\* +\n  > \\- x\n",
            ],
            'top-level item stays bare' => ["<ul><li>+\nq</li></ul>", "- +\n  q\n"],
            'next item of the same list stays bare' => [
                '<blockquote><ul><li>+</li><li>q</li></ul></blockquote>',
                "> - +\n> - q\n",
            ],
        ];
    }

    #[DataProvider('imports')]
    public function testImportWritesNoEffectivePlus(string $html, string $expected): void
    {
        $result = HtmlImporter::import($html);
        self::assertSame($expected, $result->source);
        $back = json_decode(Carve::encodeTree(Carve::parse($result->source)), true, 512, JSON_THROW_ON_ERROR);
        $imported = json_decode(Carve::encodeTree($result->tree), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($back);
        self::assertIsArray($imported);
        self::assertTrue(TreeEquality::equal($imported, $back));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function writes(): array
    {
        return [
            'quoted item' => ["> - \\+\n>   q\n", "> - \\+\n>   q\n"],
            'code span below an escaped marker stays code' => ["> - \\- +\n>   `x`\n", "> - \\- +\n>   `x`\n"],
            'dash below an escaped marker stays a dash' => ["> - +\n\\- +\n-- q\n", "> - \\- +\n>   -- q\n"],
        ];
    }

    #[DataProvider('writes')]
    public function testWriteWithoutReadBackMatchesWriteWithReadBack(string $source, string $expected): void
    {
        $tree = WriterTree::of(Carve::parse($source, null, false));
        foreach ([true, false] as $readsSupplied) {
            $written = Writer::writeWithDiagnostics($tree, readsSupplied: $readsSupplied)->source;
            self::assertSame($expected, $written);
            self::assertTrue(TreeEquality::equal($tree, WriterTree::of(Carve::parse($written, null, false))));
        }
    }
}
