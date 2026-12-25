<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-092: a mark or a reference in a snippet copy resolves in the file that holds the snippet definition, on every
 * path that renders HTML.
 */
final class SnippetCopyDefinitionFile7835Test extends TestCase
{
    /**
     * @param string $source
     * @param array<string, string> $files
     * @param string $body
     * @param list<string> $notes
     */
    #[DataProvider('documents')]
    public function testEveryPathReadsTheFileOfTheDefinition(string $source, array $files, string $body, array $notes): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            $files[$request->path],
            $request->path,
        ));
        $options = new Options(includes: $includes);
        $tree = Carve::parse($source, $options);
        $decoded = Carve::decodeTree(Carve::encodeTree($tree));
        $same = new DocumentTransform('same', static fn (Document $view): Document => $view);
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
            ...$view->children,
            new Paragraph([new Text('END')]),
        ]));
        $expected = $body . $this->section($notes);

        self::assertSame($expected, Carve::render($source, $options), 'render');
        self::assertSame($expected, Carve::renderWithDiagnostics($source, $options)->html, 'diagnostics');
        self::assertSame($expected, Carve::render($tree), 'tree');
        self::assertSame($expected, Carve::render($decoded), 'decoded tree');
        self::assertSame(
            $expected,
            Carve::render($source, new Options(includes: $includes, extensions: [IndexTerms::bundle()])),
            'extension',
        );
        self::assertSame($expected, Carve::renderWithDocumentTransforms($source, [$same], $options)->html, 'unchanged view');
        self::assertSame(
            $body . "\n<p>END</p>" . $this->section($notes),
            Carve::renderWithDocumentTransforms($source, [$append], $options)->html,
            'changed view',
        );
        self::assertSame($expected, Carve::renderDiff($tree, $tree), 'equal trees');
        self::assertSame(
            $body . "\n<ins class=\"carve-diff\">\n  <p>END</p>\n</ins>" . $this->section($notes),
            Carve::renderDiff($tree, Carve::parse($source . "\nEND\n", $options)),
            'diff',
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, list<string>}>
     */
    public static function documents(): iterable
    {
        $mark = static function (string $id, int $note): string {
            return '<a id="' . $id . '" href="#fn' . $note . '" role="doc-noteref"><sup>' . $note . '</sup></a>';
        };

        yield 'a snippet of the document in an included file' => [
            '{$s}: x[^n]' . "\n\n{{ a }}\n\n[^n]: of the document\n",
            ['a' => '{{ $s }}' . "\n\n[^n]: own\n"],
            '<p>x' . $mark('fnref1', 1) . '</p>',
            ['of the document'],
        ];

        yield 'a snippet of an included file in the document' => [
            "{{ a }}\n\n" . '{{ $s }}' . "\n\n[^n]: of the document\n",
            ['a' => '{$s}: x[^n]' . "\n\n[^n]: own\n"],
            '<p>x' . $mark('fnref1', 1) . '</p>',
            ['own'],
        ];

        yield 'a snippet that uses a snippet of another file' => [
            '{$s}: x[^n] {{ $t }}' . "\n\n{{ a }}\n\n[^n]: of the document\n",
            ['a' => '{$t}: y[^n]' . "\n\n{{ b }}\n\n[^n]: of a\n", 'b' => '{{ $s }}' . "\n\n[^n]: of b\n"],
            '<p>x' . $mark('fnref1', 1) . ' y' . $mark('fnref2', 2) . '</p>',
            ['of the document', 'of a'],
        ];

        yield 'a key that only the file of the use defines' => [
            '{$s}: x[^n] y[^m]' . "\n\n{{ a }}\n\n[^m]: of the document\n",
            ['a' => '{{ $s }}' . "\n\n[^n]: own\n"],
            '<p>x[^n] y' . $mark('fnref1', 1) . '</p>',
            ['of the document'],
        ];

        yield 'a link and an image beside a mark' => [
            '{$s}: [l][r] ![i][r] [^n]' . "\n\n{{ a }}\n\n{.root}\n[r]: /root\n\n[^n]: of the document\n",
            ['a' => '{{ $s }}' . "\n\n{.own}\n[r]: /own\n\n[^n]: own\n"],
            '<p><a href="/root" class="root">l</a> <img src="/root" alt="i" class="root"> ' . $mark('fnref1', 1) . '</p>',
            ['of the document'],
        ];

        yield 'an included link definition with attributes' => [
            "{{ a }}\n\n{.root}\n[r]: /root\n",
            ['a' => "[l][r]\n\n{.own}\n[r]: /own\n"],
            '<p><a href="/own" class="own">l</a></p>',
            [],
        ];

        yield 'an include that writes nothing' => [
            '{$s}: x[^n]' . "\n\n{{ a }}\n\n" . '{{ $s }}' . "\n\n[^n]: of the document\n",
            ['a' => "[^n]: own\n"],
            '<p>x' . $mark('fnref1', 1) . '</p>',
            ['of the document'],
        ];
    }

    public function testADiffPlacesTheHeadingsOfAnIncludeAsTheRenderDoes(): void
    {
        $options = new Options(includes: new Includes(
            static fn (): IncludeResponse => new IncludeResponse("= Two\n\nin two\n", 'a'),
        ));
        $source = "= One\n\n{{ a }}\n\nlast\n";

        self::assertSame(
            "<section id=\"One\">\n  <h1>One</h1>\n</section>\n<section id=\"Two\">\n  <h1>Two</h1>\n  <p>in two</p>\n"
                . "  <p>last</p>\n  <ins class=\"carve-diff\">\n    <p>END</p>\n  </ins>\n</section>",
            Carve::renderDiff(Carve::parse($source, $options), Carve::parse($source . "\nEND\n", $options)),
        );
    }

    public function testADiffWritesANoteInTheFormOfTheProfile(): void
    {
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse("a[^n]\n\n[^n]: note\n\n  ```=latex\n  RAW\n  ```\n")));
        $options = new Options(profile: RenderProfile::Article);
        $html = Carve::render($tree, $options);

        self::assertStringContainsString('RAW', $html);
        self::assertSame($html, Carve::renderDiff($tree, $tree, $options));
    }

    /**
     * @param list<string> $notes
     */
    private function section(array $notes): string
    {
        if ($notes === []) {
            return '';
        }
        $items = '';
        foreach ($notes as $i => $note) {
            $n = $i + 1;
            $items .= "    <li id=\"fn{$n}\">\n      <p>{$note}<a href=\"#fnref{$n}\" role=\"doc-backlink\""
                . " aria-label=\"Back to reference\">↩</a></p>\n    </li>\n";
        }

        return "\n<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n" . $items . "  </ol>\n</section>";
    }
}
