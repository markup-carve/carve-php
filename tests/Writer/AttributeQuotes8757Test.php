<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\Compare;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (markup-carve/carve#8757): a smart quote behind an open quoted attribute shape is kept in every inline slot.
 */
final class AttributeQuotes8757Test extends TestCase
{
    /**
     * @var string
     */
    private const TAIL = '^[%%[^][]';

    /**
     * @return iterable<string, array{string}>
     */
    public static function slots(): iterable
    {
        $slots = [
            'paragraph' => 'a %s b',
            'cell' => '| %s | b |',
            'header cell' => "|= %s |= b |\n| a | b |",
            'heading' => '= %s',
            'table caption' => "| a | b |\n^ %s",
            'quote caption' => "> a\n^ %s",
            'list item' => '- %s',
            'link label' => '[%s](u)',
            'title' => "::: note [%s]\nx\n:::",
            'term' => ":: %s\n: d",
            'description' => ":: t\n: %s",
            'footnote' => "a[^n]\n\n[^n]: %s",
            'inline note' => 'x^[%s]',
            'block quote' => '> %s',
            'line block' => "\"\"\"\n%s\nb\n\"\"\"",
            'emphasis' => '*%s*',
        ];
        foreach ($slots as $name => $slot) {
            yield "{$name}, double" => [sprintf($slot, '{k=\\"{"}' . self::TAIL)];
            yield "{$name}, single" => [sprintf($slot, "{k=\\'{'}" . self::TAIL)];
        }

        // The double quote of the title ends its marker, so only the single one stands there.
        yield 'quoted title' => ["::: note \"{k=\\'{'}" . self::TAIL . "\"\nx\n:::"];
    }

    #[DataProvider('slots')]
    public function testKeepsTheQuoteInTheSlot(string $source): void
    {
        self::written($source . "\n");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shapes(): iterable
    {
        yield 'text before the brace' => ['{k=\\"a{"}'];
        yield 'braces in the value' => ['{k=\\"{.k}{"}'];
        yield 'smart punctuation in the value' => ['{k=\\"{...}{"}'];
        yield 'a class before the key' => ['{.c k=\\"{"}'];
        yield 'two attributes' => ['{a=\\"b\\" k=\\"{"}'];
        yield 'two shapes' => ['{k=\\"{"} {k=\\\'{\'}'];
        yield 'crossing shapes' => ['{k=\\"{\'} {k=\\\'{"}'];
    }

    #[DataProvider('shapes')]
    public function testKeepsTheQuoteOfTheShape(string $shape): void
    {
        self::written($shape . self::TAIL . "\n");
        self::written('| ' . $shape . self::TAIL . " | b |\n");
    }

    public function testLeavesTheBraceBare(): void
    {
        self::assertSame("a {k=\\\"{\"}^[%%[^][] b\n", self::written("a {k=\\\"{\"}^[%%[^][] b\n"));
    }

    public function testTheLintOfTheGroupStillRuns(): void
    {
        $source = "| \\<name> | {k=\\\"{\"}^[%%[^][] |\n";

        self::assertSame($source, self::written($source));
    }

    /**
     * The tree write lints the sibling too, and a second format keeps those escapes.
     */
    public function testKeepsTheLintEscapeOfASiblingBlock(): void
    {
        $source = "- \\{.k} b\n- \\{k=\\\"{\"}^[%%[^][]\n";

        self::assertSame($source, self::written($source));
    }

    /**
     * A tree and its written source take the same repair, so the plain fallback does not escape the rest of the text.
     */
    public function testComesBeforeThePlainFallback(): void
    {
        $source = "[[]{k=\\\"{\"} *a]{.k}\n";

        self::assertSame($source, self::written($source));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function losses(): iterable
    {
        yield 'attributes, and the group reads back' => ['attrs', true, false];
        yield 'attributes, and the group does not read back' => ['attrs', false, true];
        yield 'text' => ['value', true, true];
    }

    /**
     * A lost attribute can hide the lost quote it belongs to, so only a parse that equals the group skips the step.
     */
    #[DataProvider('losses')]
    public function testALossOfAttributesAloneSkipsTheStep(string $field, bool $readsBack, bool $isRepaired): void
    {
        $source = "a {k=\\\"{\"}^[%%[^][] b\n";
        $document = ReadonlyTree::written(self::encoded(Carve::parse($source, null, false)));
        $w = self::state();
        $w->passes()->repairGroup($document, $document->children(), true);
        $w->escapes = [];
        $w->quotesTried = false;
        [$w->lossLog, $w->lost] = [[], []];
        $w->parsed = Compare::parseChunk($w, $readsBack ? $source : "a\n");
        $w->lose($document->children()[0], $field);
        $w->passes()->restoreLostQuotes($document->children(), true);

        self::assertSame($isRepaired, $w->lossLog === []);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quotesWithAttributes(): iterable
    {
        yield 'heading' => ['= {k=\\"{"}^[%%[^][]' . "\n", '/children/0/children/1/attrs'];
        yield 'paragraph' => ['a {k=\\"{"}^[%%[^][] b' . "\n", '/children/0/children/1/attrs'];
        yield 'paragraph without a note' => ['a {k=\\"{"} b' . "\n", '/children/0/children/1/attrs'];
        yield 'caption' => ["| a |\n^ " . '{k=\\"{"}^[%%[^][]' . "\n", '/children/0/caption/children/0/children/1/attrs'];
    }

    #[DataProvider('quotesWithAttributes')]
    public function testKeepsAQuoteWhoseOwnAttributesAreLost(string $source, string $path): void
    {
        $tree = self::encoded(Carve::parse($source));
        $attributed = self::withQuoteAttributes($tree);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($attributed, JSON_THROW_ON_ERROR)));

        self::assertSame($source, $written->source);
        self::assertSame(
            [['field-unspellable', $path]],
            array_map(static fn (Diagnostic $lost): array => [$lost->code->value, $lost->path], $written->diagnostics),
        );
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function withQuoteAttributes(array $node): array
    {
        if (($node['type'] ?? null) === 'smart_punctuation') {
            return [...$node, 'attrs' => ['keyValues' => [['x', 'y']]]];
        }

        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::withQuoteAttributes($value) : $value, $node);
    }

    /**
     * C2-W-146: a quote with no spelling is reported, and the plain fallback of the other block does not drop the lint
     * escape of the note.
     */
    public function testAReportedLossKeepsTheLintEscapeOfAnotherBlock(): void
    {
        $tree = self::encoded(Carve::parse("- {.c k=\\\"{.k}{\"} \\^[%%[^][]\n\n[\"\"]{#i}^[\\<b>\\][]\\\"x y]\n"));
        $quote = &$tree['children'][1]['children'][0]['children'][0];
        self::assertSame('smart_punctuation', $quote['type']);
        $quote = ['type' => 'smart_punctuation', 'kind' => 'right_double_quote', 'source' => '"', 'glyph' => "\u{201D}"];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        self::assertSame('/children/1/children/0/children/0/kind', $written->diagnostics[0]->path);
        self::assertStringContainsString('^[\\<b>', $written->source);
        self::assertSame($written->source, Carve::format($written->source));
    }

    /**
     * The lossy write takes the repair its read-back gets, so the next format changes nothing.
     */
    public function testAReportedLossInTheSameBlockTakesTheRepairOfItsReadBack(): void
    {
        $source = "=== \\[]{.c k=\\'{.k}{'}^[%%[^][]\"\n";
        $tree = self::encoded(Carve::parse($source));
        $quote = &$tree['children'][0]['children'][4];
        self::assertSame('right_double_quote', $quote['kind']);
        $quote = ['type' => 'smart_punctuation', 'kind' => 'left_double_quote', 'source' => '"', 'glyph' => "\u{201C}"];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        self::assertSame(['/children/0/children/4/kind'], array_column($written->diagnostics, 'path'));
        self::assertSame($source, $written->source);
        self::assertSame($source, Carve::format($source));
    }

    /**
     * C2-W-133: where the budget ends in the lint, the spelling that read back stays and nothing is refused.
     */
    public function testABudgetSpentInTheLintKeepsTheRestoredQuote(): void
    {
        $shape = "{k=\\\"{\"}^[%%[^][]\n";
        // Each round of the lint frees one more pair, so these cost more than the room kept for the retry.
        $source = str_repeat('\\_a \\=a ', 40) . 'b_ b= ' . $shape;
        $document = ReadonlyTree::written(self::encoded(Carve::parse($source, null, false)));
        $checked = [];
        foreach ([34, 36, 50] as $sizes) {
            $w = self::state();
            $w->shared->limit = $sizes * strlen($source);
            $w->passes()->writeGroup($document, $document->children(), true);

            self::assertFalse($w->refused());
            self::assertSame([], $w->lost);
            self::assertStringEndsWith($shape, implode("\n", $w->lines) . "\n");
            $checked[$sizes] = $w->lintChecked;
        }

        self::assertSame([34 => false, 36 => false, 50 => true], $checked);
    }

    /**
     * C2-W-133: the plain fallback spells this table within the limit, so a retry in front of it may not spend that.
     */
    public function testAFailedRetryLeavesTheBudgetOfThePlainFallback(): void
    {
        $document = ReadonlyTree::written(self::encoded(Carve::parse("| {k=\\\"{\"} | <\\---- |\n", null, false)));
        $w = self::state();
        $w->shared->limit = 112;
        $w->passes()->writeGroup($document, $document->children(), true);

        self::assertFalse($w->refused());
        self::assertSame([], $w->lost);
        self::assertSame(['| \\{k\\=\\"\\{"\\} | \\<\\---- |'], $w->lines);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesWithoutARepair(): iterable
    {
        yield 'an attribute' => ['[x]{k="a b"}'];
        yield 'a code span' => ['`{k="a"}`'];
        yield 'a shape in a block without a loss' => ['a {k=\\"{"}^[%%[^][] b'];
    }

    /**
     * A quoted value that no repair concerns asks for no pass of the groups, whatever else is lost.
     */
    #[DataProvider('valuesWithoutARepair')]
    public function testAReportedLossPassesNoGroupForAnotherQuotedValue(string $block): void
    {
        $tree = self::encoded(Carve::parse("\"a\" b\n\n{$block}\n\n" . self::codeParagraphs(20)));
        $tree['children'][0]['children'][0] = self::quote('right_double_quote', "\u{201D}");
        $session = new WriteSession();
        $written = $session->writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        self::assertSame(['/children/0/children/0/kind'], array_column($written->diagnostics, 'path'));
        self::assertSame(0, $session->groupPassesRun);
    }

    /**
     * The lint of a lossy shape passes its own group, so further paragraphs add only the passes of the write itself.
     */
    public function testTheLintOfALossyShapePassesOnlyItsGroup(): void
    {
        $passes = [];
        foreach ([10, 20] as $count) {
            $tree = self::encoded(Carve::parse("=== \\[]{.c k=\\'{.k}{'}^[%%[^][]\"\n\n" . self::codeParagraphs($count)));
            $tree['children'][0]['children'][4] = self::quote('left_double_quote', "\u{201C}");
            $session = new WriteSession();
            $written = $session->writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

            self::assertStringStartsWith("=== \\[]{.c k=\\'{.k}{'}^[%%[^][]\"\n", $written->source);
            $passes[] = $session->groupPassesRun;
        }

        self::assertSame(20, $passes[1] - $passes[0]);
    }

    private static function codeParagraphs(int $count): string
    {
        return implode('', array_map(static fn (int $at): string => "a{$at} `{x}` b\n\n", range(1, $count)));
    }

    /**
     * @return array<string, string>
     */
    private static function quote(string $kind, string $glyph): array
    {
        return ['type' => 'smart_punctuation', 'kind' => $kind, 'source' => '"', 'glyph' => $glyph];
    }

    private static function state(): WriterState
    {
        $w = new WriterState(new TreeSpell());
        $w->groupWriter = new TreeGroupWriter();

        return $w;
    }

    private static function written(string $source): string
    {
        $tree = Carve::parse($source);
        $written = Carve::writeWithDiagnostics($tree);
        self::assertSame([], $written->diagnostics);
        self::assertTrue(TreeEquality::equal(self::encoded($tree), self::encoded(Carve::parse($written->source))));
        self::assertSame(Carve::render($source), Carve::render($written->source));
        self::assertSame($written->source, Carve::format($written->source));

        return $written->source;
    }

    /**
     * @return array<string, mixed>
     */
    private static function encoded(Document $tree): array
    {
        return json_decode(Carve::encodeTree($tree), true, 4096, JSON_THROW_ON_ERROR);
    }
}
