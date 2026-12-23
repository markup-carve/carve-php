<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-023, C2-X-049, C2-W-006: the inline source of an extension is written as recorded where it reads back in the
 * output, and otherwise the fallback is written and the extension reported.
 */
final class LostExtensionSource7670Test extends TestCase
{
    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function cases(): array
    {
        $wiki = self::wiki('a');
        $lost = ['structure-unspellable /children/0/children/1'];

        return [
            'behind a letter' => [self::text('A') . ",$wiki," . self::text('B'), "AdifferentB\n", $lost],
            'behind a digit' => [self::text('1') . ",$wiki", "1different\n", $lost],
            'behind a space' => [self::text('A ') . ",$wiki", "A :wiki[a]\n", []],
            'behind an escaped backslash' => [self::text('\\\\') . ",$wiki", "\\\\:wiki[a]\n", []],
            'behind a colon' => [self::text('A:') . ",$wiki", "A\\::wiki[a]\n", []],
            'beside a surviving one' => [
                self::text('A') . ",$wiki," . self::text(' ') . ",$wiki," . self::text('B') . ",$wiki",
                "Adifferent :wiki[a]Bdifferent\n",
                [...$lost, 'structure-unspellable /children/0/children/5'],
            ],
            'behind a written fallback' => [
                self::text('A') . ",$wiki,$wiki",
                "Adifferentdifferent\n",
                [...$lost, 'structure-unspellable /children/0/children/2'],
            ],
            'behind a symbol' => [
                '{"type":"symbol","name":"ok"},' . $wiki,
                ":ok:different\n",
                $lost,
            ],
            'fallback that joins the text around it' => [
                self::text('`x') . ',' . self::wiki('a', '`'),
                "\\`x\\`\n",
                $lost,
            ],
            'beside another lost node' => [
                self::text('A') . ',{"type":"mention","kind":"user","target":"ann"},' . $wiki,
                "A@anndifferent\n",
                [...$lost, 'structure-unspellable /children/0/children/2'],
            ],
            'field of the written fallback' => [
                self::text('A') . ',' . str_replace('"different"', '"different","lang":"de"', $wiki) . ',' . self::text('B'),
                "AdifferentB\n",
                [...$lost, 'field-unspellable /children/0/children/1/fallback/0/lang'],
            ],
            'behind a fallback that ends in a comment' => [
                self::text('A') . ',' . str_replace(
                    self::text('different'),
                    self::text('D') . ',{"type":"comment","form":"braced","value":"x"}',
                    $wiki,
                ) . ',' . $wiki,
                "AD{% x %}different\n",
                [...$lost, 'structure-unspellable /children/0/children/2'],
            ],
            'order of the losses in a fallback' => [
                self::text('A') . ',' . str_replace(
                    self::text('different'),
                    '{"type":"strong","children":[]},{"type":"text","value":"d","lang":"de"}',
                    $wiki,
                ),
                "Ad\n",
                [
                    ...$lost,
                    'structure-unspellable /children/0/children/1/fallback/0',
                    'field-unspellable /children/0/children/1/fallback/1/lang',
                ],
            ],
            'behind a symbol and an empty fallback' => [
                '{"type":"symbol","name":"ok"},' . str_replace(self::text('different'), '', self::wiki('a]')) . ',' . $wiki,
                ":ok:different\n",
                [...$lost, 'structure-unspellable /children/0/children/2'],
            ],
            'behind an empty strong' => [
                self::text('A') . ',{"type":"strong","children":[]},' . $wiki,
                "Adifferent\n",
                [...$lost, 'structure-unspellable /children/0/children/2'],
            ],
            'field of a fallback that is not written' => [
                '{"type":"span","children":[' . self::text('A') . ']},' . str_replace(
                    self::text('different'),
                    '{"type":"strong","dir":"rtl","children":[' . self::text('b') . ']}',
                    $wiki,
                ),
                "[A]{}:wiki[a]\n",
                [],
            ],
            'neighbors with attributes' => [
                self::text('A') . str_repeat(',' . str_replace('"source":', '"attrs":{"classes":["x"]},"source":', $wiki), 3),
                "Adifferentdifferentdifferent\n",
                [...$lost, 'structure-unspellable /children/0/children/2', 'structure-unspellable /children/0/children/3'],
            ],
            'attributes of the lost extension' => [
                self::text('A') . ',' . str_replace('"source":', '"attrs":{"classes":["x"]},"source":', $wiki),
                "Adifferent\n",
                $lost,
            ],
            'in a strong with a strong in the body' => [
                '{"type":"strong","children":[' . self::wiki('*b*') . ']}',
                "*:wiki[*b*]*\n",
                [],
            ],
            'body that is not canonical' => [
                self::text('A ') . ',' . self::wiki('a]b'),
                "A different\n",
                $lost,
            ],
        ];
    }

    /**
     * @param string $inlines
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('cases')]
    public function testReportsTheExtensionThatReadsBackAsText(string $inlines, string $source, array $losses): void
    {
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"paragraph","children":[' . $inlines . ']}]}',
        );

        self::assertWrites($source, $losses, Carve::writeWithDiagnostics($tree));
        self::assertWrites($source, $losses, Carve::writeWithDiagnostics($tree, layout: new Layout([])));
    }

    /**
     * C2-W-158: the losses of a title stand in document order too.
     */
    public function testOrdersTheLossesOfAFallbackInATitle(): void
    {
        $wiki = str_replace(
            self::text('different'),
            '{"type":"strong","children":[]},{"type":"text","value":"d","lang":"de"}',
            self::wiki('a'),
        );
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"div","title":[' . self::text('A') . ',' . $wiki . '],"children":[{"type":"paragraph","children":['
            . self::text('b') . ']}]}]}',
        );

        self::assertWrites("::: \"Ad\"\nb\n:::\n", [
            'structure-unspellable /children/0/title/1',
            'structure-unspellable /children/0/title/1/fallback/0',
            'field-unspellable /children/0/title/1/fallback/1/lang',
        ], Carve::writeWithDiagnostics($tree));
    }

    /**
     * The fallback of an extension that keeps its source gives no loss after any number of replaced ones.
     */
    public function testReportsNoFieldOfAnUnwrittenFallbackBehindAChain(): void
    {
        $replaced = str_replace(
            self::text('different'),
            self::text('D') . ',{"type":"comment","form":"braced","value":"x"}',
            self::wiki('a'),
        );
        $kept = str_replace(
            self::text('different'),
            '{"type":"strong","dir":"rtl","children":[' . self::text('b') . ']}',
            self::wiki('a'),
        );
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"paragraph","children":[' . self::text('A') . str_repeat(',' . $replaced, 7) . ',' . self::text(' ')
            . ',{"type":"span","children":[' . self::text('c') . ']},' . $kept . ']}]}',
        );

        self::assertWrites(
            'A' . str_repeat('D{% x %}', 7) . " [c]{}:wiki[a]\n",
            array_map(static fn (int $at): string => 'structure-unspellable /children/0/children/' . $at, range(1, 7)),
            Carve::writeWithDiagnostics($tree),
        );
    }

    /**
     * C2-X-049: with the matcher registered the source reads back as the node itself.
     *
     * @param string $before
     * @param string $source
     * @param list<string> $losses
     */
    #[TestWith(['A', "Aa\n", ['structure-unspellable /children/0/children/1']])]
    #[TestWith(['A:', "A\\::wiki[a]\n", []])]
    #[TestWith(['A ', "A :wiki[a]\n", []])]
    public function testReportsARegisteredExtension(string $before, string $source, array $losses): void
    {
        $options = Opts::of(['extensions' => ['carve.wiki']]);
        $parsed = Carve::parse("x :wiki[a]\n", $options);
        $paragraph = $parsed->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $tree = $parsed->withChildren([$paragraph->withChildren([new Text($before), $paragraph->children[1]])]);

        self::assertWrites($source, $losses, Carve::writeWithDiagnostics($tree, $options));
    }

    /**
     * A body that is not canonical is not written, so the pair around the fallback is chosen by the fallback.
     */
    public function testBracesAPairAroundAFallback(): void
    {
        $parsed = Carve::parse("*:spoiler[*b*]*\n", Opts::of(['extensions' => ['carve.spoiler']]));
        $paragraph = $parsed->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $strong = $paragraph->children[0];
        self::assertInstanceOf(Strong::class, $strong);
        $spoiler = $strong->children[0];
        self::assertInstanceOf(InlineExtension::class, $spoiler);
        self::assertNotNull($spoiler->source);
        $changed = $spoiler->withSource($spoiler->source->withBody('oops]'));
        $tree = $parsed->withChildren([$paragraph->withChildren([$strong->withChildren([$changed])])]);

        self::assertSame("{*{*b*}*}\n", Carve::writeWithDiagnostics($tree)->source);
    }

    /**
     * The body of the source is written as it stands, whatever its content reads as.
     *
     * @param string $source
     * @param list<string> $registered
     */
    #[TestWith([":wiki[:cite[b]]\n", ['carve.cite']])]
    #[TestWith(["\\# *:wiki[*b*]*\n", []])]
    public function testKeepsTheSourceBody(string $source, array $registered): void
    {
        $tree = Carve::parse($source, Opts::of(['extensions' => ['carve.wiki']]));

        self::assertWrites($source, [], Carve::writeWithDiagnostics($tree, Opts::of(['extensions' => $registered])));
    }

    /**
     * A registered extension whose source fails its own test is replaced by content, which is spelled with the text
     * beside it.
     */
    public function testSpellsTheFallbackOfAnUnreadRegisteredSource(): void
    {
        $wiki = substr(self::wiki('a', ':'), 0, -1) . ',"attrs":{"classes":["x"]}}';
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1",'
            . '"required":false,"slots":[]}],"children":[{"type":"paragraph","children":[' . $wiki . ','
            . self::text('ok:') . ']}]}');

        self::assertWrites(
            "\\:ok\\:\n",
            ['structure-unspellable /children/0/children/0'],
            Carve::writeWithDiagnostics($tree, Opts::of(['extensions' => ['carve.wiki']])),
        );
    }

    /**
     * The same registered source twice, once lost and once kept: the emphasis around the kept one stays braced.
     */
    public function testKeepsThePairAroundARepeatedRegisteredSource(): void
    {
        $read = Carve::parse(":wiki[a]\n", Opts::of(['extensions' => ['carve.wiki']]))->children[0];
        self::assertInstanceOf(Paragraph::class, $read);
        $wiki = $read->children[0];
        $tree = Carve::parse("x{% n %}{/a/} *b*\n");
        $paragraph = $tree->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        [$text, $comment, $emphasis, $space, $strong] = $paragraph->children;
        self::assertInstanceOf(Emphasis::class, $emphasis);
        self::assertInstanceOf(Strong::class, $strong);
        $strong = $strong->withChildren([$strong->children[0], $wiki]);
        $children = [$text, $comment, $emphasis->withChildren([$wiki]), $space, $strong];
        $tree = $tree->withChildren([$paragraph->withChildren($children)])
            ->withExtensions(Carve::parse(":wiki[a]\n", Opts::of(['extensions' => ['carve.wiki']]))->extensions);

        self::assertWrites(
            "x{% n %}{/:wiki[a]/} *ba*\n",
            ['structure-unspellable /children/0/children/4/children/1'],
            Carve::writeWithDiagnostics($tree, Opts::of(['extensions' => ['carve.wiki']])),
        );
    }

    /**
     * A strong that an empty fallback leaves without content is written as nothing and reported too.
     */
    public function testWritesNoPairAroundAnEmptyFallback(): void
    {
        $wiki = str_replace('"fallback":[' . self::text('different') . ']', '"fallback":[]', self::wiki('a]'));
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1",'
            . '"required":false,"slots":[]}],"children":[{"type":"paragraph","children":[' . self::text('a')
            . ',{"type":"strong","children":[' . $wiki . ']},' . self::text('b') . ']}]}');

        self::assertWrites(
            "ab\n",
            ['structure-unspellable /children/0/children/1', 'structure-unspellable /children/0/children/1/children/0'],
            Carve::writeWithDiagnostics($tree),
        );
    }

    /**
     * A reference link without content is written as nothing, so the source stands behind the letter.
     */
    #[TestWith(['collapsed'])]
    #[TestWith(['shortcut'])]
    public function testWritesTheFallbackBehindAnEmptyReferenceLink(string $form): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1",'
            . '"required":false,"slots":[]}],"children":[{"type":"paragraph","children":[' . self::text('A')
            . ',{"type":"link","href":"/u","key":"","namespace":"link","refForm":"' . $form . '","children":[]},'
            . self::wiki('a') . ']}]}');

        self::assertWrites(
            "Adifferent\n",
            ['structure-unspellable /children/0/children/1', 'structure-unspellable /children/0/children/2'],
            Carve::writeWithDiagnostics($tree),
        );
    }

    /**
     * A full reference link keeps its label, so the source behind it is kept and nothing of its fallback is reported.
     */
    public function testKeepsTheSourceBehindAnEmptyFullReference(): void
    {
        $fallback = '{"type":"span","attrs":{"keyValues":[["k","a\nb"]]},"children":[' . self::text('b') . ']}';
        $wiki = str_replace('"fallback":[' . self::text('different') . ']', '"fallback":[' . $fallback . ']', self::wiki('a'));
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1",'
            . '"required":false,"slots":[]}],"children":[{"type":"paragraph","children":[' . self::text('A')
            . ',{"type":"link","href":"/u","key":"r","namespace":"link","refForm":"full","children":[]},' . $wiki . ']},'
            . '{"type":"link_reference_definition","href":"/u","key":"r","namespace":"link"}]}');

        self::assertWrites("A[][r]:wiki[a]\n\n[r]: /u\n", [], Carve::writeWithDiagnostics($tree));
    }

    /**
     * A paragraph that an empty fallback leaves without content takes its attributes with it.
     */
    public function testWritesNoAttributesOfAnEmptiedParagraph(): void
    {
        $wiki = str_replace('"fallback":[' . self::text('different') . ']', '"fallback":[]', self::wiki('a]'));
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.wiki","version":"1",'
            . '"required":false,"slots":[]}],"children":[{"type":"paragraph","attrs":{"classes":["x"]},"children":[' . $wiki
            . ']},{"type":"paragraph","children":[' . self::text('next') . ']}]}');

        self::assertWrites(
            "next\n",
            ['structure-unspellable /children/0', 'structure-unspellable /children/0/children/0'],
            Carve::writeWithDiagnostics($tree),
        );
    }

    /**
     * @param string $source
     * @param list<string> $losses
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     */
    private static function assertWrites(string $source, array $losses, WriteResult $written): void
    {
        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    private static function text(string $value): string
    {
        return '{"type":"text","value":"' . $value . '"}';
    }

    private static function wiki(string $body, string $fallback = 'different'): string
    {
        return '{"type":"inline_extension","name":"carve.wiki","version":"1","props":{"target":"a"},"children":[],'
            . '"fallback":[' . self::text($fallback) . '],"source":{"form":"inline","name":"wiki","body":"' . $body . '"}}';
    }
}
