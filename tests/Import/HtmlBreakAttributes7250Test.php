<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7250 ruling: C2-A-027 and C2-M-052 keep the attributes of a `<br>` on its hard break, and the writer reports
 * them as unspellable (C2-I-036, C2-W-117). A `<br>` the import removes reports what it dropped (C2-M-082).
 */
final class HtmlBreakAttributes7250Test extends TestCase
{
    public function testKeepsTheAttributesOfABreakAndReportsThemOnceAtItsAttrs(): void
    {
        $result = Carve::importDocument('<p>a<br aria-label="KEPT">b</p>');
        self::assertSame(Corpus::sorted([
            [
                'type' => 'paragraph',
                'children' => [
                    ['type' => 'text', 'value' => 'a'],
                    ['type' => 'hard_break', 'attrs' => ['keyValues' => [['aria-label', 'KEPT']]]],
                    ['type' => 'text', 'value' => 'b'],
                ],
            ],
        ]), Corpus::sorted(self::children($result)));
        self::assertSame("a\\\nb\n", $result->source);
        self::assertSame([['field-unspellable', 'warning', 'render-loss', '/children/0/children/1/attrs']], array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->severity->value, $d->channel->value, (string)$d->path],
            $result->diagnostics,
        ));
    }

    public function testMapsIdClassAndKeysOfABreakOntoOneAttrs(): void
    {
        $result = Carve::importDocument('<p>a<br aria-label="K" title="t" id="i" class="c" data-x="x">b</p>');
        // The field order of `attrs` is not part of the tree.
        self::assertEquals(
            ['id' => 'i', 'classes' => ['c'], 'keyValues' => [['aria-label', 'K'], ['title', 't'], ['data-x', 'x']]],
            self::children($result)[0]['children'][1]['attrs'],
        );
        self::assertSame("a\\\nb\n", $result->source);
        self::assertSame([['field-unspellable', '/children/0/children/1/attrs']], self::entries($result));
    }

    public function testDropsAnEventHandlerAndKeepsTheHarmlessAttributeBesideIt(): void
    {
        $result = Carve::importDocument('<p>a<br title="one" onclick="x()">b<br title="two">c</p>');
        self::assertSame("a\\\nb\\\nc\n", $result->source);
        self::assertSame([
            ['import-attribute-dropped', 'Attribute onclick dropped: an event handler'],
            ['field-unspellable', '/children/0/children/1/attrs'],
            ['field-unspellable', '/children/0/children/3/attrs'],
        ], self::entries($result));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function containers(): array
    {
        return [
            'heading' => ['<h2>a<br title="x">b</h2>', "== a\\\n   b\n", '/children/0/children/1/attrs'],
            'block quote' => [
                '<blockquote><p>a<br title="x">b</p></blockquote>',
                "> a\\\n> b\n",
                '/children/0/children/0/children/1/attrs',
            ],
            'list item' => ['<ul><li>a<br title="x">b</li></ul>', "- a\\\n  b\n", '/children/0/children/0/children/0/children/1/attrs'],
        ];
    }

    #[DataProvider('containers')]
    public function testLeavesTheBreakAttributeOutWithin(string $html, string $source, string $path): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($source, $result->source);
        self::assertSame(
            [['field-unspellable', $path]],
            array_values(array_filter(self::entries($result), static fn (array $e): bool => $e[0] !== 'import-whitespace-normalized')),
        );
    }

    public function testKeepsTheAttributesOfACellBreakAndReportsThemAtTheWrite(): void
    {
        $result = Carve::importDocument('<table><tr><td>a<br title="x">b<em>c<br class="z">d</em></td></tr></table>');
        $cell = str_repeat('/children/0', 5) . '/children';
        self::assertSame("| a\\ |\n+ b{/c/}\\ |\n+ /d/ |\n", $result->source);
        self::assertSame([
            ['field-unspellable', $cell . '/1/attrs'],
            ['structure-unspellable', $cell . '/3'],
            ['field-unspellable', $cell . '/3/children/1/attrs'],
        ], self::entries($result));
    }

    public function testReportsTheAttributesOfABreakDroppedAtTheStartOfACell(): void
    {
        $result = Carve::importDocument('<table><tr><td><br title="x">b</td></tr></table>');
        self::assertSame("| b |\n", $result->source);
        self::assertSame([
            ['import-whitespace-normalized', 'HTML table cell line break read as a space'],
            ['import-attribute-dropped', 'Attribute title of br dropped'],
        ], self::messages($result));
    }

    public function testALineBlockKeepsTheAttributesOfAKeptBreakAndReportsThoseOfALineSeparator(): void
    {
        $result = Carve::importDocument('<div class="line-block" data-carve-line-block=""><p>a<br title="x">b<br id="y"></p></div>');
        self::assertSame("::: |\na\nb\\\n:::\n", $result->source);
        self::assertSame(['id' => 'y'], self::children($result)[0]['children'][1]['children'][1]['attrs']);
        self::assertSame([
            ['import-attribute-dropped', 'Attribute title of br dropped'],
            ['field-unspellable', '/children/0/children/1/children/1/attrs'],
        ], self::entries($result));
    }

    public function testReportsTheAttributesOfABreakRemovedAtTheEndOfABlock(): void
    {
        $result = Carve::importDocument('<p>a<br aria-label="K" class="c"></p>');
        self::assertSame("a\n", $result->source);
        self::assertSame([
            ['import-whitespace-normalized', 'Whitespace at the edge of a block removed'],
            ['import-attribute-dropped', 'Attribute class of br dropped'],
            ['import-attribute-dropped', 'Attribute aria-label of br dropped'],
        ], self::messages($result));
    }

    public function testReportsNoCellBreakInsideCodeAsDropped(): void
    {
        $result = Carve::importDocument('<table><tr><td>a<br title="x"><code>c<br title="y">d</code>b</td></tr></table>');
        self::assertNotContains('import-attribute-dropped', array_column(self::messages($result), 0));
        self::assertContains(['field-unspellable', str_repeat('/children/0', 5) . '/children/1/attrs'], self::entries($result));
    }

    public function testReportsATrimmedBreakAtItsBrAlsoWithWhitespaceBehindIt(): void
    {
        $result = Carve::importDocument('<p>a<br title="x"> </p>');
        self::assertSame("a\n", $result->source);
        $dropped = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->code->value === 'import-attribute-dropped',
        ));
        self::assertSame([['Attribute title of br dropped', 'br', 4]], array_map(
            static fn (Diagnostic $d): array => [$d->message, $d->foreignType, $d->range?->startOffset],
            $dropped,
        ));
    }

    public function testABreakWithLangAndDirReportsBothFields(): void
    {
        self::assertSame(
            [['field-unspellable', '/children/0/children/1/lang'], ['field-unspellable', '/children/0/children/1/dir']],
            self::entries(Carve::importDocument('<p>a<br lang="de" dir="rtl">b</p>')),
        );
    }

    /**
     * @return array<array<string, mixed>>
     */
    private static function children(ImportResult $result): array
    {
        $document = ImportTree::array($result);
        self::assertIsArray($document);

        return $document['children'];
    }

    /**
     * @return array<array{string, string}>
     */
    private static function entries(ImportResult $result): array
    {
        return array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->path === null ? $d->message : (string)$d->path],
            $result->diagnostics,
        );
    }

    /**
     * @return array<array{string, string}>
     */
    private static function messages(ImportResult $result): array
    {
        return array_map(static fn (Diagnostic $d): array => [$d->code->value, $d->message], $result->diagnostics);
    }
}
