<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextLintEscapes8355Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function warnings(): array
    {
        return [
            'bare-html-tag' => ['\<u\>', '\<u>'],
            'unclosed-inline-emphasis' => ['\*2024', '\*2024'],
            'emphasis-marker-before-attributes' => ['\~\{v\}', '\~{v}'],
            'block-marker-as-text' => ['\{v\}\%%', '\{v}%%'],
            'table-shaped-paragraph' => ['- \|..\%%', '- \|..%%'],
        ];
    }

    #[DataProvider('warnings')]
    public function testWarning(string $input, string $expected): void
    {
        $this->checkSpelling($input, $expected);
        foreach (Carve::lint($expected . "\n") as $entry) {
            $this->assertSame(Severity::Hint, $entry->severity);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contexts(): array
    {
        return [
            'ordinary text' => ['Plain words and 2024.', 'Plain words and 2024.'],
            'span closer' => ['*a * b*{.c}', '*a * b*{.c}'],
            'opaque' => ['`<i> *word`', '`<i> *word`'],
            'comment hides tag end' => ['<a> <b %% x>', '\<a> <b %% x>'],
            'code hides tag end' => ['<a> <b `>`', '\<a> <b `>`'],
            'code between tags' => ['<a> `<b>` <c>', '\<a> `<b>` \<c>'],
            'protected tag behind several openers' => [
                '[x](u "<a y") <a <a> <b>',
                '[x](u "<a y") \<a \<a> <b>',
            ],
            'combining mark joins the second delimiter' => ["_a _\u{0301}b z_ <a>", "\\_a _\u{0301}b z_ \\<a>"],
            'tilde closer is another opener' => ['~a ~b z~~x ~~~z~~', '\~a ~b z\~\~x ~~~z~~'],
            'tag inside a comment' => ['<i> <!-- <b> --> <i>', '\<i> <!-- <b> --> \<i>'],
            'NEL is not tag whitespace' => ["<i> <a\u{0085}b>", "\\<i> <a\u{0085}b>"],
            'a BOM ends no tag name' => ["<i> <a\u{FEFF}b>", "\\<i> <a\u{FEFF}b>"],
            'soft break keeps the lint run' => ["a *foo\na *bar", "a *foo\na \\*bar"],
            'overlapping tilde runs' => ['~~a ~~b z~~ ~a ~~b ~~z~~', '\~\~a \~\~b z~~ \~a \~\~b \~\~z~~'],
            'escaped mark stays in its text run' => [
                'a *a *{v} /x/ *b /x/ *c <i>',
                'a *a \*{v} /x/ \*b /x/ \*c \<i>',
            ],
            'doubled angle before a comment' => ['<a> <<!-- ![<b>](x) --> <c>', '\<a> <<!-- ![<b>](x) --> <c>'],
            'protected incomplete tag' => ['![<a y](u) <b> <c>', '![<a y](u) \<b> <c>'],
            'literal slash pair' => [str_repeat('\\', 2) . '<a>', str_repeat('\\', 3) . '<a>'],
            'collapsed reference label' => ['a *a [x *b][]', 'a *a [x *b][]'],
            'collapsed reference slash' => ['a /a [x /b][]', 'a /a [x /b][]'],
            'ineligible highlight in a term' => [
                ":: =a =<tag> end=\n: foo\n\n<u>",
                ":: \\=a =<tag> end=\n: foo\n\n\\<u>",
            ],
            'the same round removes the closer' => ['_a _b end_{v}', '\_a _b end\_{v}'],
            'highlight before a failed tag' => ['=<i> <x> a= <=<b>', '\=\<i> \<x> a= <=<b>'],
            'tag contains the closer' => ['_<a_> _b c', '\_\<a_> _b c'],
            'later tag stops a pair' => ['_a _b end_ <a> {k="<i>"}', '\_a _b end_ \<a> {k="<i>"}'],
            'earlier emphasis survives a failed tag' => [
                '<a> <b> {k="<i>"} *a [x](u) *b',
                '\<a> \<b> {k="<i>"} \*a [x](u) \*b',
            ],
            'protected title' => ['[x](/url "<u>") <b>', '[x](/url "<u>") <b>'],
            'unicode' => ['> - 🚀 <i> and </i>', '> - 🚀 \<i> and \</i>'],
            'tab in tag' => ["<a\tb>", "\\<a\tb>"],
            'a no-break space ends no tag name' => ["<a\u{a0}b>", "<a\u{a0}b>"],
            'no-break space before slash' => ["a\u{a0}/path x", "a\u{a0}\\/path x"],
            'narrow no-break space before slash' => ["a\u{202f}/path x", "a\u{202f}/path x"],
            'simultaneous opener and pair' => ['/_x_ q', '\/\_x_ q'],
            'different list items' => ["- a /x\n- [x](u) /y foo", "- a /x\n- [x](u) \\/y foo"],
            'heading and paragraph' => ["= a *x\n[x](u) *y foo", "= a *x\n\n[x](u) \\*y foo"],
            'backslash before a space in a title' => [
                "``` \"a \\ b ~{v}\"\ncode\n```",
                "``` \"a \\ b \\~{v}\"\ncode\n```",
            ],
            'literal title backslash' => [
                "``` \"C:\\temp ~{v}\"\ncode\n```",
                "``` \"C:\\temp \\~{v}\"\ncode\n```",
            ],
            'later group' => ["{#z} text\n\n<u>", "{#z} text\n\n\\<u>"],
            'mask' => ['*one `*`', '\*one `*`'],
            'last mark' => ['*one *two', '*one \*two'],
            'group rollback' => ['{#z} _word_', '{#z} _word_'],
            'later tag changes punctuation' => ['<b>=<b>', '\<b>=<b>'],
            'unrelated table spelling' => [
                "<i>\n\n|= {k=\"a\\|b\"} x |",
                "\\<i>\n\n|= {k=\"a\\|b\"} x |",
            ],
            'later attribute rollback' => [
                "<i><i><i>\n{#z}{k=~a}\n~~b~~",
                "\\<i>\\<i><i>\n{#z}{k=\\~a}\n\\~\\~b~~",
            ],
            'pairs change the next opener' => ['_z *_!_ [x](a) *b [x](a) *c', '\_z *\_!_ [x](a) \*b [x](a) \*c'],
            'slash before a repaired pair' => ['a /_x_ [x](u) /foo bar', 'a /\_x_ [x](u) \/foo bar'],
            'caret and pair change the next tag' => [
                '^ <a><b> ~~a {k="~~b~~"}',
                '\^ \<a><b> \~\~a {k="~~b~~"}',
            ],
            'caret rollback' => ["{#z} text\n^ cap", "{#z} text\n^ cap"],
            'successive rounds' => ['_word_ <b> ~{v}', '\_word_ \<b> \~{v}'],
            'highlight boundary' => ['{==<i>foo= bar=}', '{==\<i>foo= bar=}'],
            'fence title' => ["``` \"**{v}x**\"\ncode\n```", "``` \"\\*\\*{v}x**\"\ncode\n```"],
            'controls' => [
                "%% carve-lint-disable-next-line bare-html-tag\n<u>",
                "%% carve-lint-disable-next-line bare-html-tag\n\\<u>",
            ],
        ];
    }

    #[DataProvider('contexts')]
    public function testContext(string $input, string $expected): void
    {
        $this->checkSpelling($input, $expected);
    }

    public function testAnotherBlocksLossDoesNotPreventAnIndependentRepair(): void
    {
        $tree = new Document([new Paragraph([new Text('<i>')]), new CodeBlock("code\n", syntax: ';')], '3.0');
        $written = Writer::writeWithDiagnostics($tree);
        $this->assertSame("\\<i>\n\n```\ncode\n```\n", $written->source);
        $this->assertSame(['field-unspellable'], $written->codes());
    }

    public function testTrimmedTextDoesNotPreventTheLintRound(): void
    {
        $single = new Document([new Paragraph([new Text('<i> ')])], '3.0');
        $this->assertSame("\\<i>\n", Carve::write($single));
        $separate = new Document([new Paragraph([new Text('ok ')]), new Paragraph([new Text('<i>')])], '3.0');
        $this->assertSame("ok\n\n\\<i>\n", Carve::write($separate));
    }

    public function testOpaqueAttributeBackslashesKeepPairsFromBlockingATag(): void
    {
        foreach (['_', '~', '=', '**', '~~'] as $mark) {
            $input = '<b> {k="\\' . $mark . 'a' . $mark . '"}';
            $this->checkSpelling($input, '\\' . $input);
        }
    }

    public function testJoinedCellsWithoutSourcePositionsDoNotRequestPairs(): void
    {
        foreach (['_', '~', '='] as $mark) {
            $input = '| {k="' . $mark . 'x' . $mark . '"} |' . "\n+ b |\n| <i> |\n";
            $expected = str_replace('<i>', '\<i>', $input);
            $this->assertSame($expected, Carve::format($input));
            $this->assertSame($expected, Carve::format($expected));
            $this->assertSame(Carve::render($input), Carve::render($expected));
        }
    }

    public function testPositionedAndContinuedCellsUseTheSameRound(): void
    {
        $joined = "|~s~ a | b |\n+ cont |\n| - | - |\n";
        $this->assertSame("| \\~s~ a | b |\n+ cont | |\n| - | - |\n", Carve::format($joined));
        foreach (['> ', '> > '] as $prefix) {
            $input = $prefix . '| {k="_x_"} |' . "\n{$prefix}+ b |\n{$prefix}| <i> |\n";
            $expected = str_replace('<i>', '\<i>', $input);
            $this->assertSame($expected, Carve::format($input));
            $this->assertSame($expected, Carve::format($expected));
        }
    }

    public function testPairScanningRestartsAtCellWraps(): void
    {
        $this->assertSame("| _x |\n+ (\\_foo_) |\n", Carve::format("| _x |\n+ (_foo_) |"));
        foreach (['_', '~', '=', '~~', '**'] as $mark) {
            $input = "| {$mark}a |\n+ b{$mark} |\n";
            $this->assertSame($input, Carve::format($input));
        }
        foreach (['_', '~', '=', '~~'] as $mark) {
            $input = '| ' . str_repeat($mark . 'a ', 80) . "z{$mark} |\n+ more |\n";
            $escaped = str_repeat('\\' . $mark[0], strlen($mark));
            $expected = '| ' . str_repeat($escaped . 'a ', 80) . "z{$mark} |\n+ more |\n";
            $this->assertSame($expected, Carve::format($input));
            $this->assertSame($expected, Carve::format($expected));
        }
        $this->assertSame(
            "| \\_a \\_b_ |\n+ more |\n| \\<i> |\n",
            Carve::format("| _a _b_ |\n+ more |\n| <i> |"),
        );
    }

    public function testEscapedQuotesDoNotProtectOrdinaryMarks(): void
    {
        $text = '{\\"' . str_repeat('\\', 4) . '!';
        $this->checkSpelling($text, $text);
        foreach (['_', '~', '='] as $mark) {
            $input = '| {\\"} ' . $mark . 'y' . $mark . " |\n+ more |\n";
            $expected = '| {\\"} \\' . $mark . 'y' . $mark . " |\n+ more |\n";
            $this->assertSame($expected, Carve::format($input));
            $this->assertSame($expected, Carve::format($expected));
        }
    }

    public function testRejectedWrapDoesNotSplitThePair(): void
    {
        $parsed = Carve::parseWithLayout("| _x |\n+ y_ |\n| <i> |\n");
        $nodes = $parsed->layout->nodes;
        foreach ($nodes as $i => $node) {
            $wrap = $node->wraps[0] ?? null;
            if ($wrap !== null) {
                $nodes[$i] = new LayoutNode($node->path, wraps: [new LayoutWrap(2, $wrap->path, $wrap->offset)]);
            }
        }
        $out = Carve::write($parsed->tree, null, $parsed->layout->withNodes($nodes));
        $this->assertSame("| \\_x y_ |\n+ |\n| \\<i> |\n", $out);
        $this->assertSame($out, Carve::format($out));
    }

    public function testSuccessiveTagsInSeparateCells(): void
    {
        $this->checkSpelling(str_repeat('| <i> ', 160) . '|', str_repeat('| \<i> ', 160) . '|');
        $this->checkSpelling(trim(str_repeat('<i> > ', 160)), trim(str_repeat('\<i> > ', 160)));
    }

    public function testLossPathsFollowTheSuppliedBlocks(): void
    {
        $lost = new Paragraph([new Text(' ')]);
        $tag = new Paragraph([new Text('<i>')]);
        $definition = new LinkReferenceDefinition(key: 'a b', namespace: 'link', href: '/a b');
        $result = Carve::writeWithDiagnostics(new Document([$lost, $tag, $definition], '3.0'));
        $this->assertSame("\\<i>\n\n[a b]: /a b\n", $result->source);
        $this->assertSame('/children/0', $result->diagnostics[0]->path);
        $this->assertSame('/children/2', $result->diagnostics[1]->path);
    }

    public function testLongPairRunsDoNotPreventIndependentTags(): void
    {
        $this->checkSpelling(
            str_repeat('_é ', 80) . 'end_ ' . str_repeat('<a>', 80),
            str_repeat('\_é ', 80) . 'end_ ' . str_repeat('\<a>', 80),
        );
        $labels = trim(str_repeat('[<i>][x] ', 160));
        $this->assertSame($labels . "\n", Carve::format($labels));
        $this->assertSame(str_replace('<', '\<', $labels) . "\n", Carve::write(Carve::parse($labels)));
    }

    public function testSuccessiveTagsAcrossInlineOwners(): void
    {
        foreach (['[<i>](u) ', '*<i>* ', '/<i>/ ', '<i>{x}', '<a b>'] as $unit) {
            $source = trim(str_repeat($unit, 200));
            $this->checkSpelling($source, str_replace('<', '\<', $source));
        }
    }

    public function testIndependentRunsAndInterruptedTags(): void
    {
        foreach (['[a *x](u) ' => '[a \*x](u) ', '<i> { ' => '\<i> { '] as $unit => $escaped) {
            $this->checkSpelling(trim(str_repeat($unit, 160)), trim(str_repeat($escaped, 160)));
        }
        foreach (["\u{00A0}", "\u{FEFF}"] as $space) {
            $title = '[x](u "<a' . $space . 'y") ';
            $this->checkSpelling($title . '<b> <c>', $title . '\<b> \<c>');
        }
    }

    public function testBracedSpanSeparatesOpenersAndCommentPrefixConsumesAngle(): void
    {
        $this->checkSpelling(trim(str_repeat('a *hello {=hi=} ', 160)), trim(str_repeat('a \*hello {=hi=} ', 160)));
        $this->checkSpelling('<a> <!<b> <c>', '\<a> <!<b> \<c>');
        $this->checkSpelling('<a> <!-<b>', '\<a> <!-<b>');
    }

    public function testExhaustedLintRepairRefusesTheGroup(): void
    {
        $document = ReadonlyTree::written(new Document([new Paragraph([new Text('<a> {x <b>')])], '3.0'));
        $writer = new WriterState(new TreeSpell());
        $writer->groupWriter = new TreeGroupWriter();
        $writer->shared->limit = 12;
        $writer->passes()->writeGroup($document, $document->children(), true);

        $this->assertTrue($writer->exhausted());
        $this->assertTrue($writer->refused());
        $this->assertSame($document->children()[0], $writer->lossLog[0][0]);
    }

    public function testColumnPaddingFollowsLintEscapes(): void
    {
        $options = Opts::of(['alignTables' => true]);
        $expected = "| \\<i> |\n| abc  |\n";
        $this->assertSame($expected, Carve::format("| <i> |\n| abc |", $options));
        $this->assertSame($expected, Carve::format($expected, $options));
    }

    public function testLongRunsExposeOnlyTheNextWritableMark(): void
    {
        $this->checkSpelling('"' . str_repeat('<i>', 65) . '"', '"' . str_repeat('\<i>', 65) . '"');
        $this->checkSpelling(trim(str_repeat('[x](u) <i> ', 65)), trim(str_repeat('[x](u) \<i> ', 65)));
        $this->checkSpelling(trim(str_repeat('<i> `x` ', 200)), trim(str_repeat('\<i> `x` ', 200)));
        $this->checkSpelling(trim(str_repeat('<i> & ', 65)), trim(str_repeat('\<i> & ', 65)));
        $this->checkSpelling(trim(str_repeat('[x](u) *foo! ', 65)), trim(str_repeat('[x](u) \*foo! ', 65)));
        $this->checkSpelling(str_repeat('<a href="x">', 70), str_repeat('\<a href="x">', 70));
        $this->checkSpelling(
            str_repeat('<i>', 65) . "\n" . str_repeat('<u>', 65),
            str_repeat('\<i>', 65) . "\n" . str_repeat('\<u>', 65),
        );
        $this->checkSpelling(trim(str_repeat('[x](u) *a /b x ', 80)), trim(str_repeat('[x](u) \*a \/b x ', 80)));
        foreach ([':', '<', '~'] as $tail) {
            $this->checkSpelling(str_repeat('_a ', 65) . 'z_ ' . $tail, str_repeat('\_a ', 65) . 'z_ ' . $tail);
        }
        $this->checkSpelling(trim(str_repeat('<i> < 3 [x](u) ', 80)), trim(str_repeat('\<i> < 3 [x](u) ', 80)));
        $this->checkSpelling(trim(str_repeat('<i> <!-- x --> ', 80)), trim(str_repeat('\<i> <!-- x --> ', 80)));
        $this->checkSpelling(trim(str_repeat('a *hello /world/ ', 80)), trim(str_repeat('a \*hello /world/ ', 80)));
        $this->checkSpelling(str_repeat('<i>', 80) . "\ntext {x < 3", str_repeat('\<i>', 80) . "\ntext {x < 3");
        $this->checkSpelling(str_repeat('~~é ', 65) . 'end~~', str_repeat('\~\~é ', 65) . 'end~~');
        $this->checkSpelling('x {foo ' . trim(str_repeat('<i> [x](a) ', 80)), 'x {foo ' . trim(str_repeat('\<i> [x](a) ', 80)));
        $this->checkSpelling(str_repeat('<i>', 80) . ' {k="<i>"}', str_repeat('\<i>', 80) . ' {k="<i>"}');
        $this->checkSpelling(str_repeat('<i>', 80) . ' {k=x} =<a>', str_repeat('\<i>', 80) . ' {k=x} =\<a>');
        $this->checkSpelling('[x]{.c} ' . str_repeat('<i>', 320), '[x]{.c} ' . str_repeat('\<i>', 320));
        $this->checkSpelling(str_repeat('=<a> ', 65) . 'x=<b>', str_repeat('\=\<a> ', 65) . 'x=\<b>');
        $this->checkSpelling(str_repeat('<i>', 80), str_repeat('\<i>', 80));
        $this->checkSpelling(str_repeat('<a ', 100) . '<b>', str_repeat('\<a ', 100) . '\<b>');
        $this->checkSpelling(trim(str_repeat('[x](u) *x ', 80)), trim(str_repeat('[x](u) \*x ', 80)));
        $this->checkSpelling(trim(str_repeat('=<i>foo= ', 80)), trim(str_repeat('\=\<i>foo= ', 80)));
        $this->checkSpelling('<a> <b>' . "\n" . '{#z}{k=<i>}', '\<a> <b>' . "\n" . '{#z}{k=\<i>}');
        $this->checkSpelling('[x](u "<a y") <b> <c>', '[x](u "<a y") \<b> <c>');
    }

    public function testLongRunsShareTheCloserWithoutConsumingTheRepairBudget(): void
    {
        $this->checkSpelling(
            str_repeat('~a ', 65) . 'end~ ~~a~~ ' . str_repeat('<i>', 65) . "\n{k=x}",
            str_repeat('\~a ', 65) . 'end~ \~\~a~~ ' . str_repeat('\<i>', 65) . "\n{k=x}",
        );
        $this->checkSpelling(
            str_repeat('~~a ', 64) . 'end~~ x ~' . str_repeat(' [x](u) *b', 65),
            str_repeat('\~\~a ', 64) . 'end~~ x ~' . str_repeat(' [x](u) \*b', 65),
        );
    }

    public function testClaimedFenceKeepsTheSameTitleWithOrWithoutTheRegistry(): void
    {
        $options = Opts::of(['extensions' => [FencedRender::mermaid()]]);
        $input = "```mermaid \"**{v}x**\"\nx\n```\n";
        $expected = "```mermaid \"\\*\\*{v}x**\"\nx\n```\n";
        $this->assertSame($expected, Carve::format($input, $options));
        $this->assertSame($expected, Carve::write(Carve::parse($input, $options)));
        $this->assertSame($expected, Carve::format($expected, $options));
        $this->assertSame(Carve::render($input, $options), Carve::render($expected, $options));
    }

    public function testRepeatedParagraphsKeepEscapesInEachCachedForm(): void
    {
        $input = str_repeat("go <a>\n\na *Hello\n\n", 300);
        $expected = rtrim(str_repeat("go \\<a>\n\na \\*Hello\n\n", 300)) . "\n";
        $this->assertSame($expected, Carve::format($input));
        $this->assertSame($expected, Carve::format($expected));
    }

    public function testNestedAndUntitledFencesUseTheCodeFallback(): void
    {
        $options = Opts::of(['extensions' => [FencedRender::mermaid()]]);
        foreach (
            [
                "> ```mermaid \"**{v}x**\"\n> x\n> ```\n",
                "- ```mermaid \"**{v}x**\"\n  x\n  ```\n",
                "{.a}\n```mermaid \"**{v}x**\"\nx\n```\n\n<i>\n",
                "```mermaid\nx\n```\n\n<i>\n",
            ] as $input
        ) {
            $expected = str_replace(['**{v}', '<i>'], ['\*\*{v}', '\<i>'], $input);
            $this->assertSame($expected, Carve::format($input, $options));
            $this->assertSame($expected, Carve::write(Carve::parse($input, $options)));
        }
    }

    private function checkSpelling(string $input, string $expected): void
    {
        $output = $expected . "\n";
        $this->assertSame($output, Carve::format($input));
        $this->assertSame($output, Carve::write(Carve::parse($input)));
        $this->assertSame($output, Carve::format($output));
        $this->assertSame(Carve::render($input), Carve::render($output));
    }
}
