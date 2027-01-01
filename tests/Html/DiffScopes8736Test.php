<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use Generator;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A diff reads each key in the scope of its file and tells a changed notes section from one with other title numbers.
 */
final class DiffScopes8736Test extends TestCase
{
    /**
     * @return \Generator<string, array{string, array<string, string>}>
     */
    public static function unchanged(): Generator
    {
        yield 'an abbreviation of both files' => [
            "*[API]: parent\n\nAPI\n\n{{ part }}",
            ['part' => "*[API]: local\n\nAPI\n"],
        ];

        yield 'an abbreviation of the included file alone' => ["API\n\n{{ part }}", ['part' => "*[API]: local\n\nAPI\n"]];
        yield 'one file with two parents' => [
            "{{ one }}\n\n{{ two }}",
            ['one' => "*[API]: one\n\n{{ leaf }}\n", 'two' => "*[API]: two\n\n{{ leaf }}\n", 'leaf' => "API\n"],
        ];

        yield 'a footnote of the including file' => [
            "a\n\n{{ part }}",
            ['part' => "[^1]: outer\n\n{{ leaf }}\n", 'leaf' => "text[^1]\n"],
        ];

        yield 'a link of the including file' => [
            "[k]: /main\n\n{{ part }}",
            ['part' => "[k]: /part\n\n{{ leaf }}\n", 'leaf' => "[x][k]\n\n> [y][k]\n"],
        ];

        yield 'an include in a container' => [
            "[k]: /main\n\n> {{ part }}",
            ['part' => "[k]: /part\n\n[x][k]\n"],
        ];

        $raw = "```=html\n<section role=\"doc-endnotes\">my notes</section>\n```";

        yield 'a raw section like the notes' => [$raw . "\n\nb", []];
        yield 'a raw section before notes' => ["b[^1]\n\n[^1]: n\n\n" . $raw, []];
        yield 'a raw section in a note' => ["b[^1]\n\n[^1]: n\n\n  " . str_replace("\n", "\n  ", $raw), []];
        yield 'an included title' => ["a[^1]\n\n{{ part }}\n\n[^1]: n", ['part' => "::: footnotes \"Title\" [L]\nin\n:::\n"]];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     */
    #[DataProvider('unchanged')]
    public function testAnEditAroundTheDocumentKeepsTheRest(string $source, array $files): void
    {
        foreach ([false, true] as $transform) {
            $options = $this->options($transform);
            foreach (["edit %s me\n\n" . $source, $source . "\n\nedit %s me"] as $around) {
                $next = $this->parse(sprintf($around, 'new'), $files);
                $html = Carve::renderDiff($this->parse(sprintf($around, 'old'), $files), $next, $options);

                self::assertSame(1, substr_count($html, '<del'), $html);
                self::assertSame(
                    Carve::render($next, $options),
                    preg_replace('~<del class="carve-diff">.*?</del>|</?ins[^>]*>~', '', $html),
                );
            }
        }
    }

    /**
     * @return \Generator<string, array{string, array<string, string>}>
     */
    public static function changed(): Generator
    {
        yield 'a link definition of the title' => ["a[^1]\n\n::: footnotes \"T [x][k]\"\n:::\n\n[^1]: n\n\n[k]: #part-%d", []];
        yield 'a link of the title' => ["a[^1]\n\n::: footnotes \"T [x](#adm-%d)\"\n:::\n\n[^1]: n", []];
        yield 'a link definition of an included note' => [
            "edit %d\n\n{{ part }}",
            ['part' => "b[^1]\n\n[^1]: [x][k]\n\n[k]: #part-%d\n"],
        ];

        yield 'an id in a note' => ["a[^1]\n\n[^1]: n [x]{#part-%d}", []];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     */
    #[DataProvider('changed')]
    public function testANumberedTargetOfTheAuthorIsAChange(string $source, array $files): void
    {
        foreach ([false, true] as $transform) {
            foreach (['', "::: note \"New\"\nx\n:::\n\n"] as $shift) {
                [$old, $next] = array_map(fn (int $number): Document => $this->parse(
                    ($number === 2 ? $shift : '') . sprintf($source, $number),
                    array_map(static fn (string $file): string => sprintf($file, $number), $files),
                ), [1, 2]);
                $html = Carve::renderDiff($old, $next, $this->options($transform));

                self::assertMatchesRegularExpression('~<del class="carve-diff">\s*<section role="doc-endnotes"~', $html);
                self::assertMatchesRegularExpression('~<ins class="carve-diff">\s*<section role="doc-endnotes"~', $html);
            }
        }
    }

    public function testTheNotesHoldTheCodeOfTheHost(): void
    {
        foreach ([false, true] as $transform) {
            $options = $this->options($transform, static fn (): string => "<b>\nhost</b>");
            $source = "%s[^1]\n\n# H\n\n::: footnotes\n:::\n\n[^1]: n\n\n  ```\n  c\n  ```";
            $next = $this->parse(sprintf($source, 'new'), []);
            $html = Carve::renderDiff($this->parse(sprintf($source, 'old'), []), $next, $options);

            self::assertStringEndsWith((string)strstr(Carve::render($next, $options), '<a id="fnref1"'), $html);
        }
    }

    private function options(bool $transform, ?Closure $code = null): Options
    {
        $same = new ExtensionDefinition('org.example.same', '1.0', documentTransform: static fn (Document $doc): Document => $doc);

        return new Options(rawHtml: true, codeBlockRenderer: $code, extensions: $transform ? [$same] : []);
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     */
    private function parse(string $source, array $files): Document
    {
        return Carve::parse($source, new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        )));
    }
}
