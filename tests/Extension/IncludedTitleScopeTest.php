<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-053, C2-N-054, C2-N-055, C2-N-092: the title a table of contents or a numbered cross-reference copies out of an
 * included file shows what the heading shows, on the readonly and on the engine path.
 */
final class IncludedTitleScopeTest extends TestCase
{
    /**
     * @return array<string, array{\MarkupCarve\Carve\Extension\Bundle, string, string}>
     */
    public static function copies(): array
    {
        return [
            'toc' => [Navigation::tableOfContents(), '', ''],
            'tocPlacement' => [Navigation::tocPlacement(), "::: toc\n:::\n\n", ''],
            'headingNumbers' => [Navigation::headingNumbers(), '', "\n\nSee </#Hi>.\n"],
        ];
    }

    #[DataProvider('copies')]
    public function testAnImageReference(Bundle $extension, string $before, string $after): void
    {
        $files = ['part' => "{#Hi}\n= Hi ![A][r]\n\n[r]: /local\n"];
        foreach (["[r]: /outer\n\n", ''] as $outer) {
            $html = $this->render($before . $outer . '{{ part }}' . $after, $files, [$extension]);

            self::assertSame(2, substr_count($html, '<img src="/local" alt="A">'));
            self::assertStringNotContainsString('/outer', $html);
            self::assertStringNotContainsString('![A][r]', $html);
        }
    }

    #[DataProvider('copies')]
    public function testTheAttributesOfTheDefinition(Bundle $extension, string $before, string $after): void
    {
        $files = ['part' => "{#Hi}\n= Hi ![A][r]\n\n{.c}\n[r]: /local \"T\"\n"];
        $html = $this->render($before . "[r]: /outer\n\n{{ part }}" . $after, $files, [$extension]);

        self::assertSame(2, substr_count($html, '<img src="/local" alt="A" title="T" class="c">'), $html);
    }

    #[DataProvider('copies')]
    public function testAnAbbreviation(Bundle $extension, string $before, string $after): void
    {
        $files = ['part' => "{#Hi}\n= Hi HTML\n\n*[HTML]: Local\n"];
        $html = $this->render($before . "*[HTML]: Outer\n\n{{ part }}" . $after, $files, [$extension]);

        self::assertSame(2, substr_count($html, '<abbr title="Local">HTML</abbr>'));
        self::assertStringNotContainsString('Outer', $html);
    }

    #[DataProvider('copies')]
    public function testAFootnoteReferenceIsLeftOutOfTheCopy(Bundle $extension, string $before, string $after): void
    {
        $files = ['part' => "{#Hi}\n= Hi ![A][r][^n]\n\n[r]: /local\n\n[^n]: Local\n"];
        $html = $this->render($before . "[^n]: Outer\n\n{{ part }}" . $after, $files, [$extension]);

        self::assertSame(2, substr_count($html, '<img src="/local" alt="A">'));
        self::assertSame(1, substr_count($html, 'doc-noteref'));
        self::assertStringContainsString('<p>Local', $html);
    }

    #[DataProvider('copies')]
    public function testASnippet(Bundle $extension, string $before, string $after): void
    {
        $part = "{\$s}: ![A][r] HTML\n\n{#Hi}\n= Hi {{ \$s }}\n\n[r]: /local\n\n*[HTML]: Local\n";
        $html = $this->render($before . "[r]: /outer\n\n{{ part }}" . $after, ['part' => $part], [$extension]);

        self::assertSame(2, substr_count($html, '<img src="/local" alt="A">'), $html);
        self::assertSame(2, substr_count($html, '<abbr title="Local">HTML</abbr>'), $html);
    }

    public function testASnippetOfTheIncludingFileKeepsItsFile(): void
    {
        $main = "[r]: /outer\n\n{\$s}: ![A][r]\n\n{{ part }}\n";
        $html = $this->render($main, ['part' => "= Hi {{ \$s }} ![A][r]\n\n[r]: /local\n"], [Navigation::tableOfContents()]);

        self::assertSame(2, substr_count($html, 'Hi <img src="/outer" alt="A"> <img src="/local" alt="A">'), $html);
    }

    public function testEveryDepthReadsItsOwnFile(): void
    {
        $files = [
            'mid' => "[r]: /mid\n\n{{ deep }}\n\n{{ bare }}\n",
            'deep' => "= Deep ![A][r]\n\n[r]: /deep\n",
            'bare' => "= Bare ![A][r]\n",
        ];
        $html = $this->render("[r]: /outer\n\n= Main ![A][r]\n\n{{ mid }}\n", $files, [Navigation::tableOfContents()]);

        self::assertSame(['/outer', '/deep', '/mid', '/outer', '/deep', '/mid'], $this->sources($html));
    }

    public function testAFileIncludedTwiceReadsEachSelection(): void
    {
        $two = "= One ![A][x]\n\n[x]: /1\n\n= Two ![A][x]\n\n[x]: /2\n";
        foreach (['{{ two @lines:1-3 }}' => ['/1', '/2'], '{{ two @lines:5-7 }}' => ['/2', '/1']] as $first => $sources) {
            $second = str_contains($first, '1-3') ? '{{ two @lines:5-7 }}' : '{{ two @lines:1-3 }}';
            $extensions = [Navigation::tableOfContents(), Navigation::headingNumbers(), Navigation::headingPermalinks()];
            $html = $this->render("{$first}\n\n{$second}\n", ['two' => $two], $extensions);

            self::assertSame([...$sources, ...$sources], $this->sources($html));
        }
    }

    public function testHeadingsWithOneIdKeepTheirOwnFile(): void
    {
        $files = ['a' => "{#h}\n= A ![A][r]\n\n[r]: /a\n", 'b' => "{#h}\n= B ![A][r]\n\n[r]: /b\n"];
        $html = $this->render("{{ a }}\n\n{{ b }}\n", $files, [Navigation::tableOfContents()]);

        self::assertSame(['/a', '/b', '/a', '/b'], $this->sources($html));
    }

    public function testAListInAnIncludedFileReadsEachHeadingInItsOwnFile(): void
    {
        $main = "[r]: /outer\n\n{{ list }}\n\n= Main ![A][r]\n\n{{ part }}\n";
        $files = ['list' => "::: toc\n:::\n\n[r]: /list\n", 'part' => "= Hi ![A][r]\n\n[r]: /local\n"];
        $html = $this->render($main, $files, [Navigation::tocPlacement()]);

        self::assertSame(['/outer', '/local', '/outer', '/local'], $this->sources($html));
    }

    public function testAnAuthoredLinkToTheHeadingIsNoCopy(): void
    {
        $main = "[r]: /outer\n\n::: toc\n[![A][r]](#Hi)\n:::\n\n{{ part }}\n";
        $html = $this->render($main, ['part' => "{#Hi}\n= Hi ![A][r]\n\n[r]: /local\n"], [Navigation::tocPlacement()]);

        self::assertSame(['/outer', '/local', '/local'], $this->sources($html));
    }

    public function testATreeWithOrWithoutPositions(): void
    {
        $source = "[r]: /outer\n\n{{ part }}\n";
        $part = "{\$s}: ![B][r]\n\n= Hi ![A][r] {{ \$s }}\n\n[r]: /local\n";
        $toc = new Options(extensions: [Navigation::tableOfContents(), Navigation::headingNumbers()]);
        foreach ([true, false] as $positions) {
            foreach ([$part, str_replace(' {{ $s }}', '', $part)] as $text) {
                $tree = Carve::parse($source, $this->options(['part' => $text], []), $positions);
                $html = Carve::render($tree, $toc);

                self::assertSame(['/local'], array_values(array_unique($this->sources($html))));
                self::assertSame($html, Engine::render(Engine::parse($source, $this->options(['part' => $text], []), $positions), $toc));
            }
        }
    }

    public function testTheResolverIsAskedOnce(): void
    {
        $asked = 0;
        $resolver = static function (IncludeRequest $request) use (&$asked): IncludeResponse {
            $asked++;

            return new IncludeResponse("= Hi ![A][r]\n\n[r]: /local\n", $request->path);
        };
        Carve::render("{{ part }}\n", new Options(
            extensions: [Navigation::tableOfContents(), Navigation::headingNumbers()],
            includes: new Includes(resolver: $resolver),
        ));

        self::assertSame(1, $asked);
    }

    /**
     * @return list<string>
     */
    private function sources(string $html): array
    {
        preg_match_all('/<img src="([^"]*)"/', $html, $found);

        return $found[1];
    }

    /**
     * The HTML of the readonly path, which the engine path writes too.
     *
     * @param string $source
     * @param array<string, string> $files
     * @param array<\MarkupCarve\Carve\Extension\Bundle> $extensions
     */
    private function render(string $source, array $files, array $extensions): string
    {
        $html = Carve::render($source, $this->options($files, $extensions));
        self::assertSame($html, Engine::render($source, $this->options($files, $extensions)));

        return $html;
    }

    /**
     * @param array<string, string> $files
     * @param array<\MarkupCarve\Carve\Extension\Bundle> $extensions
     */
    private function options(array $files, array $extensions): Options
    {
        return new Options(extensions: $extensions, includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
    }
}
