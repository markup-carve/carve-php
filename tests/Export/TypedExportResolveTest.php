<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Export\Typed\TypedTextTarget;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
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
        $plain = (new TypedExports())->text($doc, null, TypedTextTarget::Plain);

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
        self::assertSame('/children/0/children/0', $result->diagnostics[0]->path);
        self::assertSame(6, $result->diagnostics[0]->range?->startOffset);
        self::assertSame('/children/0/children/0', $result->diagnostics[1]->path);

        $wrapped = Carve::parse("{\$v .c}: X\n\na {{ \$v }}\n");
        $text = (new TypedExports())->text($wrapped, new Options(profile: RenderProfile::Minimal), TypedTextTarget::Plain);

        self::assertNotNull($text);
        self::assertSame('/children/1/children/1', $text->diagnostics[0]->path);
        self::assertSame([14, 22], [$text->diagnostics[0]->range?->startOffset, $text->diagnostics[0]->range?->endOffset]);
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
                "out [k](/top) <abbr title=\"Top\">HTML</abbr> ![i](/top) in inner.\n\n*[HTML]: Inner\n\n*[HTML]: Top\n",
            ],
            'definition inside, use outside' => [
                "{{ def.crv }}\n\n{{ \$s }} top.\n\n[k]: /top\n\n*[HTML]: Top\n",
                "*[HTML]: Def\n\nin [k](/def) <abbr title=\"Def\">HTML</abbr> top.\n\n*[HTML]: Top\n",
            ],
            'definition in one include, use in a sibling include' => [
                "{{ def.crv }}\n\n{{ inner.crv }}\n\n[k]: /top\n",
                "*[HTML]: Def\n\nin [k](/def) <abbr title=\"Def\">HTML</abbr> in inner.\n\n*[HTML]: Inner\n",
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
            self::assertSame("```\ncode\n```\nListing 1: first\n\n```js\nb\n```\nListing 2: second\n", (new MarkdownExporter())->write($tree));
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
                : (new TypedExports())->text($doc, $options, TypedTextTarget::from($target));
            self::assertNotNull($typed, (string)$id);
            if ($this->assertEngineExportDigest($typed, (string)$id)) {
                $taken++;
            }
        }
        self::assertGreaterThan(500, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null, 2: bool}>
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
