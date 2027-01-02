<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use Closure;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Lint\Snippets;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Named snippets beyond the clause cases (carve#6395), as carve-js `test/snippets.test.ts` pins them.
 */
final class SnippetsTest extends TestCase
{
    public function testCodeIncludeCaptionReportsOnlyTheAuthoredUse(): void
    {
        $source = "{{ file.js @code:js }}\n^ {{ \$missing }}\n";
        $options = Opts::of(['includes' => self::files(['file.js' => "x\n"])]);
        $result = Carve::renderWithDiagnostics($source, $options);
        self::assertSame(
            "<figure>\n  <pre><code class=\"language-js\">x\n</code></pre>\n  <figcaption>{{ \$missing }}</figcaption>\n</figure>",
            $result->html,
        );
        foreach ([$result, Carve::renderWithDocumentTransforms($source, [self::append()], $options)] as $render) {
            self::assertSame(['snippet-unresolved'], self::codes($render->diagnostics));
            $loss = $render->diagnostics[0];
            self::assertNull($loss->file);
            self::assertSame('/children/0/caption/children/0/children/0', $loss->path);
            self::assertSame(25, $loss->range?->startOffset);
            self::assertSame(39, $loss->range->endOffset);
        }
    }

    public function testCopiedCaptionKeepsDistinctRefusalsInTheIncludingFile(): void
    {
        $source = "{{ file.js @code }}\n^ *{{ \$bad }}* and {{ \$bad }}\n";
        $options = Opts::of(['includes' => self::files(['a.crv' => $source, 'file.js' => "x\n"])]);
        $result = Carve::renderWithDiagnostics("{{ a.crv }}\n", $options);
        self::assertSame(['snippet-unresolved', 'snippet-unresolved'], self::codes($result->diagnostics));
        foreach ($result->diagnostics as $i => $loss) {
            self::assertSame('a.crv', $loss->file);
            self::assertSame([23, 39][$i], $loss->range?->startOffset);
        }
    }

    public function testCaptionCopiesShareTheUsePositionButOnlyTheChildResolves(): void
    {
        $source = "{\$x}: A[^p]\n\n{{ file.js @code }}\n^ {{ \$x }}\n\n[^p]: note\n";
        $options = Opts::of(['includes' => self::files(['file.js' => "x\n"])]);
        $view = Carve::renderView($source, $options);
        $include = json_decode($view->json(), true, flags: JSON_THROW_ON_ERROR)['children'][1];
        $fallback = $include['caption']['children'][0]['children'][1];
        $rendered = $include['children'][0]['caption']['children'][0]['children'][1];
        self::assertArrayNotHasKey('number', $fallback);
        self::assertSame(1, $rendered['number']);
        self::assertSame(35, $fallback['origin']['use']['startOffset']);
        self::assertSame($fallback['origin'], $rendered['origin']);
    }

    public function testClaimedFenceCaptionReportsAtTheDirective(): void
    {
        $source = "{{ file.js @code:math }}\n^ {{ \$missing }}\n";
        $options = Opts::of(['includes' => self::files(['file.js' => "x\n"]), 'extensions' => ['carve.mathBlock']]);
        $result = Carve::renderWithDiagnostics($source, $options);
        self::assertSame(['snippet-unresolved', 'extension-fallback-rendered'], self::codes($result->diagnostics));
        self::assertSame(27, $result->diagnostics[0]->range?->startOffset);
        self::assertNull($result->diagnostics[0]->file);
    }

    public function testRepeatedUseObjectOutsideTheFallbackStillReports(): void
    {
        $options = Opts::of(['includes' => self::files(['file.js' => "x\n"])]);
        $doc = Carve::parse("{{ file.js @code }}\n^ {{ \$missing }}\n", $options);
        $use = $doc->children[0]->caption->children[0]->children[0];
        $tree = $doc->withChildren([...$doc->children, new Paragraph([new Text('also '), $use])]);
        $result = Carve::renderWithDocumentTransforms($tree, [self::append()]);
        self::assertSame(['snippet-unresolved', 'snippet-unresolved'], self::codes($result->diagnostics));
    }

    public function testC2N097VisitsHeadingsInCaptionSlots(): void
    {
        $json = <<<'JSON'
{"type":"document","astVersion":"3.0","children":[{
  "type":"paragraph","role":"math","attrs":{"id":"e1"},
  "children":[{"type":"math","display":true,"value":"E=mc^2"}],
  "caption":{"type":"caption","children":[{
    "type":"heading","level":1,"children":[{
      "type":"snippet_use","name":"v","mode":"inline",
      "pos":{"startOffset":0,"endOffset":5,"startLine":1,"endLine":1,"startColumn":1,"endColumn":6}
    }]
  }]}
}],"srcByteLength":5}
JSON;
        $tree = Carve::decodeTree($json);
        self::assertSame(
            [['snippet-in-heading-id', 0, 5, '/children/0/caption/children/0', ['name' => 'v']]],
            Snippets::findings($tree, '{{v}}'),
        );
        $code = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $code['children'][0] = [
            'type' => 'code_block',
            'value' => 'x',
            'caption' => $code['children'][0]['caption'],
        ];
        $codeTree = Carve::decodeTree(json_encode($code, JSON_THROW_ON_ERROR));
        self::assertSame(
            [['snippet-in-heading-id', 0, 5, '/children/0/caption/children/0', ['name' => 'v']]],
            Snippets::findings($codeTree, '{{v}}'),
        );
    }

    public function testC2N097OnlyUsesThatContributeToUnauthoredHeadingIdsReport(): void
    {
        $definition = "{\$v}: 2.4.0\n\n";
        foreach (
            [
                ['= Upgrade {{ $v }}', null, true],
                ["{#upgrade}\n= Upgrade {{ \$v }}", null, false],
                ['= A *{{ $v }}* and {{ $v }}', null, true],
                ['= Upgrade^[from {{ $v }}]', null, false],
                ['= Upgrade {{ $v }}', 'off', false],
                ['= Upgrade :index[{{ $v }}]', null, false],
            ] as [$heading, $mode, $reports]
        ) {
            $source = $definition . $heading . "\n";
            $options = $mode === null ? [] : ['headingIds' => $mode];
            $found = array_values(array_filter(
                Carve::lint($source, Opts::of($options)),
                static fn (Diagnostic $entry): bool => $entry->code->value === 'snippet-in-heading-id',
            ));
            self::assertCount($reports ? 1 : 0, $found, $heading);
            if ($reports) {
                self::assertSame(strpos($source, '{{'), $found[0]->range?->startOffset);
                $range = $found[0]->range;
                self::assertSame('{{ $v }}', substr($source, $range?->startOffset, $range?->endOffset - $range?->startOffset));
            }
        }
    }

    public function testC2N097RangeCountsEarlierUtf8BytesAndFindsContainers(): void
    {
        $source = "Grüße ✓\n\n{\$v}: 1\n\n> = Quote {{ \$v }}\n\n- = List {{ \$v }}\n\n"
            . "::: note\n= Div {{ \$v }}\n:::\n\n[^n]: = Note {{ \$v }}\n";
        $found = array_values(array_filter(
            Carve::lint($source),
            static fn (Diagnostic $entry): bool => $entry->code->value === 'snippet-in-heading-id',
        ));
        self::assertSame([
            '/children/2/children/0', '/children/3/children/0/children/0',
            '/children/4/children/0', '/children/5/children/0',
        ], array_map(static fn (Diagnostic $entry): ?string => $entry->path, $found));
        foreach ($found as $entry) {
            $range = $entry->range;
            self::assertSame('{{ $v }}', substr($source, $range?->startOffset, $range?->endOffset - $range?->startOffset));
        }
    }

    protected function tearDown(): void
    {
        Expander::$testLimits = null;
    }

    public function testC2B236AGluedBlockAfterAQuotedValueHoldingABraceStillReads(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse('{$x title="a}b"}{.foo}: Hi')), true);
        $this->assertSame(['classes' => ['foo'], 'keyValues' => [['title', 'a}b']]], $tree['children'][0]['attrs']);
    }

    public function testC2B236AnIdInAnyAttributeLineAboveRefusesTheDefinition(): void
    {
        $source = "{#i}\n{.k}\n{\$v .c}: X\n";
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
        $this->assertSame('paragraph', $tree['children'][0]['type']);
        $found = array_filter(Carve::lint($source), static fn (Diagnostic $entry): bool => str_starts_with($entry->code->value, 'snippet'));
        $this->assertSame([['snippet-definition-id', 10, 18]], array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->range?->startOffset, $entry->range?->endOffset],
            array_values($found),
        ));
    }

    public function testC2B236AMarkerIdUnderAnAttributeLineIsReportedAtTheMarker(): void
    {
        $this->assertSame([['snippet-definition-id', 5, 13]], array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->range?->startOffset, $entry->range?->endOffset],
            Carve::lint("{.k}\n{\$v #x}: a\n"),
        ));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function definitionShapesThatStayText(): array
    {
        return [
            'inside a div' => ["::: d\n{\$v}: X\n:::\n"],
            'inside a nested div' => [":::: d\n::: e\n{\$v .c}{.d}: X\n:::\n::::\n"],
            'below an id' => ["{#k}\n{\$v}: X\n"],
            'below an id and a class' => ["{#k .c}\n{\$v key=\"a b\"}: X\n"],
            'below an id inside a quote' => ["> {#k}\n> {\$v}: X\n"],
            'below an id, going on' => ["{#k}\n{\$v}{.c}: *a\nb*\n"],
            'inside a div, going on' => ["::: d\n{\$v}: X\nmore\n:::\n"],
        ];
    }

    #[DataProvider('definitionShapesThatStayText')]
    public function testC2B236ADefinitionShapeThatOpensNoDefinitionIsWrittenBare(string $source): void
    {
        $this->assertSame($source, Carve::format($source));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function definitionShapesThatEscape(): array
    {
        return [
            'top level' => ["\\{\$v}: X\n"],
            'below a class' => ["{.k}\n\\{\$v .c}: X\n"],
            'going on' => ["\\{\$v}{.c}: X\nmore\n"],
            'a node going on' => ["\\{\$v .c}{.d}: *a\nb*\n"],
        ];
    }

    #[DataProvider('definitionShapesThatEscape')]
    public function testC2W090ATopLevelDefinitionShapeKeepsItsBackslash(string $source): void
    {
        $this->assertSame($source, Carve::format($source));
    }

    public function testC2H215ATransformThatChangesTheViewKeepsTheCarriersOfTheUses(): void
    {
        $result = Carve::renderWithDocumentTransforms(
            "{\$x}: Hello\n\n{{ \$x }}\n",
            [self::append()],
            Opts::of(['roundtrip' => true]),
        );
        $this->assertStringContainsString('<p data-carve-snippet="1:block:$x">Hello</p>', $result->html);
        $this->assertStringContainsString('<p>end</p>', $result->html);
    }

    public function testC2N090TheDefinitionsOfAnIncludeInsideAContainerJoinTheRegistry(): void
    {
        $result = Carve::renderWithDiagnostics(
            "- {{ a.crv }}\n\n{{ \$v }}\n",
            Opts::of(['includes' => self::files(['a.crv' => "{\$v}: X\n"])]),
        );
        $this->assertStringContainsString('<p>X</p>', $result->html);
        $this->assertSame([], self::codes($result->diagnostics));
    }

    public function testC2H215ACopyThatRendersAsOneLinkCarriesTheCarriersOnItsAnchor(): void
    {
        $this->assertStringContainsString(
            '<a href="/u" data-carve-snippet="1:inline:$v">x</a>',
            Carve::render("{\$v}: [x](/u)\n\nA {{ \$v }}\n", Opts::of(['roundtrip' => true])),
        );
        $this->assertStringContainsString(
            '<span data-carve-snippet="1:inline:$v">[x][k]</span>',
            Carve::render("{\$v}: [x][k]\n\nA {{ \$v }}\n", Opts::of(['roundtrip' => true])),
        );
    }

    /**
     * The render skips the expansion walk on what the parse made, so every place a use can stand must still expand.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function parsedUseShapes(): array
    {
        return [
            'block use' => ["{\$x}: Hi\n\n{{ \$x }}\n", '<p>Hi</p>'],
            'inline use' => ["{\$x}: Hi\n\nA {{ \$x }} b\n", '<p>A Hi b</p>'],
            'inline use beside an include line' => ["{\$x}: Hi\n\nSee {{ a.crv }} and {{ \$x }}.\n", 'and Hi.</p>'],
            'use inside a definition value' => ["{\$y}: Hi\n{\$x}: A {{ \$y }}\n\n{{ \$x }}\n", '<p>A Hi</p>'],
            'use in a list item' => ["{\$x}: Hi\n\n- {{ \$x }}\n", '<li>Hi</li>'],
            'use in a table cell' => ["{\$x}: Hi\n\n| {{ \$x }} |\n", '<td>Hi</td>'],
        ];
    }

    #[DataProvider('parsedUseShapes')]
    public function testC2N091EveryParsedUseExpands(string $source, string $html): void
    {
        $this->assertStringContainsString($html, Carve::render($source));
        $this->assertStringContainsString($html, Carve::renderWithDiagnostics($source)->html);
    }

    public function testC2N090ADuplicateDefinitionWithNoUseInTheDocumentIsReported(): void
    {
        $this->assertSame(['duplicate-snippet'], self::codes(Carve::parseWithDiagnostics("{\$x}: A\n{\$x}: B\n")->diagnostics));
    }

    public function testC2N091TheRenderExpandsItsOwnCopyAndTheParsedTreeKeepsItsUses(): void
    {
        $parsed = Carve::parse("{\$x}: Hello\n\n{{ \$x }}\n");
        $this->assertSame('<p>Hello</p>', Carve::render($parsed));
        $types = array_map(static fn (object $node): string => $node->type()->value, $parsed->children);
        $this->assertSame(['snippet_definition', 'snippet_use'], $types);
    }

    public function testC2N095AnAuthoredDefinitionWithNoUseIsNoTransformFinding(): void
    {
        foreach (["{\$x}: Hello\n\nA\n", "{\$x}: [l][k]\n\n[k]: /u\n\n{{ \$x }}\n"] as $source) {
            $result = Carve::renderWithDocumentTransforms($source, [self::append()], Opts::of(['strictLosses' => true]));
            $this->assertSame([], self::codes($result->diagnostics), $source);
        }
    }

    public function testC2H215ALoneLinkInsideLinkTextPutsTheCarriersOnASpan(): void
    {
        $result = Carve::renderWithDiagnostics(
            "*[A]: Long\n\n{\$x}: [A](/inner)\n\n[{{ \$x }}](/outer)\n",
            Opts::of(['roundtrip' => true]),
        );
        $this->assertStringContainsString('<span data-carve-snippet="1:inline:$x"><abbr title="Long">A</abbr></span>', $result->html);
        $this->assertStringContainsString('<template data-carve-snippets>{$x}: [A](/inner)</template>', $result->html);
        $this->assertSame([], self::codes($result->diagnostics));
    }

    public function testC2H215AuthoredCarriersAreDroppedAndAMovedInlineNoteCarriesItsMark(): void
    {
        $authored = Carve::renderWithDiagnostics("{data-carve-snippet=\"1:inline:\$z\"}\nP\n", Opts::of(['roundtrip' => true]));
        $this->assertSame('<p>P</p>', $authored->html);
        $this->assertSame(['carrier-attribute-dropped'], self::codes($authored->diagnostics));
        $this->assertStringContainsString(
            'data-carve-snippet-mark="1"',
            Carve::render("{\$s}: x^[note]\n\n[Go {{ \$s }}](/u)\n", Opts::of(['roundtrip' => true])),
        );
    }

    public function testC2N094AKeyOfAKeyValueAttributeCountsWithItsValue(): void
    {
        // Two nodes, 64, and `text`, `X`, `paragraph`, `foo` and `v`, 18: 82 bytes.
        $source = "{\$x foo=v}: X\n\n{{ \$x }}\n";
        Expander::$testLimits = ['derivedTextBytes' => 82];
        $this->assertSame('<p foo="v">X</p>', Carve::render($source));
        Expander::$testLimits = ['derivedTextBytes' => 81];
        $this->assertSame(['derived-text-budget'], self::codes(Carve::renderWithDiagnostics($source)->diagnostics));
    }

    public function testC2N092ACopyUsedBeforeANestedIncludeResolvesInTheScopesAroundItsFile(): void
    {
        $includes = self::files(['a.crv' => "[k]: /from-a\n\n{{ b.crv }}\n", 'b.crv' => "{\$s}: [x][k]\n"]);
        $this->assertSame(
            '<p><a href="/from-a">x</a></p>',
            Carve::render("{{ \$s }}\n\n{{ a.crv }}\n", Opts::of(['includes' => $includes])),
        );
    }

    public function testC2N092ANodeInTheMetadataOfACopyIsCopiedAndCounted(): void
    {
        $pos = ['startLine' => 1, 'endLine' => 1, 'startColumn' => 1, 'endColumn' => 2, 'startOffset' => 0, 'endOffset' => 1];
        $tree = [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'snippet_definition',
                    'name' => 'x',
                    'children' => [
                        [

                            'type' => 'span',
                            'metadata' => [
                                'title' => [['type' => 'text', 'value' => 'T', 'pos' => $pos]],
                            ],
                            'children' => [
                                ['type' => 'text', 'value' => 'X'],
                            ],
                        ],
                    ],
                ],
                ['type' => 'paragraph', 'children' => [['type' => 'snippet_use', 'name' => 'x', 'mode' => 'inline']]],
            ],
        ];
        Expander::$testLimits = ['snippetNodes' => 2];
        $this->assertSame('<p>{{ $x }}</p>', Carve::render(Opts::document($tree)));
        Expander::$testLimits = ['snippetNodes' => 3];
        $this->assertSame('<p><span>X</span></p>', Carve::render(Opts::document($tree)));
    }

    public function testC2N093ARefusedUseKeepsItsFindingThroughADocumentTransform(): void
    {
        $noop = new DocumentTransform('noop', static fn (Document $view): Document => $view);
        $fresh = new DocumentTransform('fresh', static fn (Document $view): Document => $view->withChildren($view->children));
        foreach ([$noop, $fresh] as $transform) {
            $result = Carve::renderWithDocumentTransforms("A {{ \$missing }}\n", [$transform]);
            $this->assertSame(['snippet-unresolved'], self::codes($result->diagnostics), $transform->name);
        }
    }

    public function testC2W159ABreakInsideAnInlineContainerOfASuppliedDefinitionIsWrittenAsASpace(): void
    {
        $tree = [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'snippet_definition',
                    'name' => 'x',
                    'children' => [
                        [

                            'type' => 'emphasis',
                            'children' => [
                                ['type' => 'text', 'value' => 'a'], ['type' => 'soft_break'], ['type' => 'text', 'value' => 'b'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $written = Carve::writeWithDiagnostics(Opts::document($tree));
        $this->assertSame("{\$x}: /a b/\n", $written->source);
        $this->assertCount(1, Carve::parse($written->source)->children);
    }

    public function testC2W159ABreakInARubyBaseOfASuppliedDefinitionIsWrittenAsASpace(): void
    {
        $tree = [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'snippet_definition',
                    'name' => 'x',
                    'children' => [
                        [

                            'type' => 'ruby',
                            'pairs' => [
                                [
                                    'type' => 'ruby_pair', 'base' => [
                                        ['type' => 'text', 'value' => 'a'], ['type' => 'soft_break'], ['type' => 'text', 'value' => 'b'],
                                    ], 'annotation' => [['type' => 'text', 'value' => 'c']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $written = Carve::writeWithDiagnostics(Opts::document($tree));
        $this->assertCount(2, explode("\n", $written->source));
        $this->assertCount(1, Carve::parse($written->source)->children);
    }

    public function testC2N096ADefinitionOfAnIncludedFileThatTheIncludingFileUsesIsNoUnusedSnippet(): void
    {
        $found = Carve::lint(
            "{{ child.crv }}\n\n{{ \$x }}\n",
            Opts::of(['includes' => self::files(['child.crv' => "{\$x}: X\n\n{\$y}: Y\n"])]),
        );
        $unused = array_values(array_filter($found, static fn (Diagnostic $entry): bool => $entry->code->value === 'unused-snippet'));
        $messages = array_map(static fn (Diagnostic $entry): string => $entry->message, $unused);
        $this->assertSame(['Snippet "$y" is defined but never used.'], $messages);
    }

    public function testC2N095ATransformThatEditsAnAuthoredDefinitionAddsNoSnippetNode(): void
    {
        $edit = new DocumentTransform('edit', static function (Document $view): Document {
            $children = $view->children;
            $definition = $children[0] ?? null;
            if ($definition instanceof SnippetDefinition) {
                $children[0] = $definition->withChildren([new Text('Changed')]);
            }
            $children[] = self::paragraph('end');

            return $view->withChildren($children);
        });
        $edited = Carve::renderWithDocumentTransforms("{\$x}: Hello\n\nA\n", [$edit], Opts::of(['strictLosses' => true]));
        $this->assertSame([], self::codes($edited->diagnostics));
        $add = self::addDefinition('y');
        $added = Carve::renderWithDocumentTransforms("{\$x}: Hello\n\nA\n", [$add]);
        $this->assertSame(['snippet-unexpanded-transform'], self::codes($added->diagnostics));
    }

    public function testC2N095ADefinitionATransformAddsEntersNoRegistrySoItReportsNoDuplicate(): void
    {
        $result = Carve::renderWithDocumentTransforms("{\$x}: Hello\n\nA\n", [self::addDefinition('x')]);
        $this->assertSame(['snippet-unexpanded-transform'], self::codes($result->diagnostics));
    }

    public function testC2N092EachCopyHasAttributesOfItsOwn(): void
    {
        $html = Carve::render("{\$x .a}: Hi\n\n{{ \$x }}\n\n{{ \$x }}\n");
        $this->assertSame("<p class=\"a\">Hi</p>\n<p class=\"a\">Hi</p>", $html);
    }

    public function testC2H215ALinkThatHoldsAUseIsNoLoneElement(): void
    {
        $html = Carve::render(
            "{\$n}: x[^f]\n\n{\$l}: [a {{ \$n }}](/u)\n\nB {{ \$l }}\n\n[^f]: F\n",
            Opts::of(['roundtrip' => true]),
        );
        $this->assertStringContainsString('<span data-carve-snippet="1:inline:$l"><a href="/u">', $html);
    }

    public function testC2N090AcrossFilesTheLosingDefinitionReportsDuplicateSnippetAndNoUnusedHint(): void
    {
        $found = Carve::lint("{\$x}: A\n\n{{ c.crv }}\n", Opts::of(['includes' => self::files(['c.crv' => "{\$x}: B\n"])]));
        $this->assertSame(
            [['unused-snippet', null], ['duplicate-snippet', 'c.crv']],
            array_map(static fn (Diagnostic $entry): array => [$entry->code->value, $entry->file], $found),
        );
    }

    public function testC2N020ASectionIncludeDoesNotLintPastItsSectionForAnAppendedDefinition(): void
    {
        $files = self::files(['s.crv' => "# Pick\n\nP\n\n# Else\n\n> {\$v}:x\n\n{\$w}: W\n"]);
        $found = Carve::lint("{{ s.crv#Pick }}\n", Opts::of(['includes' => $files]));
        $this->assertSame([], array_values(array_filter($found, static fn (Diagnostic $entry): bool => $entry->file === 's.crv')));
    }

    public function testC2N095ADefinitionAnIncludeBringsIsTheTransformsOwnInput(): void
    {
        $result = Carve::renderWithDocumentTransforms(
            "{{ d.crv }}\n",
            [self::append('e')],
            Opts::of(['includes' => self::files(['d.crv' => "{\$x}: Hi\n"]), 'strictLosses' => true]),
        );
        $this->assertSame(['<p>e</p>', []], [$result->html, self::codes($result->diagnostics)]);
    }

    public function testC2N096AFileIncludedTwiceKeepsTheUnusedHintOfItsWinningDefinition(): void
    {
        $codes = self::codes(Carve::lint("{{ c.crv }}\n\n{{ c.crv }}\n", Opts::of(['includes' => self::files(['c.crv' => "{\$x}: X\n"])])));
        sort($codes);
        $this->assertSame(['duplicate-snippet', 'unused-snippet'], $codes);
    }

    public function testC2N092AfterATransformACopyStillResolvesInTheScopesAroundItsFile(): void
    {
        $includes = self::files(['a.crv' => "[k]: /from-a\n\n{{ b.crv }}\n", 'b.crv' => "{\$s}: [x][k]\n"]);
        $result = Carve::renderWithDocumentTransforms(
            "{{ a.crv }}\n\n{{ \$s }}\n",
            [self::append('e')],
            Opts::of(['includes' => $includes]),
        );
        $this->assertSame("<p><a href=\"/from-a\">x</a></p>\n<p>e</p>", $result->html);
    }

    public function testC2N091AUseAddedToAParsedTreeExpands(): void
    {
        $tree = Carve::parse("{\$x}: X\n\nP\n");
        $tree = $tree->withChildren([...$tree->children, new SnippetUse('x', SnippetMode::Block)]);
        $this->assertSame("<p>P</p>\n<p>X</p>", Carve::render($tree));
    }

    public function testC2A221ABlockUseInATitleIsRefused(): void
    {
        // C2-A-221: the schema refuses the wrong mode per list (refused tree snippet-use-mode-mismatch, carve#7372).
        $this->expectExceptionMessage(' at /children/0/title/0');
        TreeReader::read('{"type":"document","astVersion":"3.0","children":[{"type":"admonition","kind":"note",'
            . '"title":[{"type":"snippet_use","name":"v","mode":"block"}],"children":[]}]}');
    }

    public function testC2A221AUseWhoseModeDoesNotMatchItsListIsRefused(): void
    {
        $this->expectExceptionMessage(' at /children/0');
        TreeReader::read('{"type":"document","astVersion":"3.0","children":[{"type":"snippet_use","name":"v","mode":"inline"}]}');
    }

    public function testC2H214TheParagraphOfABlockUseCarriesTheLineOfTheUse(): void
    {
        $lines = ['sourceLines' => true];
        $this->assertSame(
            "<p data-source-line=\"3\">A <span class=\"c\">1</span>.</p>\n<p class=\"c\" data-source-line=\"5\">1</p>\n"
            . '<p data-source-line="7">{{ $nope }}</p>',
            Carve::render("{\$v .c}: 1\n\nA {{ \$v }}.\n\n{{ \$v }}\n\n{{ \$nope }}\n", Opts::of($lines)),
        );
        $this->assertSame(
            "<blockquote data-source-line=\"3\"><p data-source-line=\"3\">1</p></blockquote>\n<ul data-source-line=\"5\">\n"
            . "  <li data-source-line=\"5\">a\n    <p data-source-line=\"7\">1</p>\n  </li>\n</ul>",
            Carve::render("{\$v}: 1\n\n> {{ \$v }}\n\n- a\n\n  {{ \$v }}\n", Opts::of($lines)),
        );
        $this->assertSame(
            '<p data-source-line="4">1</p>',
            Carve::render("{\$b}: {{ \$v }}\n{\$v}: 1\n\n{{ \$b }}\n", Opts::of($lines)),
        );
        $this->assertSame(
            "<template data-carve-snippets>{\$v}: 1</template>\n<p data-carve-snippet=\"1:block:\$v\" data-source-line=\"3\">1</p>",
            Carve::render("{\$v}: 1\n\n{{ \$v }}\n", Opts::of($lines + ['roundtrip' => true])),
        );
        $this->assertSame(
            '<p class="k" data-carve-snippet="1:block:$v" data-source-line="3">1</p>',
            explode(
                "\n",
                Carve::render("{\$v data-source-line=\"99\" .k}: 1\n\n{{ \$v }}\n", Opts::of($lines + ['roundtrip' => true])),
            )[1],
        );
        // The line counts in the file of the use, not in the include that defines the snippet.
        $includes = self::files(['a.crv' => "\n\n\n\n\n{\$v}: X\n\n{{ \$v }}\n"]);
        $this->assertSame(
            "<p data-source-line=\"8\">X</p>\n<p data-source-line=\"4\">X</p>",
            Carve::render("{{ a.crv }}\n\n\n{{ \$v }}\n", Opts::of($lines + ['includes' => $includes])),
        );
    }

    /**
     * @param array<string, string> $files
     *
     * @return \Closure(array<string, mixed>): array<string, string>
     */
    private static function files(array $files): Closure
    {
        return static fn (array $request): array => isset($files[$request['path']])
            ? ['text' => $files[$request['path']], 'id' => $request['path']] : ['error' => 'not-found'];
    }

    private static function paragraph(string $text): Paragraph
    {
        return new Paragraph([new Text($text)]);
    }

    private static function append(string $text = 'end'): DocumentTransform
    {
        return new DocumentTransform(
            'append',
            static fn (Document $view): Document => $view->withChildren([...$view->children, self::paragraph($text)]),
        );
    }

    private static function addDefinition(string $name): DocumentTransform
    {
        return new DocumentTransform(
            'add',
            static fn (Document $view): Document => $view->withChildren([
                ...$view->children,
                new SnippetDefinition($name, [new Text('Y')]),
            ]),
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function attributeLinesAboveABlockUse(): array
    {
        return [
            'inside a div' => [
                "{\$v}: X\n\n::: d\n{.k}\n{{ \$v }}\n:::\n",
                "<div class=\"d\">\n  <p>{.k}</p>\n  <p>X</p>\n</div>",
                "{\$v}: X\n\n::: d\n{.k}\n\n{{ \$v }}\n:::\n",
            ],
            'an id line' => [
                "{\$v}: X\n\n{#i}\n{{ \$v }}\n",
                "<p>{#i}</p>\n<p>X</p>",
                "{\$v}: X\n\n{#i}\n\n{{ \$v }}\n",
            ],
            'stacked lines' => [
                "{\$v}: X\n\n{.k}\n{:en}\n{{ \$v }}\n",
                "<p>{.k}\n{:en}</p>\n<p>X</p>",
                "{\$v}: X\n\n{.k}\n{:en}\n\n{{ \$v }}\n",
            ],
            'a list item holding a use still takes it' => [
                "{\$v}: X\n\n{.k}\n- {{ \$v }}\n",
                "<ul class=\"k\">\n  <li>X</li>\n</ul>",
                "{\$v}: X\n\n{.k}\n- {{ \$v }}\n",
            ],
            'a paragraph opening with a use still takes it' => [
                "{\$v}: X\n\n{.k}\n{{ \$v }} t\n",
                '<p class="k">X t</p>',
                "{\$v}: X\n\n{.k}\n{{ \$v }} t\n",
            ],
        ];
    }

    /**
     * carve#6896: a block use takes no attribute line (C2-B-096); the line stays a paragraph (C2-B-092).
     *
     * @param string $source
     * @param string $html
     * @param string $formatted
     *
     * @return void
     */
    #[DataProvider('attributeLinesAboveABlockUse')]
    public function testC2B096ABlockUseTakesNoAttributeLine(string $source, string $html, string $formatted): void
    {
        $this->assertSame($html, Carve::render($source));
        $this->assertSame($formatted, Carve::format($source));
        $this->assertSame($html, Carve::render($formatted));
        $json = Carve::encodeTree(Carve::parse($source));
        $this->assertSame($json, Carve::encodeTree(Carve::decodeTree($json)));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function codes(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $entry): string => $entry->code->value, $diagnostics);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function includedInContainers(): iterable
    {
        foreach (
            [
                '- {{ a }}',
                '> {{ a }}',
                ":: T\n: {{ a }}",
                '- [ ] {{ a }}',
                '> - {{ a }}',
                "::: note\n{{ a }}\n:::",
                '[^n]: {{ a }}',
            ] as $block
        ) {
            yield $block => [$block . "\n\nEnd\n", '{$v}: *a* b'];
        }

        yield 'one run in tree order' => [
            "- {{ two }}\n- {{ a }}\n\n{\$x}: 4\n\nEnd\n",
            "{\$v}: 1\n\n{\$w}: 2\n\n{\$v}: *a* b\n\n{\$x}: 4",
        ];

        yield 'an include in an include' => ["> {{ text }}\n\nEnd\n", "{\$v}: 3\n\n{\$v}: *a* b"];
        yield 'an extension and its fallback' => ["::: details \"T\"\n{{ a }}\n:::\n\nEnd\n", '{$v}: *a* b'];
    }

    /**
     * C2-H-216, C2-H-187: the definitions of an include in a container stand in a template behind the outermost block.
     */
    #[DataProvider('includedInContainers')]
    public function testDefinitionsOfAnIncludeInAContainer(string $source, string $run): void
    {
        $files = [
            'a' => "{\$v}: *a* b\n",
            'two' => "{\$v}: 1\n\n{\$w}: 2\n",
            'text' => "Text {{ \$v }}\n\n{\$v}: 3\n\n{{ a }}\n",
        ];
        $resolver = static fn (array $request): array => ['id' => $request['path'], 'text' => $files[$request['path']]];
        $options = [
            'roundtrip' => true,
            'extensions' => [Details::bundle()],
            'includes' => ['resolver' => $resolver],
        ];
        $template = '<template data-carve-snippets data-carve-snippet-scope="include">' . $run . "</template>\n<p>End</p>";
        foreach ([Engine::render($source, $options), Engine::renderWithDiagnostics($source, $options)->html] as $html) {
            self::assertStringContainsString($template, $html);
            self::assertSame(1, substr_count($html, '<template'));
        }
        self::assertStringNotContainsString('data-carve-snippet-scope', Engine::render($source, ['profile' => 'minimal'] + $options));
        self::assertStringNotContainsString('<template', Engine::render($source, ['roundtrip' => false] + $options));
    }

    public function testC2H214TheLanguageOfADefinitionGoesOnTheElementAroundEachCopy(): void
    {
        $source = "{\$n :de}: Hallo\n\n{\$b .badge :fr}: *Salut*\n\nA {{ \$n }} {{ \$b }}.\n\n{{ \$n }}\n";
        $expected = '<p>A <span lang="de">Hallo</span> <span class="badge" lang="fr"><strong>Salut</strong></span>.</p>'
            . "\n" . '<p lang="de">Hallo</p>';
        $type = '"type":"snippet_definition"';
        $tree = str_replace($type, $type . ',"dir":"rtl"', Carve::encodeTree(Carve::parse($source)));

        $this->assertSame($expected, Carve::render($source));
        $this->assertSame(
            str_replace(['lang="de"', 'lang="fr"'], ['lang="de" dir="rtl"', 'lang="fr" dir="rtl"'], $expected),
            Carve::render(Carve::decodeTree($tree)),
        );
    }
}
