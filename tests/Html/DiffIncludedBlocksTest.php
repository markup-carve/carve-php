<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Generator;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-075: `renderDiff` reads the blocks of an expanded include in its place, so a change in an included file is marked.
 */
final class DiffIncludedBlocksTest extends TestCase
{
    /**
     * @var string
     */
    private const TEXT = '<del class="carve-diff">old</del><ins class="carve-diff">new</ins> text';

    /**
     * The source before, the files before, the source after, the files after, and the diff.
     *
     * @return \Generator<string, array{string, array<string, string>, string, array<string, string>, string}>
     */
    public static function changes(): Generator
    {
        $old = ['f' => "old text\n", 'm' => "mid\n\n{{ f }}\n"];
        $next = ['f' => "new text\n"] + $old;
        $text = self::TEXT;
        $same = [
            'at the top' => ["top\n\n{{ f }}", "<p>top</p>\n<p>$text</p>"],
            'in an include' => ["top\n\n{{ m }}", "<p>top</p>\n<p>mid</p>\n<p>$text</p>"],
            'as the lead of an item' => ["- {{ f }}\n- b", "<ul>\n  <li>$text</li>\n  <li>b</li>\n</ul>"],
            'behind the lead of an item' => ["- a\n\n  {{ f }}", "<ul>\n  <li>a\n    <p>$text</p>\n  </li>\n</ul>"],
            'alone in a quote' => ['> {{ f }}', "<blockquote><p>$text</p></blockquote>"],
            'behind a paragraph of a quote' => [
                "> a\n>\n> {{ f }}",
                "<blockquote>\n  <p>a</p>\n  <p>$text</p>\n</blockquote>",
            ],
            'in a description' => [":: t\n: {{ f }}", "<dl>\n  <dt>t</dt>\n  <dd>\n    <p>$text</p>\n  </dd>\n</dl>"],
        ];
        foreach ($same as $name => [$source, $html]) {
            yield $name => [$source, $old, $source, $next, $html];
        }

        yield 'with a change of the including document' => [
            "top a\n\n{{ f }}", $old, "top b\n\n{{ f }}", $next,
            "<p>top <del class=\"carve-diff\">a</del><ins class=\"carve-diff\">b</ins></p>\n<p>$text</p>",
        ];

        $plain = "<p>top</p>\n<p>same</p>";
        $unchanged = ['f' => "same\n", 'g' => "same\n", 'empty' => ''];

        yield 'another path with the same blocks' => ["top\n\n{{ f }}", $unchanged, "top\n\n{{ g }}", $unchanged, $plain];
        yield 'an include of the blocks that stood there' => ["top\n\nsame", $unchanged, "top\n\n{{ f }}", $unchanged, $plain];
        yield 'an empty expansion' => ["top\n\n{{ empty }}", $unchanged, 'top', $unchanged, '<p>top</p>'];
        yield 'an emptied file' => [
            "top\n\n{{ f }}", $unchanged, "top\n\n{{ f }}", ['f' => ''],
            "<p>top</p>\n<del class=\"carve-diff\">\n  <p>same</p>\n</del>",
        ];

        yield 'only the after side expands' => [
            "top\n\n{{ f }}", [], "top\n\n{{ f }}", $unchanged,
            "<p>top</p>\n<del class=\"carve-diff\">\n  <p>{{ f }}</p>\n</del>\n<ins class=\"carve-diff\">\n  <p>same</p>\n</ins>",
        ];

        yield 'only the before side expands' => [
            "top\n\n{{ f }}", $unchanged, "top\n\n{{ f }}", [],
            "<p>top</p>\n<del class=\"carve-diff\">\n  <p>same</p>\n</del>\n<ins class=\"carve-diff\">\n  <p>{{ f }}</p>\n</ins>",
        ];

        yield 'an emptied expansion against a directive' => [
            "top\n\n{{ empty }}", $unchanged, "top\n\n{{ empty }}", [],
            "<p>top</p>\n<ins class=\"carve-diff\">\n  <p>{{ empty }}</p>\n</ins>",
        ];

        yield 'a snippet definition whose use stands elsewhere' => [
            "x {{ \$v }}\n\n{{ f }}", ['f' => "{\$v}: old\n"], "x {{ \$v }}\n\n{{ f }}", ['f' => "{\$v}: new\n"],
            '<p>x <del class="carve-diff">old</del><ins class="carve-diff">new</ins></p>',
        ];

        yield 'a heading with an id' => [
            "{{ f }}\n\n[](#H-old)", ['f' => "# H old\n\nx\n"], "{{ f }}\n\n[](#H-old)", ['f' => "# H new\n\nx\n"],
            "<section id=\"H-new\">\n  <h1>H <del class=\"carve-diff\">old</del><ins class=\"carve-diff\">new</ins></h1>\n"
                . "  <p>x</p>\n  <p><a href=\"#H-old\"></a></p>\n</section>",
        ];

        $link = '<del class="carve-diff"><a href="/a">x</a></del><ins class="carve-diff"><a href="/b">x</a></ins>';
        $files = ['f' => "[k]: /a\n\n[x][k]\n"];

        yield 'a definition of the included file' => [
            '{{ f }}', $files, '{{ f }}', ['f' => "[k]: /b\n\n[x][k]\n"], "<p>$link</p>",
        ];

        yield 'a definition of a file included in a quote' => [
            "[k]: /main\n\n> a\n>\n> {{ f }}", $files, "[k]: /main\n\n> a\n>\n> {{ f }}", ['f' => "[k]: /b\n\n[x][k]\n"],
            "<blockquote>\n  <p>a</p>\n  <p>$link</p>\n</blockquote>",
        ];

        $kept = '<p>' . $text . ' <a href="/a">x</a></p>';
        $both = ['f' => "[k]: /a\n\nold text [x][k]\n"];
        foreach (['- {{ f }}', '> {{ f }}', ":: t\n: {{ f }}", '> - {{ m }}'] as $source) {
            $html = match ($source) {
                '- {{ f }}' => "<ul>\n  <li>" . substr($kept, 3, -4) . "</li>\n</ul>",
                '> {{ f }}' => "<blockquote>\n  " . $kept . "\n</blockquote>",
                '> - {{ m }}' => "<blockquote>\n  <ul>\n    <li>mid\n      " . $kept . "\n    </li>\n  </ul>\n</blockquote>",
                default => "<dl>\n  <dt>t</dt>\n  <dd>\n    " . $kept . "\n  </dd>\n</dl>",
            };

            yield 'a kept definition of its file, ' . $source => [
                "[k]: /main\n\n" . $source, $both + $old, "[k]: /main\n\n" . $source,
                ['f' => "[k]: /a\n\nnew text [x][k]\n"] + $old, $html,
            ];
        }
    }

    /**
     * @param string $before
     * @param array<string, string> $beforeFiles
     * @param string $after
     * @param array<string, string> $afterFiles
     * @param string $expected
     */
    #[DataProvider('changes')]
    public function testAChangeOfTheIncludedBlocks(
        string $before,
        array $beforeFiles,
        string $after,
        array $afterFiles,
        string $expected,
    ): void {
        $old = $this->parse($before, $beforeFiles);
        $next = $this->parse($after, $afterFiles);
        foreach ([RenderProfile::Full, RenderProfile::Article] as $profile) {
            self::assertSame($expected, Carve::renderDiff($old, $next, $this->options(false, $profile)));
            self::assertSame($expected, Carve::renderDiff($old, $next, $this->options(true, $profile)));
            self::assertSame($expected, Carve::renderDiff(
                Carve::decodeTree(Carve::encodeTree($old)),
                Carve::decodeTree(Carve::encodeTree($next)),
                $this->options(false, $profile),
            ));
        }
        self::assertSame(
            Carve::render($next, $this->options(false)),
            Carve::renderDiff($next, $this->parse($after, $afterFiles), $this->options(false)),
        );
    }

    public function testAChangedNoteMarksTheSection(): void
    {
        $source = "a[^1]\n\n[^1]: n\n\n  {{ f }}";
        [$old, $next] = [$this->parse($source, ['f' => "old\n"]), $this->parse($source, ['f' => "new\n"])];
        foreach ([false, true] as $transform) {
            $html = Carve::renderDiff($old, $next, $this->options($transform));
            self::assertSame(1, substr_count($html, '<del class="carve-diff">'), $html);
            self::assertMatchesRegularExpression('~<del class="carve-diff">\s*<section.*old.*</del>\s*<ins.*new~s', $html);
        }
    }

    public function testAProfileThatWritesTheDirectiveHasNoMark(): void
    {
        $source = "top\n\n{{ f }}";
        [$old, $next] = [$this->parse($source, ['f' => "old\n"]), $this->parse($source, ['f' => "new\n"])];
        foreach ([RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            foreach ([false, true] as $transform) {
                self::assertSame("<p>top</p>\n<p>{{ f }}</p>", Carve::renderDiff($old, $next, $this->options($transform, $profile)));
            }
        }
    }

    public function testAProfileMarksTheUseOfASnippetOfTheFile(): void
    {
        $source = "x {{ \$v }}\n\n{{ f }}";
        [$old, $next] = [$this->parse($source, ['f' => "{\$v}: old\n"]), $this->parse($source, ['f' => "{\$v}: new\n"])];
        foreach ([RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            foreach ([false, true] as $transform) {
                self::assertSame(
                    "<p>x <del class=\"carve-diff\">old</del><ins class=\"carve-diff\">new</ins></p>\n<p>{{ f }}</p>",
                    Carve::renderDiff($old, $next, $this->options($transform, $profile)),
                );
            }
        }
    }

    public function testRoundtripMarksTheIncludedBlocks(): void
    {
        $source = "top\n\n{{ f }}";
        [$old, $next] = [$this->parse($source, ['f' => "old text\n"]), $this->parse($source, ['f' => "new text\n"])];
        foreach ([false, true] as $transform) {
            self::assertSame(
                "<p>top</p>\n<p>" . self::TEXT . '</p>',
                Carve::renderDiff($old, $next, $this->options($transform, roundtrip: true)),
            );
        }
    }

    public function testAnIncludedBlockTheProfileDegradesIsComparedAsItsText(): void
    {
        $files = static fn (string $word): array => ['f' => "```=html\n<b>$word</b>\n```\n"];
        $text = '<p>&lt;b&gt;<del class="carve-diff">old</del><ins class="carve-diff">new</ins>&lt;/b&gt;</p>';
        $documents = ["top\n\n{{ f }}" => "<p>top</p>\n" . $text, '> {{ f }}' => '<blockquote>' . $text . '</blockquote>'];
        foreach ($documents as $source => $html) {
            foreach ([false, true] as $transform) {
                self::assertSame($html, Carve::renderDiff(
                    $this->parse($source, $files('old')),
                    $this->parse($source, $files('new')),
                    $this->options($transform, RenderProfile::Article),
                ));
            }
        }
    }

    /**
     * C2-H-133: an unexpanded include is laid out as a paragraph, so it is the lead of an item.
     *
     * @return \Generator<string, array{string, string, string}>
     */
    public static function leads(): Generator
    {
        yield 'kept' => [
            "- {{ f }}\n\n  old", "- {{ f }}\n\n  new",
            "<ul>\n  <li>{{ f }}\n    <p><del class=\"carve-diff\">old</del><ins class=\"carve-diff\">new</ins></p>\n  </li>\n</ul>",
        ];

        yield 'another path' => [
            "- {{ f }}\n\n  a", "- {{ g }}\n\n  a",
            "<ul>\n  <li><ins class=\"carve-diff\">{{ g }}</ins>\n    <del class=\"carve-diff\">\n      <p>{{ f }}</p>\n    </del>\n"
                . "    <p>a</p>\n  </li>\n</ul>",
        ];

        yield 'in a new item' => [
            '- x', "- x\n- {{ f }}", "<ul>\n  <li>x</li>\n  <li><ins class=\"carve-diff\">{{ f }}</ins></li>\n</ul>",
        ];
    }

    #[DataProvider('leads')]
    public function testAnUnexpandedIncludeLeadsAnItem(string $before, string $after, string $expected): void
    {
        foreach ([false, true] as $transform) {
            self::assertSame(
                $expected,
                Carve::renderDiff($this->parse($before, []), $this->parse($after, []), $this->options($transform)),
            );
        }
    }

    public function testALinkThatLeavesTheFileOfItsDefinitionIsMarked(): void
    {
        $html = '<p><del class="carve-diff"><a href="/local">x</a></del><ins class="carve-diff"><a href="/main">x</a></ins></p>';
        $this->assertDiff(
            $html,
            $this->parse("{{ f }}\n\n[k]: /main", ['f' => "[k]: /local\n\n[x][k]\n"]),
            $this->parse("{{ f }}\n\n[x][k]\n\n[k]: /main", ['f' => "[k]: /local\n"]),
        );
    }

    public function testAnImageWithTheDefinitionOfAnotherFileIsMarked(): void
    {
        $image = static fn (string $src): string => "\n      <img src=\"$src\" alt=\"text\">\n    ";
        $this->assertDiff(
            "<ul>\n  <li><p>lead</p>\n    <del class=\"carve-diff\">" . $image('/s') . "</del>\n    <ins class=\"carve-diff\">"
                . $image('/t') . "</ins>\n  </li>\n</ul>",
            $this->parse("- lead\n\n  {{ f }}", ['f' => "[k]: /s\n\n![text][k]\n"]),
            $this->parse("- lead\n\n  {{ g }}", ['g' => "[k]: /t\n\n![text][k]\n"]),
        );
    }

    public function testACommentBeforeAnIncludedLeadWritesNothing(): void
    {
        $source = "- {% c %}\n\n  {{ f }}";
        $this->assertDiff(
            "<ul>\n  <li>" . self::TEXT . "</li>\n</ul>",
            $this->parse($source, ['f' => "old text\n"]),
            $this->parse($source, ['f' => "new text\n"]),
        );
    }

    public function testACellWithAnIncludeIsReplaced(): void
    {
        $cell = function (string $text): Document {
            $tree = json_decode(Carve::encodeTree($this->parse("| a |\n\n{{ f }}", ['f' => $text])), true);
            $tree['children'][0]['children'][0]['children'][0]['children'][0]['children'] = [$tree['children'][1]];
            array_pop($tree['children']);

            return Carve::decodeTree((string)json_encode($tree));
        };
        foreach ([false, true] as $transform) {
            $diff = Carve::renderDiff($cell("a\n\n{% old %}\n"), $cell("a\n\n{% new %}\n"), $this->options($transform));
            self::assertStringNotContainsString('carve-diff', $diff);
        }
        foreach (["{#par}\n%s\n" => '<p id="par">new</p>', "a\n\n%s\n" => '<p>new</p>'] as $text => $html) {
            foreach ([false, true] as $transform) {
                $diff = Carve::renderDiff($cell(sprintf($text, 'old')), $cell(sprintf($text, 'new')), $this->options($transform));
                self::assertStringContainsString($html, $diff);
                self::assertStringContainsString('<p>old</p>', $diff);
            }
        }
    }

    public function testACellThatRendersTheSameHasNoMark(): void
    {
        $cell = function (string $comment): Document {
            $tree = json_decode(Carve::encodeTree($this->parse("| a |\n\nhello\n\n{% $comment %}", [])), true);
            $tree['children'][0]['children'][0]['children'][0]['children'][0]['children'] = array_splice($tree['children'], 1);

            return Carve::decodeTree((string)json_encode($tree));
        };
        foreach ([false, true] as $transform) {
            $diff = Carve::renderDiff($cell('old'), $cell('new'), $this->options($transform));
            self::assertStringContainsString('<p>hello</p>', $diff);
            self::assertStringNotContainsString('carve-diff', $diff);
        }
    }

    public function testACellWithAChangedIdOrRawHtmlIsMarked(): void
    {
        $cell = function (string $text): Document {
            $tree = json_decode(Carve::encodeTree($this->parse("| a |\n\n$text\n\nz", [])), true);
            $tree['children'][0]['children'][0]['children'][0]['children'][0]['children'] = array_splice($tree['children'], 1);

            return Carve::decodeTree((string)json_encode($tree));
        };
        foreach ([["{#old}\nx", "{#new}\nx"], ['`<b>x</b>`{=html}', '\\<b>x\\</b>']] as [$old, $new]) {
            foreach ([false, true] as $transform) {
                $diff = Carve::renderDiff($cell($old), $cell($new), $this->options($transform)->withRawHtml(true));
                self::assertStringContainsString('carve-diff', $diff, $new);
            }
        }
    }

    public function testAnImageAloneKeepsItsLanguageBehindAComment(): void
    {
        $source = "- {%% c %%}\n\n  {:fr}\n  ![alt](/%s)";
        foreach ([false, true] as $transform) {
            $diff = Carve::renderDiff(
                $this->parse(sprintf($source, 'old'), []),
                $this->parse(sprintf($source, 'new'), []),
                $this->options($transform),
            );
            self::assertSame(2, substr_count($diff, 'lang="fr"'), $diff);
        }
    }

    public function testNestedIncludesAreComparedOnce(): void
    {
        $files = static function (string $word): array {
            $out = ['f15' => $word . "\n"];
            for ($at = 0; $at < 15; $at++) {
                $out['f' . $at] = '{{ f' . ($at + 1) . " }}\n";
            }

            return $out;
        };
        $this->assertDiff(
            '<p>' . self::TEXT . '</p>',
            $this->parse('{{ f0 }}', $files('old text')),
            $this->parse('{{ f0 }}', $files('new text')),
        );
    }

    public function testDeepIncludesAreCompared(): void
    {
        foreach ([198, 199, 200] as $depth) {
            $source = str_repeat('> ', $depth) . '{{ f }}';
            [$old, $next] = [$this->parse($source, ['f' => "old text\n"]), $this->parse($source, ['f' => "new text\n"])];
            self::assertStringContainsString(self::TEXT, Carve::renderDiff($old, $next));
        }
        $files = static function (string $word): array {
            $out = [];
            for ($at = 0; $at < 3; $at++) {
                $out['f' . $at] = str_repeat('> ', 100) . ($at === 2 ? $word : '{{ f' . ($at + 1) . ' }}') . "\n";
            }

            return $out;
        };
        $html = Carve::renderDiff($this->parse('{{ f0 }}', $files('old')), $this->parse('{{ f0 }}', $files('new')));
        self::assertStringContainsString('old', $html);
        self::assertStringContainsString('new', $html);
    }

    public function testTheSnippetTemplateOfAFileIsThatOfTheRender(): void
    {
        $sources = [
            ["x\n\n{{ f }}", "{\$a}: apple\n\n[k]: /%s\n", false],
            ["{\$a}: apple\n\n{{ f }}", "{\$b}: berry\n\n%s\n", true],
        ];
        foreach ($sources as [$source, $file, $marked]) {
            $old = $this->parse($source, ['f' => sprintf($file, 'old')]);
            $next = $this->parse($source, ['f' => sprintf($file, 'new')]);
            $html = Carve::render($next, $this->options(false, roundtrip: true));
            $marks = '<del class="carve-diff">old</del><ins class="carve-diff">new</ins>';
            foreach ([false, true] as $transform) {
                self::assertSame(
                    $marked ? str_replace('new', $marks, $html) : $html,
                    Carve::renderDiff($old, $next, $this->options($transform, roundtrip: true)),
                );
            }
        }
    }

    private function assertDiff(string $expected, Document $old, Document $next): void
    {
        foreach ([false, true] as $transform) {
            self::assertSame($expected, Carve::renderDiff($old, $next, $this->options($transform)));
        }
    }

    public function testTreeEqualityStillSkipsTheIncludedBlocks(): void
    {
        $old = $this->parse('{{ f }}', ['f' => "old\n"]);

        $next = $this->parse('{{ f }}', ['f' => "new\n"]);

        self::assertTrue(TreeEquality::equal(
            json_decode(Carve::encodeTree($old), true),
            json_decode(Carve::encodeTree($next), true),
        ));
    }

    private function options(bool $transform, RenderProfile $profile = RenderProfile::Full, bool $roundtrip = false): Options
    {
        $same = new ExtensionDefinition('org.example.same', '1.0', documentTransform: static fn (Document $doc): Document => $doc);

        return new Options(profile: $profile, roundtrip: $roundtrip, extensions: $transform ? [$same] : []);
    }

    /**
     * @param string $source
     * @param array<string, string> $files Without files no include expands.
     */
    private function parse(string $source, array $files): Document
    {
        return Carve::parse($source, $files === [] ? null : new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        )));
    }
}
