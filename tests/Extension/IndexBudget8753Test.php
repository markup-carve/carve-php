<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The index budget looks up the heading that a reference falls back to in the file of the index, and counts raw content
 * that the profile writes as text (markup-carve/carve 8753).
 */
final class IndexBudget8753Test extends TestCase
{
    /**
     * @var int
     */
    private const INDEXES = 60;

    /**
     * @var string
     */
    private const CHILD = ":index[[a][Some]]\n\n[Some]: /path\n";

    /**
     * @param string $source
     * @param string $child
     * @param array<string, bool|string> $options
     */
    #[DataProvider('counted')]
    public function testWhatTheRenderWritesCounts(string $source, string $child = '', array $options = []): void
    {
        [$bytes, $links] = $this->indexes($source, $child, $options);

        self::assertGreaterThan(900000, $bytes);
        self::assertLessThan(1150000, $bytes);
        self::assertLessThan(self::INDEXES, $links);
    }

    /**
     * @return iterable<string, array{0: string, 1?: string, 2?: array<string, bool|string>}>
     */
    public static function counted(): iterable
    {
        $top = "{#@}\n= Some\n\n{{ c }}\n\nI";

        yield 'the heading a copied reference falls back to' => [$top, self::CHILD];
        yield 'the heading of a collapsed reference' => [$top, ":index[[Some][]]\n\n[Some]: /path\n"];
        yield 'the heading of a key with markup' => [
            "{#@}\n= So *me*\n\n{{ c }}\n\nI",
            ":index[[a][So *me*]]\n\n[So *me*]: /path\n",
        ];

        yield 'a heading behind the index' => ["{{ c }}\n\nI{#@}\n= Some\n", self::CHILD];
        yield 'the heading of the note that is used first' => [
            "x[^b] y[^a]\n\n" . self::note('a', 'short') . self::note('b', '@') . "{{ c }}\n\nI",
            self::CHILD,
        ];

        yield 'the heading of the note whose id writes the most bytes' => [
            "x[^b] y[^a]\n\n" . self::note('a', str_repeat('a', 7000)) . self::note('b', str_repeat('&', 6001)) . "{{ c }}\n\nI",
            self::CHILD,
        ];

        yield 'the key where the heading is in an unused note' => [
            "[^n]: note\n\n  {#short}\n  = @\n\n:index[[a][@]]\n\nI",
        ];

        yield 'a heading in a note that only a used note names' => [
            "x[^m]\n\n[^m]: y[^n]\n\n" . self::note('n', '@') . "{{ c }}\n\nI",
            self::CHILD,
        ];

        yield 'a heading in a note that only an entry of an included file names' => [
            self::note('n', '@') . "{{ c }}\n\nI",
            ":index[[a][Some][^n]]\n\n[^n]: own\n",
        ];

        yield 'a heading in a note that only another heading names' => [
            "= x[^n]\n\n" . self::note('n', '@') . ":index[[a][Some]]\n\nI",
        ];

        yield 'a heading in a note that only an entry names' => [
            self::note('n', '@') . ":index[[a][Some][^n]]\n\nI",
        ];

        yield 'a heading in a note of an included file' => [
            "{{ c }}\n\n= Some\n\nI",
            "x[^n]\n\n" . self::note('n', '@') . ":index[[a][Some]]\n",
        ];

        yield 'a heading in a note that only an entry of a snippet definition names' => [
            '{$s}: :index[[a][Some][^n]]' . "\n\n" . self::note('n', '@') . 'I',
        ];

        yield 'raw content that the profile writes as text' => [":index[a`@`{=latex}]\n\nI", '', ['profile' => 'article']];
        yield 'raw HTML that the profile writes as text' => [
            ':index[a`' . str_repeat('&', 6000) . "`{=html}]\n\nI",
            '',
            ['profile' => 'article', 'rawHtml' => true],
        ];
    }

    #[DataProvider('notCounted')]
    public function testWhatTheRenderDoesNotWriteDoesNotCount(string $source, string $child): void
    {
        self::assertSame(self::INDEXES, $this->indexes($source, $child, [])[1]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notCounted(): iterable
    {
        $top = "{#@}\n= Some\n\n{{ c }}\n\nI";

        yield 'a definition of the child with a fragment, in the parent' => ["{{ c }}\n\nI", ":index[[a][r]]\n\n[r]: #@\n"];
        yield 'a heading for an image' => [$top, ":index[![a][Some]]\n\n[Some]: /path\n"];
        yield 'a heading for a shortcut reference' => [$top, ":index[[Some]]\n\n[Some]: /path\n"];
        yield 'a later heading of the same text' => ["= Some\n\n" . $top, self::CHILD];
        yield 'a heading in an unused note' => [self::note('n', '@') . ":index[[a][Some]]\n\nI", ''];
        yield 'a heading in a note that only an unused snippet names' => [
            '{$s}: x[^n]' . "\n\n" . self::note('n', '@') . ":index[[a][Some]]\n\nI",
            '',
        ];

        yield 'a heading in a note whose key an included file defines again' => [
            "{{ c }}\n\n" . self::note('n', '@') . 'I',
            "x[^n]\n\n[^n]: own\n\n:index[[a][Some]]\n",
        ];

        yield 'a heading in a second note of the same key' => [
            "x[^n]\n\n[^n]: own\n\n" . self::note('n', '@') . ":index[[a][Some]]\n\nI",
            '',
        ];

        yield 'a later heading of the same note' => [
            "x[^n]\n\n[^n]: note\n\n  = Some\n\n  {#@}\n  = Some\n\n:index[[a][Some]]\n\nI",
            '',
        ];

        yield 'a heading in a note that only an unused note names' => [
            "[^m]: y[^n]\n\n" . self::note('n', '@') . ":index[[a][Some]]\n\nI",
            '',
        ];

        yield 'a heading in a note where the body has one' => [
            "x[^n]\n\n" . self::note('n', '@') . "{{ c }}\n\n= Some\n\nI",
            self::CHILD,
        ];
    }

    public function testAHeadingInTheFallbackOfAnExtensionCounts(): void
    {
        $names = ['carve.index', 'carve.indexTerm'];
        $options = Opts::of(['extensions' => $names, 'renderers' => array_fill_keys($names, 'standard')]);
        $source = ":index[[a][Some]]\n\n" . str_repeat("::: index\n:::\n\n", self::INDEXES);
        $heading = static fn (string $id): Heading => new Heading([new Text('Some')], 1, attrs: new Attributes($id));
        $held = new BlockExtension([$heading('short')], 'ex.held', [$heading(str_repeat('a', 30000))], '1');
        $document = Carve::parse($source, Opts::of(['extensions' => $names]));
        $tree = $document->withChildren([...$document->children, $held])
            ->withExtensions([...$document->extensions ?? [], new DocumentExtensionsItem('ex.held', false, '1', [])]);
        $html = Carve::render($tree, $options);

        self::assertStringContainsString('<h1 id="aaaa', $html);
        self::assertLessThan(1150000, strlen($html));
    }

    public function testEscapedRawContentDropsItsBidirectionalControls(): void
    {
        $html = Carve::render("a`x\u{202E}y`{=html}", Opts::of(['roundtrip' => true]));

        self::assertSame('<p>a<span data-carve-raw="html">xy</span></p>', $html);
    }

    /**
     * C2-N-092: a copy names the note of the file that defined the snippet, also where the definition is gone.
     */
    #[DataProvider('edits')]
    public function testANoteThatASnippetCopyNamesCountsAfterATransform(Closure $edit): void
    {
        $files = static function (array $children) use ($edit, &$files): array {
            return array_map(
                static fn (Node $node): Node => $node instanceof IncludeNode && $node->children !== null
                    ? $node->withChildren($files($node->children)) : $node,
                $edit($children),
            );
        };
        $transform = new DocumentTransform('edit', static fn (Document $view): Document => $view->withChildren($files($view->children)));
        $index = IndexTerms::bundle();
        $entry = ":index[[a][Some]]\n\nI";
        $long = self::note('n', '@');
        $source = '{$s}: x[^n]' . "\n\n" . '{{ c }}' . "\n\n{$long}{$entry}";
        $child = '{{ $s }}' . "\n\n[^n]: own\n";
        $html = Carve::renderWithDocumentTransforms(
            self::filled($source),
            [$transform, ...$index->transforms()],
            new Options(
                extensions: [$index],
                includes: new Includes(static fn (): IncludeResponse => new IncludeResponse(self::filled($child), 'c')),
            ),
        )->html;

        self::assertGreaterThan(900000, strlen($html));
        self::assertLessThan(1150000, strlen($html));
    }

    /**
     * @return iterable<string, array{\Closure}>
     */
    public static function edits(): iterable
    {
        $kept = static fn (Node $node): bool => !$node instanceof SnippetDefinition;

        yield 'removed definitions' => [static fn (array $all): array => array_values(array_filter($all, $kept))];
        yield 'moved definitions' => [
            static fn (array $all): array => [
                ...array_filter($all, $kept),
                ...array_filter($all, static fn (Node $node): bool => !$kept($node)),
            ],
        ];

        yield 'positions for the marks' => [
            static fn (array $all): array => array_map(
                static fn (Node $node): Node => $node instanceof Paragraph ? $node->withChildren(array_map(
                    static fn (Node $inside): Node => $inside instanceof FootnoteRef
                        ? $inside->withPos(new Position(1, 1, 1, 1, 0, 1)) : $inside,
                    $node->children,
                )) : $node,
                $all,
            ),
        ];

        yield 'copied includes' => [
            static fn (array $all): array => array_merge(...array_map(
                static fn (Node $node): array => $node instanceof IncludeNode ? [$node, $node] : [$node],
                $all,
            )),
        ];
    }

    /**
     * The two resolvers of the engine disagree on whether that heading comes before the body, so either may win.
     */
    public function testAHeadingBehindANoteOfAnIncludedFileCounts(): void
    {
        $source = '{{ c }}' . "\n\n{#@}\n= Some\n\n:index[[a][Some]]\n\n" . '{$s}: w' . "\n\n" . '{{ $s }}' . "\n\nI";
        [$bytes] = $this->indexes($source, self::note('n', 'short'), []);

        self::assertGreaterThan(900000, $bytes);
        self::assertLessThan(1150000, $bytes);
    }

    public function testAHeadingInARepeatedNoteOfAnIncludedFileDoesNotCountAfterAnother(): void
    {
        $child = self::note('n', 'short') . "[^n]: again\n\n  {#@}\n  = Some\n\n";
        [, $links] = $this->indexes('x[^n]' . "\n\n{{ c }}\n\n:index[[a][Some]]\n\nI", $child, []);

        self::assertSame(self::INDEXES, $links);
    }

    #[DataProvider('unusedSnippets')]
    public function testANoteThatOnlyAnUnusedSnippetNamesDoesNotCount(string $snippet, int $uses): void
    {
        $source = ":index[[a][Some]]\n\n{$snippet}\n\n[^n]: note\n\n  {#@}\n  = Some\n\nI";
        [, $links] = $this->indexes($source, '', []);

        self::assertSame($uses * self::INDEXES, $links);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function unusedSnippets(): iterable
    {
        yield 'another extension' => ['{$s}: :other[x[^n]]', 1];
        yield 'a later use of the entry' => ['{$s}: :index[[a][Some][^n]]', 2];
    }

    public function testALaterHeadingOfANoteOfAnIncludedFileDoesNotCount(): void
    {
        $child = "[^n]: note\n\n  {#short}\n  = Some\n\n  {#@}\n  = Some\n\n";
        [, $links] = $this->indexes('x[^n]' . "\n\n{{ c }}\n\n:index[[a][Some]]\n\nI", $child, []);

        self::assertSame(self::INDEXES, $links);
    }

    private static function filled(string $text): string
    {
        return strtr($text, ['@' => str_repeat('a', 30000), 'I' => str_repeat("::: index\n:::\n\n", self::INDEXES)]);
    }

    private static function note(string $key, string $id): string
    {
        return "[^{$key}]: note\n\n  {id=\"{$id}\"}\n  = Some\n\n";
    }

    /**
     * @param string $source With `@` for a long value and `I` for the indexes.
     * @param string $child
     * @param array<string, bool|string> $options
     *
     * @return array{int, int} The bytes of the page and its back-links.
     */
    private function indexes(string $source, string $child, array $options): array
    {
        $names = ['carve.index', 'carve.indexTerm'];
        $html = Carve::render(self::filled($source), Opts::of($options + [
            'extensions' => $names,
            'renderers' => array_fill_keys($names, 'standard'),
            'includes' => [
                'resolver' => static fn (array $request): array => $request['path'] === 'c'
                    ? ['text' => self::filled($child), 'id' => 'c'] : ['error' => 'not-found'],
            ],
        ]));

        return [strlen($html), substr_count($html, 'href="#idx-')];
    }
}
