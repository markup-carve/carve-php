<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;

/**
 * C2-I-084, C2-H-022 to C2-H-024, C2-N-090: a reference resolves against the headings of the expanded tree on every
 * render route.
 */
final class ReadonlySnippetHeadingReference8056Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function routedSources(): array
    {
        return [
            'the expanded text' => ["{\$v}: 1.2\n\n[t][Version 1.2]\n\n= Version {{ \$v }}", '<p><a href="#Version-1-2">t</a></p>'],
            'the text without the snippet' => ["{\$w}: B\n\n[u][A]\n\n= A{{ \$w }}", '<p>[u][A]</p>'],
        ];
    }

    #[DataProvider('routedSources')]
    public function testEveryRouteGivesTheSameLink(string $source, string $paragraph): void
    {
        $tree = Carve::parse($source);
        $routes = [
            'engine source' => Engine::toHtml($source),
            'render' => Carve::render($source),
            'render with options' => Carve::render($source, Options::defaults()),
            'render of a parse' => Carve::render($tree),
            'render of a decoded tree' => Carve::render(Carve::decodeTree(Carve::encodeTree($tree))),
            'diagnostics' => Carve::renderWithDiagnostics($source)->html,
            'diagnostics of a parse' => Carve::renderWithDiagnostics($tree)->html,
            'document transforms' => Carve::renderWithDocumentTransforms($source, [])->html,
        ];
        foreach ($routes as $route => $html) {
            $this->assertStringStartsWith($paragraph . "\n<section", $html, $route);
        }
        $this->assertCount(1, array_unique($routes));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function typographicSources(): array
    {
        return [
            'an arrow' => ["{\$v}: 1\n\n[t][A ---> 1]\n\n= A ---> {{ \$v }}"],
            'an arrow in the snippet' => ["{\$v}: ---> 1\n\n[t][A ---> 1]\n\n= A {{ \$v }}"],
            'an arrow in a later heading' => ["{\$v}: 1\n\n[t][A ---> 1]\n\n= X {{ \$v }}\n\n= A ---> 1"],
        ];
    }

    /**
     * C2-H-022: an id is made of the glyphs, also where the render writes the source of a mark.
     */
    #[DataProvider('typographicSources')]
    public function testEveryRouteMakesIdsOfGlyphsWithoutSmartTypography(string $source): void
    {
        $options = new Options(smartTypography: false);
        $tree = Carve::parse($source);
        $routes = [
            'engine source' => Engine::toHtml($source, ['smartTypography' => false]),
            'render' => Carve::render($source, $options),
            'render of a parse' => Carve::render($tree, $options),
            'render of a decoded tree' => Carve::render(Carve::decodeTree(Carve::encodeTree($tree)), $options),
            'diagnostics' => Carve::renderWithDiagnostics($source, $options)->html,
            'diagnostics of a parse' => Carve::renderWithDiagnostics($tree, $options)->html,
            'document transforms' => Carve::renderWithDocumentTransforms($source, [], $options)->html,
        ];
        foreach ($routes as $route => $html) {
            $this->assertStringContainsString('<p><a href="#A-⟶-1">t</a></p>', $html, $route);
            $this->assertStringContainsString('<section id="A-⟶-1">', $html, $route);
        }
        $this->assertCount(1, array_unique($routes));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function heldSources(): array
    {
        return [
            'a use in a heading' => ["{\$v}: 1\n\n= A {{ \$v }}\n\n[t][A 1]\n"],
            'a use of no snippet in a heading' => ["= A {{ \$v }}\n\n[t][A 1]\n"],
            'a use in a paragraph' => ["{\$v}: 1\n\nA {{ \$v }}\n"],
            'a reference a definition answers' => ["{\$v}: 1\n\n= A {{ \$v }}\n\n[t][b]\n\n[b]: #x\n"],
            'a note, which refuses the render' => ["{\$v}: 1\n\n= A {{ \$v }}\n\n[t][A 1][^n]\n\n[^n]: N\n"],
        ];
    }

    public function testWithoutHeadingIdsACaptionedContainerKeepsTheLinkToItsHeading(): void
    {
        foreach (["::: >\n%s\n:::\n^ Cap\n", "::: figure\n%s\n:::\n^ Cap\n"] as $container) {
            $source = "{\$v}: 1\n\n" . sprintf($container, "{#own}\n= A {{ \$v }}") . "\n[t][A 1]\n";
            $html = Carve::render($source, new Options(headingIds: HeadingIds::Off));

            $this->assertStringContainsString('<a href="#own">t</a>', $html);
            $this->assertSame(Engine::toHtml($source, ['headingIds' => 'off']), $html);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: string}>
     */
    public static function sourcesWithoutHeadingIds(): array
    {
        $own = "{#own}\n= A {{ \$v }}\n\n[t][A 1]\n";
        $note = "[^n]: N\n\n  {#note}\n  = A {{ \$v }}\n\n";

        return [
            'the text with the copy' => [$own, '<a href="#own">t</a>'],
            'the text without the copy' => ["{#own}\n= C{{ \$v }}\n\n[t][C]\n", '<p>[t][C]</p>'],
            'the first heading of the text' => ["{#a}\n= C{{ \$v }}\n\n{#b}\n= C1\n\n[t][C1]\n", '<a href="#a">t</a>'],
            'a heading without an id is no target' => ["= A {{ \$v }}\n\n{#own}\n= A 1\n\n[t][A 1]\n", '<a href="#own">t</a>'],
            'the body before a note above it' => ["x[^n]\n\n" . $note . $own, '<a href="#own">t</a>'],
            'a heading of a note' => ["x[^n]\n\n" . $note . "[t][A 1]\n", '<a href="#note">t</a>'],
            'notes in number order' => [
                "x[^m] y[^n]\n\n" . $note . "[^m]: M[^o]\n\n  {#m}\n  = A {{ \$v }}\n\n[^o]: O\n\n[t][A 1]\n",
                '<a href="#m">t</a>',
            ],
            'a cross-reference' => ["</#own>\n\n" . $own, '<a href="#own">t</a>'],
            'a note of an included file' => [
                "x[^n]\n\n{{ part.crv }}\n\n" . $own, '<a href="#own">t</a>', "y[^n]\n\n[^n]: N\n\n  {#in}\n  = A 1\n",
            ],
        ];
    }

    #[DataProvider('sourcesWithoutHeadingIds')]
    public function testEveryRouteReadsTheCopyWithoutHeadingIds(string $source, string $expected, string $file = ''): void
    {
        $source = "{\$v}: 1\n\n" . $source;
        $calls = 0;
        $includes = new Includes(static function () use (&$calls, $file): IncludeResponse {
            $calls++;

            return new IncludeResponse($file, 'part.crv');
        });
        $options = new Options(headingIds: HeadingIds::Off, includes: $includes);
        $html = Carve::render($source, $options);
        $this->assertSame($file === '' ? 0 : 1, $calls);
        $tree = Carve::parse($source, $options);
        $routes = [
            'render' => $html,
            'render of a parse' => Carve::render($tree, $options),
            'render of a decoded tree' => Carve::render(Carve::decodeTree(Carve::encodeTree($tree)), $options),
            'diagnostics' => Carve::renderWithDiagnostics($source, $options)->html,
            'document transforms' => Carve::renderWithDocumentTransforms($source, [], $options)->html,
        ];
        foreach ($routes as $route => $html) {
            $this->assertStringContainsString($expected, $html, $route);
            $this->assertSame(Engine::render($source, $options), $html, $route);
        }
    }

    public function testRepeatedRendersDoNotKeepTheTextOfHeadings(): void
    {
        $document = Carve::parse('{$v}: ' . str_repeat('.,', 40000) . "*.*\n\n" . str_repeat("= {{ \$v }}\n\n", 6));
        $collects = gc_enabled();
        gc_disable();
        Carve::render($document);
        $before = memory_get_usage();
        for ($i = 0; $i < 10; $i++) {
            Carve::render($document);
        }
        $growth = memory_get_usage() - $before;
        if ($collects) {
            gc_enable();
        }

        $this->assertLessThan(1000000, $growth);
    }

    #[DataProvider('heldSources')]
    public function testARenderKeepsNoNodeOfItsDocument(string $source): void
    {
        $collects = gc_enabled();
        gc_disable();
        $held = [];
        foreach (HeadingIds::cases() as $mode) {
            $options = new Options(headingIds: $mode);
            $document = Carve::parse($source, $options);
            Carve::render($document, $options);
            foreach ((new NodeWalker($document))->walk() as $node) {
                $held[] = WeakReference::create($node);
            }
        }
        unset($document, $node);
        $kept = array_filter($held, static fn (WeakReference $reference): bool => $reference->get() !== null);
        if ($collects) {
            gc_enable();
        }

        $this->assertGreaterThan(4, count($held));
        $this->assertCount(0, $kept);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: array<string, mixed>, 3?: array<string, array<string, string>>}>
     */
    public static function references(): array
    {
        return [
            'collapsed' => ["{\$v}: 1\n\n[A 1][]\n\n= A {{ \$v }}\n", '<a href="#A-1">A 1</a>'],
            'a shortcut names no heading' => ["{\$v}: 1\n\n[A 1]\n\n= A {{ \$v }}\n", '<p>[A 1]</p>'],
            'a definition comes first' => [
                "{\$v}: 1\n\n[t][A 1]\n\n= A {{ \$v }}\n\n[A 1]: #other\n", '<a href="#other">t</a>',
            ],
            'the first heading of the expanded text' => [
                "{\$v}: 1\n\n= A {{ \$v }}\n\n= A 1\n\n[t][A 1]\n", '<a href="#A-1">t</a>',
            ],
            'a later heading moved to a suffix' => [
                "{\$v}: B\n\n= {{ \$v }} C\n\n= B\\  C\n\n= D\n\n[t][D]\n", '<a href="#D">t</a>',
            ],
            'an authored id' => ["{\$v}: 1\n\n{#own}\n= A {{ \$v }}\n\n[t][A 1]\n", '<a href="#own">t</a>'],
            'an authored id before the same text with a generated id' => [
                "{\$v}: B\n\n[t][AB]\n\n{#own}\n= A{{ \$v }}\n\n= A{{ \$v }}\n", '<a href="#own">t</a>',
            ],
            'an authored id on three headings' => [
                "{\$v}: B\n\n[t][AB]\n\n{#own}\n= AB\n\n= A{{ \$v }}\n\n{#own}\n= C\n\n{#own}\n= D\n", '<a href="#own">t</a>',
            ],
            'typography off' => [
                "{\$v}: 1\n\n= A--B \"{{ \$v }}\"\n\n[t][A--B \"1\"]\n", '<a href="#A-B-1">t</a>', ['smartTypography' => false],
            ],
            'inside a table and a list' => [
                "{\$v}: 1\n\n= A {{ \$v }}\n\n| [t][A 1] |\n\n- [u][A 1]\n", '<li><a href="#A-1">u</a></li>',
            ],
            'a definition of an included file' => [
                "{\$v}: 1\n\n= A {{ \$v }}\n\n[t][A 1]\n\n{{ part.crv }}\n",
                '<a href="#in">i</a>',
                [],
                ['part.crv' => ['text' => "[i][A 1]\n\n[A 1]: #in\n"]],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $expected
     * @param array<string, mixed> $options
     * @param array<string, array<string, string>>|null $files
     */
    #[DataProvider('references')]
    public function testReferencesResolveFromReadonlyNodesAsTheEngineResolvesThem(
        string $source,
        string $expected,
        array $options = [],
        ?array $files = null,
    ): void {
        $case = ['options' => $options] + ($files === null ? [] : ['files' => $files]);
        [$opts, $host] = Opts::render(Corpus::caseOptions($case));
        $html = (new ReadonlyHtml())->ofSource($source, $opts, false, $host)?->html;

        $this->assertNotNull($html);
        $this->assertStringContainsString($expected, $html);
        $this->assertSame(Engine::render($source, $opts ?? [], $host), $html);
    }
}
