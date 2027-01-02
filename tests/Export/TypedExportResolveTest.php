<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\EngineExportOracle;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The readonly exports of trees without a parse resolve them again, as the engine does (C2-A-133, C2-A-188), and
 * report a loss on a snippet copy at the node it stands for.
 */
final class TypedExportResolveTest extends TestCase
{
    use EngineExportOracle;

    /**
     * @var int
     */
    private const MAX_JSON = 200000;

    /**
     * A decoded tree whose result fields were dropped gets them again from its definitions.
     */
    public function testADecodedTreeWithoutResultsIsResolvedAgain(): void
    {
        $json = json_decode(Carve::encodeTree(Carve::parse("# Intro\n\nSee [x][r], </#intro> and[^n].\n\n[r]: /u\n\n[^n]: Note\n")), true);
        $json = $this->stripped($json);
        $doc = Carve::decodeTree((string)json_encode($json));

        $markdown = (new TypedExports())->markdown($doc, null);
        $plain = (new TypedExports())->text($doc, null, ExportTarget::Plain);

        self::assertNotNull($markdown);
        self::assertNotNull($plain);
        self::assertSame($this->engineExport('markdown')['output'], $markdown->output);
        self::assertSame($this->engineExport('plain')['output'], $plain->output);
        self::assertStringContainsString('[x](/u)', $markdown->output);
    }

    /**
     * A loss on a copied node is reported at the definition's node; on the wrapper of a copy at the authored use.
     */
    public function testALossOnACopyIsReportedWhereTheCopyCameFrom(): void
    {
        $doc = Carve::parse("{\$s}: [^n]\n\n{{ \$s }} and {{ \$s }}.\n\n[^n]: Note\n");
        $options = new Options(profile: RenderProfile::Comment);

        $result = (new TypedExports())->markdown($doc, $options);

        self::assertNotNull($result);
        self::assertSame('/children/0', $result->diagnostics[0]->path);
        self::assertSame('/children/0/children/0', $result->diagnostics[1]->path);
        self::assertSame(6, $result->diagnostics[1]->range?->startOffset);
        self::assertSame('/children/0/children/0', $result->diagnostics[2]->path);

        $wrapped = Carve::parse("{\$v .c}: X\n\na {{ \$v }}\n");
        $text = (new TypedExports())->text($wrapped, new Options(profile: RenderProfile::Minimal), ExportTarget::Plain);

        self::assertNotNull($text);
        self::assertSame('/children/0', $text->diagnostics[0]->path);
        self::assertSame('/children/1/children/1', $text->diagnostics[1]->path);
        self::assertSame([14, 22], [$text->diagnostics[1]->range?->startOffset, $text->diagnostics[1]->range?->endOffset]);
    }

    /**
     * An expanded include resolves its definitions per file (C2-N-053).
     */
    public function testADecodedTreeWithAnExpandedIncludeResolvesPerFile(): void
    {
        $resolver = static fn (array $request): array => ['text' => "[r]: /child\n\n[x][r]\n", 'id' => $request['path']];
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse(
            "[r]: /parent\n\n{{ part.crv }}\n\n[x][r]\n",
            Opts::of(['includes' => ['resolver' => $resolver]]),
        )));
        $stripped = Carve::decodeTree((string)json_encode($this->stripped(json_decode(Carve::encodeTree($doc), true))));

        foreach ([$doc, $stripped] as $tree) {
            self::assertSame("[x](/child)\n\n[x](/parent)\n", (new TypedExports())->markdown($tree, null)?->output);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function copiesAcrossFiles(): array
    {
        return [
            'definition outside, use inside' => [
                "{\$s}: out [k] HTML ![i][k]\n\n{{ inner.crv }}\n\n[k]: /top\n\n*[HTML]: Top\n",
                "out [k](/top) <abbr title=\"Top\">HTML</abbr> ![i](/top) in inner.\n\n[k]: /inner\n",
            ],
            'definition inside, use outside' => [
                "{{ def.crv }}\n\n{{ \$s }} top.\n\n[k]: /top\n\n*[HTML]: Top\n",
                "in [k](/def) <abbr title=\"Def\">HTML</abbr> top.\n\n[k]: /top\n",
            ],
            'definition in one include, use in a sibling include' => [
                "{{ def.crv }}\n\n{{ inner.crv }}\n\n[k]: /top\n",
                "in [k](/def) <abbr title=\"Def\">HTML</abbr> in inner.\n\n[k]: /inner\n\n[k]: /top\n",
            ],
        ];
    }

    /**
     * C2-N-092: a reference in a snippet copy resolves against the file that holds the definition, not the file the
     * copy is placed in.
     */
    #[DataProvider('copiesAcrossFiles')]
    public function testACopyResolvesInTheFileOfItsDefinition(string $source, string $expected): void
    {
        $files = [
            'inner.crv' => "{{ \$s }} in inner.\n\n[k]: /inner\n\n*[HTML]: Inner\n",
            'def.crv' => "{\$s}: in [k] HTML\n\n[k]: /def\n\n*[HTML]: Def\n",
        ];
        $resolver = static fn (array $request): array => ['text' => $files[$request['path']], 'id' => $request['path']];
        $parsed = Carve::parse($source, Opts::of(['includes' => ['resolver' => $resolver]]));
        $decoded = Carve::decodeTree(Carve::encodeTree($parsed));
        $stripped = Carve::decodeTree((string)json_encode($this->stripped(json_decode(Carve::encodeTree($parsed), true))));

        foreach (['parsed' => $parsed, 'decoded' => $decoded, 'stripped' => $stripped] as $form => $tree) {
            self::assertSame($expected, (new MarkdownExporter())->write($tree), $form);
        }
    }

    /**
     * C2-N-073: the caption of an expanded code include is numbered once, on the child it is copied to.
     */
    public function testAnExpandedCodeIncludeCaptionIsNumberedOnce(): void
    {
        $resolver = static fn (array $request): array => ['text' => "code\n", 'id' => $request['path']];
        $source = "{{ a.txt @code }}\n^ Listing #: first\n\n``` js\nb\n```\n^ Listing #: second\n";
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse($source, Opts::of(['includes' => ['resolver' => $resolver]]))));
        $stripped = Carve::decodeTree((string)json_encode($this->stripped(json_decode(Carve::encodeTree($doc), true))));

        foreach ([$doc, $stripped] as $tree) {
            self::assertSame(
                "```\ncode\n```\nListing 1: first\n\n```js\nb\n```\nListing 2: second\n",
                (new MarkdownExporter())->write($tree),
            );
            self::assertStringContainsString('Listing 1: first', Carve::render($tree));
        }
    }

    /**
     * Every clause case and example as a decoded tree and with its result fields dropped exports as the engine
     * exports it.
     */
    #[DataProvider('forms')]
    public function testDecodedCorpusTreesMatchTheEngineExport(string $target, ?Options $options, bool $strip): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() + Corpus::examples() as $id => $case) {
            if (!is_string($case['input'] ?? null) || ($case['options'] ?? []) !== []) {
                continue;
            }
            try {
                $encoded = Carve::encodeTree(Carve::parse($case['input']));
            } catch (Throwable) {
                continue;
            }
            // The nesting-limit cases decode to trees of megabytes; the parity sweep of the PR covers them.
            if (strlen($encoded) > self::MAX_JSON) {
                continue;
            }
            $json = json_decode($encoded, true);
            $doc = Carve::decodeTree((string)json_encode($strip ? $this->stripped($json) : $json));
            $typed = $target === 'markdown'
                ? (new TypedExports())->markdown($doc, $options)
                : (new TypedExports())->text($doc, $options, ExportTarget::from($target));
            self::assertNotNull($typed, (string)$id);
            if ($this->assertEngineExportDigest($typed, (string)$id)) {
                $taken++;
            }
        }
        self::assertGreaterThan(500, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Options|null, 2: bool}>
     */
    public static function forms(): array
    {
        return [
            'markdown' => ['markdown', null, false],
            'markdown without results' => ['markdown', null, true],
            'plain under comment' => ['plain', new Options(profile: RenderProfile::Comment), false],
            'plain under comment without results' => ['plain', new Options(profile: RenderProfile::Comment), true],
            'ansi without results' => ['ansi', null, true],
        ];
    }

    /**
     * Kinds only a supplied tree holds, from the pinned spec trees, with the Markdown and plain text the engine export
     * wrote for them.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    public static function suppliedKinds(): array
    {
        return [
            'citations' => ['citations', "[see @doe, p. 4\\]\n", "[see @doe, p. 4]\n", []],
            'section' => ['section', "# H\n\na\n", "H\n\na\n", []],
            'ruby and small caps' => [
                'ruby-small-caps',
                "<ruby>漢<rp>(</rp><rt>kan</rt><rp>)</rp></ruby><span class=\"smallcaps\">Small</span>\n",
                "漢(kan)Small\n",
                ['ruby-flattened'],
            ],
            'table with derived column results' => ['table-fields', "|  |  |\n| --- | --- |\n| r | x |\n", "r | x\n", []],
        ];
    }

    /**
     * @param string $id
     * @param string $markdown
     * @param string $plain
     * @param list<string> $plainCodes
     */
    #[DataProvider('suppliedKinds')]
    public function testASuppliedKindIsExportedOnReadonlyNodes(string $id, string $markdown, string $plain, array $plainCodes): void
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/trees/nodes.json'), true);
        $tree = array_values(array_filter($data['trees'], static fn (array $entry): bool => $entry['id'] === $id))[0]['tree'];
        $doc = Carve::decodeTree((string)json_encode($tree));

        self::assertSame($markdown, (new MarkdownExporter())->write($doc));
        $text = (new TypedExports())->text($doc, null, ExportTarget::Plain);
        self::assertSame($plain, $text->output);
        self::assertSame($plainCodes, $text->codes());
    }

    /**
     * Supplied kinds where the export reads them besides writing them: the note order, the heading slugs and the
     * snippet expansion, each with the Markdown the engine export wrote.
     *
     * @return array<string, array{0: list<array<string, mixed>>, 1: string}>
     */
    public static function suppliedKindsInContext(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $paragraph = static fn (array $children): array => ['type' => 'paragraph', 'children' => $children];
        $ruby = static fn (array $base): array => [
            'type' => 'ruby',
            'pairs' => [['type' => 'ruby_pair', 'base' => $base, 'annotation' => [$text('kan')]]],
        ];
        $cell = static fn (string $value, bool $header, array $fields = []): array => [
            'type' => 'table_cell',
            'header' => $header,
            'children' => [['type' => 'cell_paragraph', 'children' => [$text($value)]]],
        ] + $fields;
        $row = static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells];
        $note = ['type' => 'footnote', 'namespace' => 'footnote', 'key' => 'n', 'children' => [$paragraph([$text('Note')])]];
        $noteRef = ['type' => 'footnote_ref', 'namespace' => 'footnote', 'key' => 'n'];
        $reference = ['type' => 'link', 'key' => 'Hello', 'namespace' => 'link', 'refForm' => 'collapsed', 'children' => [$text('Hello')]];
        $use = ['type' => 'snippet_use', 'name' => 's', 'mode' => 'inline'];
        $heading = ['type' => 'heading', 'level' => 1, 'children' => [$text('Hello')]];
        $extension = [
            'type' => 'inline_extension',
            'name' => 'x.y',
            'version' => '1',
            'children' => [['type' => 'strong', 'children' => [$text('Bold')]]],
            'fallback' => [$text('Bold')],
        ];
        $head = $row([$cell('ab', true, ['colspan' => 2]), $cell('c', true, ['align' => 'right'])]);
        $table = [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column'], ['type' => 'table_column']],
            'children' => [
                ['type' => 'table_head', 'children' => [$head]],
                ['type' => 'table_body', 'children' => [$row([$cell('1', false), $cell('2', false), $cell('3', false)])]],
            ],
        ];

        return [
            'a note referenced in a section' => [
                [['type' => 'section', 'level' => 1, 'children' => [$paragraph([$text('Hi'), $noteRef])]], $note],
                "Hi[^n]\n\n[^n]: Note\n",
            ],
            'a heading in a section' => [
                [['type' => 'section', 'level' => 1, 'children' => [$heading, $paragraph([$reference])]]],
                "# Hello\n\n[Hello](#hello)\n",
            ],
            'ruby in a heading' => [
                [
                    ['type' => 'heading', 'level' => 1, 'children' => [$ruby([$text('Han')])]],
                    $paragraph([['type' => 'link', 'href' => '#han', 'children' => [$text('x')]]]),
                ],
                "# <ruby>Han<rp>(</rp><rt>kan</rt><rp>)</rp></ruby>\n\n[x](#han)\n",
            ],
            'a snippet use in a ruby base' => [
                [['type' => 'snippet_definition', 'name' => 's', 'children' => [$text('Snip')]], $paragraph([$ruby([$use])])],
                "<ruby>Snip<rp>(</rp><rt>kan</rt><rp>)</rp></ruby>\n",
            ],
            'a head cell after a spanning one' => [
                [$table],
                "| ab |  | c |\n| --- | --- | ---: |\n| 1 | 2 | 3 |\n",
            ],
            'an extension in a container title' => [
                [['type' => 'admonition', 'kind' => 'note', 'title' => [$extension], 'children' => [$paragraph([$text('body')])]]],
                "**Bold**\n\nbody\n",
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param string $markdown
     */
    #[DataProvider('suppliedKindsInContext')]
    public function testASuppliedKindIsReadAsTheEngineReadsIt(array $children, string $markdown): void
    {
        $doc = Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => $children,
            'extensions' => [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []]],
        ]));

        self::assertSame($markdown, (new MarkdownExporter())->write($doc));
    }

    /**
     * C2-N-094: a copy counts the pairs of a supplied ruby and what they hold. Past the budget the use is refused, at
     * the byte the engine export refused it.
     */
    public function testACopyCountsTheRubyPairsAgainstTheBudget(): void
    {
        $doc = static function (int $size): Document {
            $strong = ['type' => 'strong', 'children' => [['type' => 'text', 'value' => 's']]];
            $pair = [
                'type' => 'ruby_pair',
                'base' => [['type' => 'text', 'value' => str_repeat('x', $size)]],
                'annotation' => [['type' => 'text', 'value' => 'k'], $strong],
                'attrs' => ['classes' => ['c'], 'id' => 'p'],
            ];
            $definition = ['type' => 'snippet_definition', 'name' => 's', 'children' => [['type' => 'ruby', 'pairs' => [$pair, $pair]]]];
            $use = ['type' => 'paragraph', 'children' => [['type' => 'snippet_use', 'name' => 's', 'mode' => 'inline']]];

            return Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$definition, $use]]));
        };

        self::assertStringStartsWith('<ruby', (new MarkdownExporter())->write($doc(499792)));
        self::assertSame("{{ \$s }}\n", (new MarkdownExporter())->write($doc(499793)));
    }

    /**
     * The tree without the result fields a resolve gives (data/ast-results).
     */
    private function stripped(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $drop = match ($value['type'] ?? null) {
            'abbreviation' => ['expansion'],
            'caption_number' => ['n'],
            'footnote_ref', 'inline_footnote', 'math' => ['number'],
            'heading' => ['generatedId'],
            'document' => ['stages'],
            'xref' => ['href'],
            'link' => isset($value['key']) ? ['href', 'tooltip'] : [],
            'image' => isset($value['key']) ? ['src', 'tooltip'] : [],
            default => [],
        };
        foreach ($drop as $field) {
            unset($value[$field]);
        }

        return array_map($this->stripped(...), $value);
    }
}
