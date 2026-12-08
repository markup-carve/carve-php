<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use Closure;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Expander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Named snippets beyond the clause cases (carve#6395), as carve-js `test/snippets.test.ts` pins them.
 */
final class SnippetsTest extends TestCase
{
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
                Engine::lint($source, $options),
                static fn (Diagnostic $entry): bool => $entry->code === 'snippet-in-heading-id',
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
            Engine::lint($source),
            static fn (Diagnostic $entry): bool => $entry->code === 'snippet-in-heading-id',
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
        $tree = json_decode(Engine::toJson('{$x title="a}b"}{.foo}: Hi'), true);
        $this->assertSame(['classes' => ['foo'], 'keyValues' => [['title', 'a}b']]], $tree['children'][0]['attrs']);
    }

    public function testC2B236AnIdInAnyAttributeLineAboveRefusesTheDefinition(): void
    {
        $source = "{#i}\n{.k}\n{\$v .c}: X\n";
        $tree = json_decode(Engine::toJson($source), true);
        $this->assertSame('paragraph', $tree['children'][0]['type']);
        $found = array_filter(Engine::lint($source), static fn (Diagnostic $entry): bool => str_starts_with($entry->code, 'snippet'));
        $this->assertSame([['snippet-definition-id', 10, 18]], array_map(
            static fn (Diagnostic $entry): array => [$entry->code, $entry->range?->startOffset, $entry->range?->endOffset],
            array_values($found),
        ));
    }

    public function testC2B236AMarkerIdUnderAnAttributeLineIsReportedAtTheMarker(): void
    {
        $this->assertSame([['snippet-definition-id', 5, 13]], array_map(
            static fn (Diagnostic $entry): array => [$entry->code, $entry->range?->startOffset, $entry->range?->endOffset],
            Engine::lint("{.k}\n{\$v #x}: a\n"),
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
        $this->assertSame($source, Engine::format($source));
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
        $this->assertSame($source, Engine::format($source));
    }

    public function testC2H215ATransformThatChangesTheViewKeepsTheCarriersOfTheUses(): void
    {
        $result = Engine::renderWithDocumentTransforms(
            "{\$x}: Hello\n\n{{ \$x }}\n",
            [self::append()],
            ['roundtrip' => true],
        );
        $this->assertStringContainsString('<p data-carve-snippet="1:block:$x">Hello</p>', $result->html);
        $this->assertStringContainsString('<p>end</p>', $result->html);
    }

    public function testC2N090TheDefinitionsOfAnIncludeInsideAContainerJoinTheRegistry(): void
    {
        $result = Engine::renderWithDiagnostics(
            "- {{ a.crv }}\n\n{{ \$v }}\n",
            ['includes' => self::files(['a.crv' => "{\$v}: X\n"])],
        );
        $this->assertStringContainsString('<p>X</p>', $result->html);
        $this->assertSame([], self::codes($result->diagnostics));
    }

    public function testC2H215ACopyThatRendersAsOneLinkCarriesTheCarriersOnItsAnchor(): void
    {
        $this->assertStringContainsString(
            '<a href="/u" data-carve-snippet="1:inline:$v">x</a>',
            Engine::render("{\$v}: [x](/u)\n\nA {{ \$v }}\n", ['roundtrip' => true]),
        );
        $this->assertStringContainsString(
            '<span data-carve-snippet="1:inline:$v">[x][k]</span>',
            Engine::render("{\$v}: [x][k]\n\nA {{ \$v }}\n", ['roundtrip' => true]),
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
        $this->assertStringContainsString($html, Engine::render($source));
        $this->assertStringContainsString($html, Engine::renderWithDiagnostics($source)->html);
    }

    public function testC2N090ADuplicateDefinitionWithNoUseInTheDocumentIsReported(): void
    {
        $this->assertSame(['duplicate-snippet'], self::codes(Engine::parseWithDiagnostics("{\$x}: A\n{\$x}: B\n")->diagnostics));
    }

    public function testC2N091TheRenderExpandsItsOwnCopyAndTheParsedTreeKeepsItsUses(): void
    {
        $parsed = Engine::parse("{\$x}: Hello\n\n{{ \$x }}\n");
        $this->assertSame('<p>Hello</p>', Engine::render($parsed));
        $types = array_map(static fn (Node $node): string => $node->type, $parsed->children ?? []);
        $this->assertSame(['snippet_definition', 'snippet_use'], $types);
    }

    public function testC2N095AnAuthoredDefinitionWithNoUseIsNoTransformFinding(): void
    {
        foreach (["{\$x}: Hello\n\nA\n", "{\$x}: [l][k]\n\n[k]: /u\n\n{{ \$x }}\n"] as $source) {
            $result = Engine::renderWithDocumentTransforms($source, [self::append()], ['strictLosses' => true]);
            $this->assertSame([], self::codes($result->diagnostics), $source);
        }
    }

    public function testC2H215ALoneLinkInsideLinkTextPutsTheCarriersOnASpan(): void
    {
        $result = Engine::renderWithDiagnostics(
            "*[A]: Long\n\n{\$x}: [A](/inner)\n\n[{{ \$x }}](/outer)\n",
            ['roundtrip' => true],
        );
        $this->assertStringContainsString('<span data-carve-snippet="1:inline:$x"><abbr title="Long">A</abbr></span>', $result->html);
        $this->assertStringContainsString('<template data-carve-snippets>{$x}: [A](/inner)</template>', $result->html);
        $this->assertSame([], self::codes($result->diagnostics));
    }

    public function testC2H215AuthoredCarriersAreDroppedAndAMovedInlineNoteCarriesItsMark(): void
    {
        $authored = Engine::renderWithDiagnostics("{data-carve-snippet=\"1:inline:\$z\"}\nP\n", ['roundtrip' => true]);
        $this->assertSame('<p>P</p>', $authored->html);
        $this->assertSame(['carrier-attribute-dropped'], self::codes($authored->diagnostics));
        $this->assertStringContainsString(
            'data-carve-snippet-mark="1"',
            Engine::render("{\$s}: x^[note]\n\n[Go {{ \$s }}](/u)\n", ['roundtrip' => true]),
        );
    }

    public function testC2N094AKeyOfAKeyValueAttributeCountsWithItsValue(): void
    {
        // Two nodes, 64, and `text`, `X`, `paragraph`, `foo` and `v`, 18: 82 bytes.
        $source = "{\$x foo=v}: X\n\n{{ \$x }}\n";
        Expander::$testLimits = ['derivedTextBytes' => 82];
        $this->assertSame('<p foo="v">X</p>', Engine::render($source));
        Expander::$testLimits = ['derivedTextBytes' => 81];
        $this->assertSame(['derived-text-budget'], self::codes(Engine::renderWithDiagnostics($source)->diagnostics));
    }

    public function testC2N092ACopyUsedBeforeANestedIncludeResolvesInTheScopesAroundItsFile(): void
    {
        $includes = self::files(['a.crv' => "[k]: /from-a\n\n{{ b.crv }}\n", 'b.crv' => "{\$s}: [x][k]\n"]);
        $this->assertSame(
            '<p><a href="/from-a">x</a></p>',
            Engine::render("{{ \$s }}\n\n{{ a.crv }}\n", ['includes' => $includes]),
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
        $this->assertSame('<p>{{ $x }}</p>', Engine::render($tree));
        Expander::$testLimits = ['snippetNodes' => 3];
        $this->assertSame('<p><span>X</span></p>', Engine::render($tree));
    }

    public function testC2N093ARefusedUseKeepsItsFindingThroughADocumentTransform(): void
    {
        $noop = new DocumentTransform('noop', new EngineViewTransform(static fn (Node $view): Node => $view));
        $fresh = new DocumentTransform('fresh', new EngineViewTransform(static function (Node $view): Node {
            $copy = new Node('document', $view->children);
            $copy->f = $view->f;

            return $copy;
        }));
        foreach ([$noop, $fresh] as $transform) {
            $result = Engine::renderWithDocumentTransforms("A {{ \$missing }}\n", [$transform]);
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
        $written = Engine::writeWithDiagnostics($tree);
        $this->assertSame("{\$x}: /a b/\n", $written->source);
        $this->assertCount(1, Engine::parse($written->source)->children ?? []);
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
        $written = Engine::writeWithDiagnostics($tree);
        $this->assertCount(2, explode("\n", $written->source));
        $this->assertCount(1, Engine::parse($written->source)->children ?? []);
    }

    public function testC2N096ADefinitionOfAnIncludedFileThatTheIncludingFileUsesIsNoUnusedSnippet(): void
    {
        $found = Engine::lint(
            "{{ child.crv }}\n\n{{ \$x }}\n",
            ['includes' => self::files(['child.crv' => "{\$x}: X\n\n{\$y}: Y\n"])],
        );
        $unused = array_values(array_filter($found, static fn (Diagnostic $entry): bool => $entry->code === 'unused-snippet'));
        $messages = array_map(static fn (Diagnostic $entry): string => $entry->message, $unused);
        $this->assertSame(['Snippet "$y" is defined but never used.'], $messages);
    }

    public function testC2N095ATransformThatEditsAnAuthoredDefinitionAddsNoSnippetNode(): void
    {
        $edit = new DocumentTransform('edit', new EngineViewTransform(static function (Node $view): Node {
            $definition = $view->children[0] ?? null;
            if ($definition !== null && $definition->type === 'snippet_definition') {
                $text = new Node('text');
                $text->f['value'] = 'Changed';
                $definition->children = [$text];
            }
            $view->children[] = self::paragraph('end');

            return $view;
        }));
        $edited = Engine::renderWithDocumentTransforms("{\$x}: Hello\n\nA\n", [$edit], ['strictLosses' => true]);
        $this->assertSame([], self::codes($edited->diagnostics));
        $add = self::addDefinition('y');
        $added = Engine::renderWithDocumentTransforms("{\$x}: Hello\n\nA\n", [$add]);
        $this->assertSame(['snippet-unexpanded-transform'], self::codes($added->diagnostics));
    }

    public function testC2N095ADefinitionATransformAddsEntersNoRegistrySoItReportsNoDuplicate(): void
    {
        $result = Engine::renderWithDocumentTransforms("{\$x}: Hello\n\nA\n", [self::addDefinition('x')]);
        $this->assertSame(['snippet-unexpanded-transform'], self::codes($result->diagnostics));
    }

    public function testC2N092EachCopyHasAttributesOfItsOwn(): void
    {
        $html = Engine::render("{\$x .a}: Hi\n\n{{ \$x }}\n\n{{ \$x }}\n");
        $this->assertSame("<p class=\"a\">Hi</p>\n<p class=\"a\">Hi</p>", $html);
    }

    public function testC2H215ALinkThatHoldsAUseIsNoLoneElement(): void
    {
        $html = Engine::render(
            "{\$n}: x[^f]\n\n{\$l}: [a {{ \$n }}](/u)\n\nB {{ \$l }}\n\n[^f]: F\n",
            ['roundtrip' => true],
        );
        $this->assertStringContainsString('<span data-carve-snippet="1:inline:$l"><a href="/u">', $html);
    }

    public function testC2N090AcrossFilesTheLosingDefinitionReportsDuplicateSnippetAndNoUnusedHint(): void
    {
        $found = Engine::lint("{\$x}: A\n\n{{ c.crv }}\n", ['includes' => self::files(['c.crv' => "{\$x}: B\n"])]);
        $this->assertSame(
            [['unused-snippet', null], ['duplicate-snippet', 'c.crv']],
            array_map(static fn (Diagnostic $entry): array => [$entry->code, $entry->file], $found),
        );
    }

    public function testC2N020ASectionIncludeDoesNotLintPastItsSectionForAnAppendedDefinition(): void
    {
        $files = self::files(['s.crv' => "# Pick\n\nP\n\n# Else\n\n> {\$v}:x\n\n{\$w}: W\n"]);
        $found = Engine::lint("{{ s.crv#Pick }}\n", ['includes' => $files]);
        $this->assertSame([], array_values(array_filter($found, static fn (Diagnostic $entry): bool => $entry->file === 's.crv')));
    }

    public function testC2N095ADefinitionAnIncludeBringsIsTheTransformsOwnInput(): void
    {
        $result = Engine::renderWithDocumentTransforms(
            "{{ d.crv }}\n",
            [self::append('e')],
            ['includes' => self::files(['d.crv' => "{\$x}: Hi\n"]), 'strictLosses' => true],
        );
        $this->assertSame(['<p>e</p>', []], [$result->html, self::codes($result->diagnostics)]);
    }

    public function testC2N096AFileIncludedTwiceKeepsTheUnusedHintOfItsWinningDefinition(): void
    {
        $codes = self::codes(Engine::lint("{{ c.crv }}\n\n{{ c.crv }}\n", ['includes' => self::files(['c.crv' => "{\$x}: X\n"])]));
        sort($codes);
        $this->assertSame(['duplicate-snippet', 'unused-snippet'], $codes);
    }

    public function testC2N092AfterATransformACopyStillResolvesInTheScopesAroundItsFile(): void
    {
        $includes = self::files(['a.crv' => "[k]: /from-a\n\n{{ b.crv }}\n", 'b.crv' => "{\$s}: [x][k]\n"]);
        $result = Engine::renderWithDocumentTransforms(
            "{{ a.crv }}\n\n{{ \$s }}\n",
            [self::append('e')],
            ['includes' => $includes],
        );
        $this->assertSame("<p><a href=\"/from-a\">x</a></p>\n<p>e</p>", $result->html);
    }

    public function testC2N091AUseAddedToAParsedTreeExpands(): void
    {
        $tree = Engine::parse("{\$x}: X\n\nP\n");
        $use = new Node('snippet_use');
        $use->f = ['name' => 'x', 'mode' => 'block'];
        $tree->children[] = $use;
        $this->assertSame("<p>P</p>\n<p>X</p>", Engine::render($tree));
    }

    public function testC2A221ABlockUseInATitleIsRefused(): void
    {
        // C2-A-221: the schema refuses the wrong mode per list (refused tree snippet-use-mode-mismatch, carve#7372).
        $this->expectExceptionMessage('schema at /children/0/title/0');
        TreeReader::read('{"type":"document","astVersion":"3.0","children":[{"type":"admonition","kind":"note",'
            . '"title":[{"type":"snippet_use","name":"v","mode":"block"}],"children":[]}]}');
    }

    public function testC2A221AUseWhoseModeDoesNotMatchItsListIsRefused(): void
    {
        $this->expectExceptionMessage('schema at /children/0');
        TreeReader::read('{"type":"document","astVersion":"3.0","children":[{"type":"snippet_use","name":"v","mode":"inline"}]}');
    }

    public function testC2H214TheParagraphOfABlockUseCarriesTheLineOfTheUse(): void
    {
        $lines = ['sourceLines' => true];
        $this->assertSame(
            "<p data-source-line=\"3\">A <span class=\"c\">1</span>.</p>\n<p class=\"c\" data-source-line=\"5\">1</p>\n"
            . '<p data-source-line="7">{{ $nope }}</p>',
            Engine::render("{\$v .c}: 1\n\nA {{ \$v }}.\n\n{{ \$v }}\n\n{{ \$nope }}\n", $lines),
        );
        $this->assertSame(
            "<blockquote data-source-line=\"3\"><p data-source-line=\"3\">1</p></blockquote>\n<ul data-source-line=\"5\">\n"
            . "  <li data-source-line=\"5\">a\n    <p data-source-line=\"7\">1</p>\n  </li>\n</ul>",
            Engine::render("{\$v}: 1\n\n> {{ \$v }}\n\n- a\n\n  {{ \$v }}\n", $lines),
        );
        $this->assertSame(
            '<p data-source-line="4">1</p>',
            Engine::render("{\$b}: {{ \$v }}\n{\$v}: 1\n\n{{ \$b }}\n", $lines),
        );
        $this->assertSame(
            "<template data-carve-snippets>{\$v}: 1</template>\n<p data-carve-snippet=\"1:block:\$v\" data-source-line=\"3\">1</p>",
            Engine::render("{\$v}: 1\n\n{{ \$v }}\n", $lines + ['roundtrip' => true]),
        );
        $this->assertSame(
            '<p class="k" data-carve-snippet="1:block:$v" data-source-line="3">1</p>',
            explode(
                "\n",
                Engine::render("{\$v data-source-line=\"99\" .k}: 1\n\n{{ \$v }}\n", $lines + ['roundtrip' => true]),
            )[1],
        );
        // The line counts in the file of the use, not in the include that defines the snippet.
        $includes = self::files(['a.crv' => "\n\n\n\n\n{\$v}: X\n\n{{ \$v }}\n"]);
        $this->assertSame(
            "<p data-source-line=\"8\">X</p>\n<p data-source-line=\"4\">X</p>",
            Engine::render("{{ a.crv }}\n\n\n{{ \$v }}\n", $lines + ['includes' => $includes]),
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
            ? ['text' => $files[$request['path']], 'id' => $request['path']] : ['error' => 'not_found'];
    }

    private static function paragraph(string $text): Node
    {
        $value = new Node('text');
        $value->f['value'] = $text;

        return new Node('paragraph', [$value]);
    }

    private static function append(string $text = 'end'): DocumentTransform
    {
        return new DocumentTransform('append', new EngineViewTransform(static function (Node $view) use ($text): Node {
            $view->children[] = self::paragraph($text);

            return $view;
        }));
    }

    private static function addDefinition(string $name): DocumentTransform
    {
        return new DocumentTransform('add', new EngineViewTransform(static function (Node $view) use ($name): Node {
            $text = new Node('text');
            $text->f['value'] = 'Y';
            $definition = new Node('snippet_definition', [$text]);
            $definition->f['name'] = $name;
            $view->children[] = $definition;

            return $view;
        }));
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
        $this->assertSame($html, Engine::toHtml($source));
        $this->assertSame($formatted, Engine::format($source));
        $this->assertSame($html, Engine::toHtml($formatted));
        $json = Engine::toJson($source);
        $this->assertSame($json, Engine::encodeTree(Engine::decodeTree($json)));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function codes(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $entry): string => $entry->code, $diagnostics);
    }
}
