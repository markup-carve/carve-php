<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParseFindingsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<array{0: string, 1: string, 2: int, 3: int}>}>
     */
    public static function cases(): array
    {
        return [
            'C2-B-111 code' => ["```js\nx", [['unclosed-code-fence', '/children/0', 0, 7]]],
            'C2-B-111 comment' => ["%%%\nx", [['unclosed-comment-fence', '/children/0', 0, 5]]],
            'C2-B-111 div' => [":::\nx", [['unclosed-container-fence', '/children/0', 0, 5]]],
            'C2-B-111 line block' => ["::: |\na", [['unclosed-container-fence', '/children/0', 0, 7]]],
            // carve#6479: C2-B-123 makes the run in a line block body a comment block.
            'C2-B-111 comment in a closed line block' => [
                "::: |\na\n%%%\nc\n:::", [['unclosed-comment-fence', '/children/0/children/1', 8, 13]],
            ],
            'C2-B-111 comment in an unclosed line block' => [
                "::: |\na\n%%%\nc\n", [
                    ['unclosed-container-fence', '/children/0', 0, 13],
                    ['unclosed-comment-fence', '/children/0/children/1', 8, 13],
                ],
            ],
            'C2-B-111 closed comment in a line block' => ["::: |\na\n%%%\nc\n%%%\n:::", []],
            'C2-B-132 stray closer' => [
                "- a\n  :::\n  x\n:::", [
                    ['unclosed-container-fence', '/children/0/children/0/children/1', 6, 13],
                    ['unclosed-container-fence', '/children/1', 14, 17],
                ],
            ],
            'C2-B-163' => ["---\na", [['unclosed-frontmatter', '/children/0', 0, 5]]],
            'C2-B-111 closed' => ["```js\nx\n```\n\n:::\ny\n:::", []],
            'C2-B-122 further words' => ["```js T\nx\n```", [['fence-title-syntax', '/children/0', 6, 7]]],
            'C2-B-122 second space' => ["```  b\nx\n```", [['fence-title-syntax', '/children/0', 5, 6]]],
            'C2-B-122 after the label' => ["```js \"T\" [l] x\nx\n```", [['fence-title-syntax', '/children/0', 14, 15]]],
            'C2-B-122 glued to the title' => ["```js \"T\"x\nx\n```", [['fence-title-syntax', '/children/0', 9, 10]]],
            'C2-B-122 sigil div' => ["::: > x\ny\n:::", [['fence-title-syntax', '/children/0', 6, 7]]],
            'C2-B-119 tab behind the spaces' => ["::: \tnote\nx\n:::", [['fence-title-syntax', '/children/0', 5, 9]]],
            'C2-B-225 raw format' => ["```=html~\nx\n```", [['fence-title-syntax', '/children/0', 8, 9]]],
            'C2-B-225 div name' => ["::: glossary>\nx\n:::", [['fence-title-syntax', '/children/0', 12, 13]]],
            'C2-B-117 title' => ["``` js \"T\"\nx\n```", []],
            'C2-B-254 glued' => ["```js{.x}\nx\n```", []],
            'C2-B-254 language' => ["```js {.x}\nx\n```", []],
            'C2-B-254 admonition' => ["::: note {.x}\nx\n:::", []],
            'C2-B-122 further words to line end' => [
                "::: note {.c} more\nx\n:::", [['fence-title-syntax', '/children/0', 9, 18]],
            ],
            'C2-B-254 glued div name' => ["::: foo{.x}\nx\n:::", []],
            'C2-B-254 spaced after a class name' => ["::: foo {.x}\nx\n:::", []],
            'C2-B-181 unclosed quote' => ["{table}\n```csv\na,\"b\nc\n```", [['delimited-table-malformed', '/children/0', 17, 18]]],
            'C2-B-181 doubled quote at the end' => [
                "{table}\n```csv\na,\"b\"\"\n```", [
                    [
                        'delimited-table-malformed',
                        '/children/0', 17, 18,
                    ],
                ],
            ],
            'C2-B-181 closed quote' => ["{table}\n```csv\na,\"b\"\n```", []],
            'C2-B-085 link' => ["[a]: /x\n[a]: /y", [['duplicate-link-reference-definition', '/children/1', 8, 15]]],
            'C2-B-085 footnote' => ["[^a]: x\n\n[^a]: y", [['duplicate-footnote-definition', '/children/1', 9, 14]]],
            'C2-B-085 abbreviation' => ["*[A]: x\n*[A]: y", [['duplicate-abbreviation-definition', '/children/1', 8, 15]]],
            'C2-A-039' => [
                "{#x}\n# A\n\n{#x}\npara\n\n[t]{#x} and *u*{#x}", [
                    ['duplicate-id', '/children/1', 11, 13],
                    ['duplicate-id', '/children/2/children/0', 25, 27],
                    ['duplicate-id', '/children/2/children/2', 37, 39],
                ],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<array{0: string, 1: string, 2: int, 3: int}> $expected
     *
     * @return void
     */
    #[DataProvider('cases')]
    public function testC2B111ParseFinding(string $source, array $expected): void
    {
        $got = array_map(
            static fn (Diagnostic $d): array => [$d->code->value, (string)$d->path, $d->range?->startOffset, $d->range?->endOffset],
            Carve::parseWithDiagnostics($source)->diagnostics,
        );
        $this->assertSame($expected, $got);
        foreach (Carve::parseWithDiagnostics($source)->diagnostics as $d) {
            $this->assertSame('parse', $d->channel->value);
        }
    }

    public function testC2B122FurtherWordsKeepNoTitle(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("```  \"T\"\nx\n```")), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('title', $tree['children'][0]);
        $this->assertArrayNotHasKey('syntax', $tree['children'][0]);
    }

    public function testC2W138DuplicateKeyValueIdRangesItsAttribute(): void
    {
        $source = "{id=\"foo\"}\np\n\n{id=\"foo\"}\nq";
        $diagnostics = Carve::parseWithDiagnostics($source)->diagnostics;
        $this->assertCount(1, $diagnostics);
        $this->assertSame('duplicate-id', $diagnostics[0]->code->value);
        $this->assertSame([15, 23], [$diagnostics[0]->range?->startOffset, $diagnostics[0]->range?->endOffset]);
    }

    public function testC2N058DuplicateIdAcrossIncludeFilesKeepsFileRange(): void
    {
        $resolver = static fn (array $request): array => ['text' => "{#x}\nq\n", 'id' => $request['path']];
        $options = ['includes' => ['resolver' => $resolver]];
        $diagnostics = Carve::parseWithDiagnostics("{#x}\np\n\n{{ a.crv }}\n", Opts::of($options))->diagnostics;
        $this->assertCount(1, $diagnostics);
        $this->assertSame('duplicate-id', $diagnostics[0]->code->value);
        $this->assertSame('a.crv', $diagnostics[0]->file);
        $this->assertSame([1, 3], [$diagnostics[0]->range?->startOffset, $diagnostics[0]->range?->endOffset]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function messages(): array
    {
        return [
            'unclosed-code-fence' => [
                "- a\n\n  ```\n  x\n- b", 'The ``` fence opened here has no closing fence; it ends at the end of its '
                . 'container on line 4. Add a closing ``` where the code should stop.',
            ],
            'unclosed-comment-fence' => [
                "%%%\nx", 'The %%% comment fence opened here has no closing fence and hides everything to the end '
                . 'of its container (or: the document). Add a closing %%% where the comment should stop.',
            ],
            'unclosed-code-fence ended by a plus' => [
                "- a\n\n ```\n y\n+\nx\n", 'The ``` fence opened here has no closing fence; a continuation marker on line 5 '
                . 'ends it. Add a closing ``` where the code should stop.',
            ],
            'unclosed-comment-fence ended by a plus' => [
                "- a\n\n %%%\n+\nx\n", 'The %%% comment fence opened here has no closing fence; a continuation marker on line 4 '
                . 'ends it. Add a closing %%% where the comment should stop.',
            ],
            'unclosed-comment-fence below its attributes and a comment line' => [
                "{.a}\n%% k\n%%%%\nx", 'The %%%% comment fence opened here has no closing fence and hides everything to the end '
                . 'of its container (or: the document). Add a closing %%%% where the comment should stop.',
            ],
            'unclosed-code-fence above a refused plus' => [
                "- a\n\n ```\n y\n+\n\nx\n", 'The ``` fence opened here has no closing fence; it ends at the end of its '
                . 'container on line 4. Add a closing ``` where the code should stop.',
            ],
            'unclosed-container-fence' => [
                "::: |\na", 'This 3-colon line block has no closer; it runs to the end of its container. '
                . 'Add a bare fence of 3 colons to close it.',
            ],
            'fence-title-syntax' => [
                "```js T\nx\n```", 'Text after "js" must be a quoted title, a [label] or attributes that end the line; '
                . 'it is not read as a title. '
                . 'Write ``` js "T".',
            ],
            'fence-opener-fallback' => [
                "```=html{.c}\nx\n```", 'A raw fence opener takes no attributes, so "{.c}" after its format is not attached. '
                . 'The block opens without them. Put "{.c}" on its own line directly above "```=html".',
            ],
            'fence-title-syntax div spaces' => [
                ":::  \"T\nx\n:::",
                'These words are not part of the anonymous div opener; it opens without them. Remove the words or use a named div.',
            ],
            'duplicate-footnote-definition' => [
                "[^a]: x\n\n[^a]: y", 'Duplicate footnote definition [^a] is ignored; the first '
                . 'definition for a label wins.',
            ],
            'duplicate-id' => [
                "{#a}\nx\n\n{#a}\ny", 'Duplicate authored id "a": the first node in document order wins id lookup. Change one id.',
            ],
            'include-unresolved' => ['{{ /etc/x.crv }}', 'Include "[absolute path]" could not be resolved.'],
            'carrier-attribute-dropped' => [
                '[x]{data-carve-raw=html}', 'Dropped the authored attribute data-carve-raw: the name is '
                . 'reserved for roundtrip import',
            ],
        ];
    }

    #[DataProvider('messages')]
    public function testC2A173MessagesFillTheSlotsOfTheCatalog(string $source, string $message): void
    {
        $found = array_map(static fn (Diagnostic $d): string => $d->message, Carve::renderWithDiagnostics($source)->diagnostics);
        $this->assertContains($message, $found);
        foreach ($found as $text) {
            $this->assertStringNotContainsString('${', $text);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function selections(): array
    {
        return [
            'plus' => ["intro\n- a\n\n %%%\n+\nx\n", '{{ b @lines:2-6 }}', '; a continuation marker on line 5 ends it.'],
            'plus, attributes and a comment line' => [
                "intro\n- a\n\n {.a}\n %% k\n %%%%\n+\nx\n", '{{ b @lines:2-8 }}',
                'The %%%% comment fence opened here has no closing fence; a continuation marker on line 7 ends it.',
            ],
            'container' => ["intro\n> ```\n> y\n\nx\n", '{{ b @lines:2-5 }}', '; it ends at the end of its container on line 3.'],
        ];
    }

    #[DataProvider('selections')]
    public function testUnclosedBodyInASelectionCountsLinesInItsFile(string $file, string $source, string $ending): void
    {
        $resolver = static fn (): array => ['text' => $file, 'id' => 'b'];
        $options = ['includes' => ['resolver' => $resolver]];
        // A list table is rendered from the engine tree.
        $engine = ['extensions' => ['carve.listTable'], 'social' => ['resolveMention' => static fn (): ?string => null]];
        $reports = [
            Carve::renderWithDiagnostics($source, Opts::of($options)),
            Carve::renderWithDiagnostics($source, Opts::of($options + $engine)),
            Carve::parseWithDiagnostics($source, Opts::of($options)),
            Carve::parseWithDiagnostics($source, Opts::of($options), positions: false),
        ];
        foreach ($reports as $report) {
            $this->assertCount(1, $report->diagnostics);
            $this->assertStringContainsString($ending, $report->diagnostics[0]->message);
        }
    }

    public function testEachUnclosedBodyNamesItsOwnLine(): void
    {
        $source = "- a\n\n ```\n+\nx\n\n> ```\n\n- b\n\n %%%\n+\ny\n";
        $lines = [];
        foreach (Carve::parseWithDiagnostics($source)->diagnostics as $diagnostic) {
            preg_match('/line (\d+)/', $diagnostic->message, $match);
            $lines[] = $match[1] ?? '';
        }
        $this->assertSame(['4', '7', '12'], $lines);
    }
}
