<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-219, C2-H-222: after an edit elsewhere, a diff without its change marks is the render of the after tree.
 */
final class DiffAfterSide8736Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'empty.crv' => "::: footnotes\n:::\n",
        'body.crv' => "::: footnotes\nIntro\n:::\n",
        'mark.crv' => "::: footnotes\nIntro[^1]\n:::\n",
        'abbr.crv' => "*[B]: bb\n",
        'snippet.crv' => "{\$s}: ss\n",
        'front.crv' => "---yaml\na: 1\n---\n\nq\n",
        'heading.crv' => "# Inc\n\ntext\n\n::: footnotes\nx\n:::\n",
        'nest.crv' => "{{ abbr.crv }}\n\n{{ snippet.crv }}\n\n{{ empty.crv }}\n",
        'defs.crv' => "*[B]: bb\n\n{\$s}: ss\n\n{\$t}: tt\n\n*[D]: dd\n",
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function documents(): iterable
    {
        $note = "\n\nb\n\n[^1]: n";

        yield 'an empty directive' => ["a[^1]\n\n::: footnotes\n:::" . $note];
        yield 'a directive with a body' => ["a[^1]\n\n::: footnotes\nIntro\n\n- x\n- y\n:::" . $note];
        yield 'a directive with a heading' => ["# H\n\na[^1]\n\n::: footnotes\n## Notes\n\nIntro\n:::" . $note];
        yield 'a directive with a note mark' => ["a[^1]\n\n::: footnotes\nIntro[^1]\n:::" . $note];
        yield 'a directive with a title' => ["a[^1]\n\n::: footnotes \"T\"\nIntro\n:::" . $note];
        yield 'a directive with a label' => ["a[^1]\n\n::: footnotes [L]\nIntro\n:::" . $note];
        yield 'a directive without notes' => ["a\n\n::: footnotes\nIntro\n:::\n\nb"];
        yield 'two directives' => ["a[^1]\n\n::: footnotes\nx\n:::\n\n::: footnotes\ny[^1]\n:::" . $note];
        yield 'a directive in a div' => ["a[^1]\n\n:::: box\n::: footnotes\ny[^1]\n:::\n::::" . $note];
        yield 'a directive in a quote' => ["a[^1]\n\n> ::: footnotes\n> y[^1]\n> :::" . $note];
        yield 'a directive in an item' => ["a[^1]\n\n- x\n\n  ::: footnotes\n  y[^1]\n  :::" . $note];
        yield 'definitions in a directive' => [
            "a[^1] A {{ \$v }}\n\n::: footnotes\nA {{ \$v }}\n:::\n\n*[A]: aa\n\n{\$v}: k" . $note,
        ];

        yield 'a snippet that holds a note mark in a directive' => [
            "{\$v}: k[^1]\n\na {{ \$v }}\n\n::: footnotes\n[x {{ \$v }}](/u)\n:::" . $note,
        ];

        foreach (['empty', 'body', 'mark', 'nest', 'heading'] as $file) {
            yield 'an included directive, ' . $file => ["a[^1]\n\n{{ " . $file . '.crv }}' . $note];
        }

        yield 'a directive behind an included one' => ["a[^1]\n\n{{ body.crv }}\n\n::: footnotes\nown\n:::" . $note];
        yield 'an include in a directive' => ["a[^1]\n\n::: footnotes\n{{ body.crv }}\n\n{{ defs.crv }}\n:::" . $note];
        yield 'an include in a quote' => ["a[^1]\n\n> {{ mark.crv }}" . $note];
        yield 'included snippets in a list' => ["- {{ snippet.crv }}\n- {{ nest.crv }}\n\n{\$c}: cc\n\nx {{ \$s }}"];
        yield 'abbreviations around an included one' => ["*[A]: aa\n\n{{ abbr.crv }}\n\n*[C]: cc\n\nA B C"];
        yield 'snippets around an included one' => [
            "{\$a}: aa\n\n{{ snippet.crv }}\n\n{\$c}: cc\n\n{{ \$a }} {{ \$s }} {{ \$c }}",
        ];

        yield 'included snippets alone' => ["{{ snippet.crv }}\n\nx {{ \$s }}"];
        yield 'runs of both kinds' => ["*[A]: aa\n\n{{ defs.crv }}\n\n*[C]: cc\n\n{\$c}: cc\n\nA B C D {{ \$s }} {{ \$t }}"];
        yield 'nested includes' => ["a[^1]\n\n*[A]: aa\n\n{\$a}: aa\n\n{{ nest.crv }}\n\n{\$c}: cc\n\nA B {{ \$s }}" . $note];
        yield 'definitions under a heading' => ["# H\n\n*[A]: aa\n\n{{ snippet.crv }}\n\n{\$c}: cc\n\n## I\n\nA"];
        yield 'definitions in a div' => ["*[A]: aa\n\n::: box\n*[B]: bb\n\n{\$v}: k\n:::\n\nA B {{ \$v }}"];
        yield 'frontmatter that stands later' => ["x\n\n---yaml\na: 1\n---\n\ny"];
        yield 'included frontmatter' => ["x\n\n{{ front.crv }}\n\ny"];
        yield 'a directive under a heading' => ["# H\n\na[^1]\n\n## I\n\n::: footnotes\nIntro\n\n- x\n:::" . $note];
    }

    #[DataProvider('documents')]
    public function testAnEditBeforeTheDocument(string $source): void
    {
        $this->assertAfterSide('edit me' . "\n\n" . $source, 'edit n me' . "\n\n" . $source);
    }

    #[DataProvider('documents')]
    public function testAnEditBehindTheDocument(string $source): void
    {
        $this->assertAfterSide($source . "\n\nedit me", $source . "\n\nedit n me");
    }

    public function testADefinitionThatAnIncludeAddsToAContainerIsMarked(): void
    {
        $options = new Options(roundtrip: true);
        $html = Carve::renderDiff($this->parse("> x\n"), $this->parse("> x\n>\n> {{ snippet.crv }}\n"), $options);

        self::assertStringContainsString("<ins class=\"carve-diff\">\n  <template data-carve-snippets", $html);
    }

    private function assertAfterSide(string $before, string $after): void
    {
        foreach ([false, true] as $roundtrip) {
            foreach ([false, true] as $sections) {
                foreach ([false, true] as $lines) {
                    $options = new Options(sections: $sections, roundtrip: $roundtrip, sourceLines: $lines);
                    $next = $this->parse($after);
                    $html = Carve::renderDiff($this->parse($before), $next, $options);
                    $side = (string)preg_replace(['~<del class="carve-diff">[^<]*</del>~', '~</?ins[^>]*>~'], '', $html);

                    self::assertSame(1, substr_count($html, '<ins class="carve-diff">'), $html);
                    self::assertSame(Carve::render($next, $options), $side, $html);
                }
            }
        }
    }

    private function parse(string $source): Document
    {
        return Carve::parse($source, new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(self::FILES[$request->path], $request->path),
        )));
    }
}
