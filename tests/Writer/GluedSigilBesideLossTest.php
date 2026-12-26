<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A write with a loss keeps the backslash of a sigil glued to a node (C2-W-090): `$` before a code span or math, `!`
 * and `^` before a bracket. The outputs are carve-js main's.
 */
final class GluedSigilBesideLossTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function sigils(): array
    {
        return [
            'dollar before code' => ['$', '`c`', 'X\\$`c`'],
            'dollar before math' => ['$', '$`x`', 'X\\$$`x`'],
            'dollar before display math' => ['$', '$$`x`', 'X$$$`x`'],
            'dollar before link' => ['$', '[l](/u)', 'X$[l](/u)'],
            'bang before code' => ['!', '`c`', 'X\\!`c`'],
            'bang before link' => ['!', '[l](/u)', 'X\\![l](/u)'],
            'bang before footnote' => ['!', '[^n]', 'X\\![^n]'],
            'bang before span' => ['!', '[s]{.k}', 'X![s]{.k}'],
            'caret before code' => ['^', '`c`', 'X^`c`'],
            'caret before link' => ['^', '[l](/u)', 'X\\^[l](/u)'],
            'caret before span' => ['^', '[s]{.k}', 'X\\^[s]{.k}'],
            'caret before reference' => ['^', '[r][k]', 'X\\^[r][k]'],
        ];
    }

    #[DataProvider('sigils')]
    public function testKeepsTheEscapeOfTheLosslessWrite(string $sigil, string $node, string $spelled): void
    {
        $tail = str_contains($node, '[^n]') ? "\n\n[^n]: b" : (str_contains($node, '[r][k]') ? "\n\n[k]: /u" : '');
        $tree = self::withLoss('X' . $node . ' `q` `<b>`{=html}' . $tail, 'X' . $sigil);

        $result = Carve::writeWithDiagnostics(WriterTree::document($tree));

        $this->assertSame(['structure-unspellable'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
        $this->assertSame($spelled . ' `q``<b>`\{=html}', explode("\n", $result->source)[0]);
    }

    /**
     * The tree of `$source` with its first text replaced, and with the space between its last code span and raw span
     * dropped: a code span glued to a raw span cannot be spelled, so the write keeps a loss.
     *
     * @return array<string, mixed>
     */
    private static function withLoss(string $source, string $lead): array
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
        if (!is_array($tree) || !is_array($tree['children'] ?? null) || !is_array($tree['children'][0] ?? null)) {
            self::fail('no first block');
        }
        $children = $tree['children'];
        $paragraph = $children[0];
        $inlines = $paragraph['children'] ?? null;
        if (!is_array($inlines)) {
            self::fail('no inline content');
        }
        $inlines[0] = ['type' => 'text', 'value' => $lead];
        array_splice($inlines, count($inlines) - 2, 1);
        $paragraph['children'] = $inlines;
        $children[0] = $paragraph;

        return ['type' => 'document', 'children' => $children];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function imports(): array
    {
        return [
            'same paragraph' => ["\\$`c` and `d`<b>\n", "\\$`c` and `d`{%%}`<b>`{=html}\n"],
            'other paragraph' => ["\\$`c`\n\n`d`<b>\n", "\\$`c`\n\n`d`{%%}`<b>`{=html}\n"],
            'glued to the loss' => ["\\$`c`<b>\n", "\\$`c`{%%}`<b>`{=html}\n"],
            'image sigil' => ["\\![l](/u) `c`<b>\n", "\\![l](/u) `c`{%%}`<b>`{=html}\n"],
            'caret' => ["a^[l](/u) `c`<b>\n", "a\\^[l](/u) `c`{%%}`<b>`{=html}\n"],
        ];
    }

    #[DataProvider('imports')]
    public function testGfmImportKeepsTheEscape(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        $this->assertSame($expected, $result->source);
        // carve#8604: the import parts the code span from the tag, so nothing is lost.
        $this->assertNotContains('structure-unspellable', array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }

    public function testMathImportWritesTheDollarsOfCarveJs(): void
    {
        $input = "\$\$x\$\$<b><b>\$5\$`x`\$1\$\$x\$\$y z\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'math' => true]));

        $this->assertSame("\$\$`x`{%%}`<b>`{=html}`<b>`{=html}\\\$5\\\$`x`\\\$1\\\$\$`x`\\\$y z\n", $result->source);
    }
}
