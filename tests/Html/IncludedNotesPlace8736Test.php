<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-075, C2-H-158: an expanded include stands for its blocks where the first footnotes directive places the notes.
 */
final class IncludedNotesPlace8736Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'one.crv' => "::: footnotes\nin one\n:::\n",
        'two.crv' => "before\n\n{{ one.crv }}\n\nbehind\n",
        'rich.crv' => "# Part\n\np[^i] {{ \$s }}\n\n::: footnotes \"T\" [L]\nbody[^i]\n:::\n\n[^i]: inner\n\n{\$s}: sn\n\nq\n",
    ];

    /**
     * @return iterable<string, array{string, string, \MarkupCarve\Carve\Option\RenderProfile}>
     */
    public static function places(): iterable
    {
        $full = RenderProfile::Full;
        $own = "\n\n::: footnotes\nown\n:::";

        yield 'one level' => ['{{ one.crv }}', 'a, in one, notes, b', $full];

        yield 'two levels' => ['{{ two.crv }}', 'a, before, in one, notes, behind, b', $full];

        yield 'an included one before one of the document' => [
            '{{ two.crv }}' . $own,
            'a, before, in one, notes, behind, div, own, b',
            $full,
        ];

        yield 'an included one behind one of the document' => [
            trim($own) . "\n\n{{ two.crv }}",
            'a, own, notes, before, div, in one, behind, b',
            $full,
        ];

        yield 'an include in a container' => ["::: box\n{{ one.crv }}\n:::", 'a, div, in one, b, notes', $full];

        yield 'an include in a container before one of the document' => [
            "::: box\n{{ one.crv }}\n:::" . $own,
            'a, div, in one, own, notes, b',
            $full,
        ];

        yield 'an include that is not expanded' => ['{{ gone.crv }}' . $own, 'a, {{ gone.crv }}, own, notes, b', $full];

        yield 'a profile with directives' => ['{{ one.crv }}', 'a, in one, notes, b', RenderProfile::Article];

        yield 'a profile without them' => ['{{ one.crv }}', 'a[^1], {{ one.crv }}, b', RenderProfile::Comment];
    }

    #[DataProvider('places')]
    public function testPlace(string $source, string $expected, RenderProfile $profile): void
    {
        foreach ($this->renders("a[^1]\n\n" . $source . "\n\nb\n\n[^1]: n", ['profile' => $profile]) as $way => $html) {
            $html = (string)preg_replace('~<section role="doc-endnotes".*?</section>~s', '<p>notes</p>', $html);
            preg_match_all('~<p>([^<]*)|<(div) class="footnotes">~', $html, $found, PREG_SET_ORDER);

            self::assertSame($expected, implode(', ', array_map(static fn (array $match): string => $match[2] ?? $match[1], $found)), $way);
        }
    }

    /**
     * @return iterable<string, array{array<string, bool>, string}>
     */
    public static function layouts(): iterable
    {
        $ref = static fn (string $id, string $n, string $label = ''): string => '<a id="' . $id . '" href="#fn' . $n
            . '" role="doc-noteref"' . $label . '><sup>' . $n . '</sup></a>';

        yield 'plain' => [
            ['sections' => false],
            '<p>a' . $ref('fnref1', '1') . "</p>\n<h1 id=\"Part\">Part</h1>\n<p>p" . $ref('fnref2', '2') . " sn</p>\n"
            . '<p>body' . $ref('fnref2-2', '2') . "</p>\n" . self::section('', '', '', '') . "\n<p>q</p>\n<p>b</p>",
        ];

        yield 'sections' => [
            ['sections' => true],
            '<p>a' . $ref('fnref1', '1') . "</p>\n<section id=\"Part\">\n  <h1>Part</h1>\n  <p>p" . $ref('fnref2', '2') . " sn</p>\n"
            . '  <p>body' . $ref('fnref2-2', '2') . "</p>\n" . self::section('  ', '', '', '') . "\n  <p>q</p>\n  <p>b</p>\n</section>",
        ];

        $one = ' data-carve-footnote-label="1"';
        $two = ' data-carve-footnote-label="i"';

        yield 'roundtrip and source lines' => [
            ['sections' => false, 'roundtrip' => true, 'sourceLines' => true],
            '<p data-source-line="1">a' . $ref('fnref1', '1', $one) . "</p>\n"
            . "<h1 data-carve-generated-id id=\"Part\" data-source-line=\"1\">Part</h1>\n"
            . '<p data-source-line="3">p' . $ref('fnref2', '2', $two)
            . ' <span data-carve-snippet="1:inline:$s" data-carve-snippet-scope="include">sn</span></p>' . "\n"
            . '<p data-source-line="6">body' . $ref('fnref2-2', '2', $two) . "</p>\n"
            . self::section('', $one, $two, ' data-source-line=') . "\n"
            . "<template data-carve-snippets data-carve-snippet-scope=\"include\">{\$s}: sn</template>\n"
            . "<p data-source-line=\"13\">q</p>\n<p data-source-line=\"5\">b</p>",
        ];
    }

    /**
     * C2-H-156, C2-H-158: the title and the label of an included directive are those of the section.
     *
     * @param array<string, bool> $options
     * @param string $expected
     */
    #[DataProvider('layouts')]
    public function testLayout(array $options, string $expected): void
    {
        foreach ($this->renders("a[^1]\n\n{{ rich.crv }}\n\nb\n\n[^1]: n", $options) as $way => $html) {
            self::assertSame($expected, $html, $way);
        }
    }

    /**
     * The engine diff writes the notes of an included directive without losing its title or repeating an id.
     */
    public function testDiffWithADocumentTransform(): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            "::: footnotes \"Title\"\nin[^1]\n:::\n",
            $request->path,
        ));
        $same = new ExtensionDefinition('org.example.same', '1.0', documentTransform: static fn (Document $doc): Document => $doc);
        $parse = static fn (string $source): Document => Carve::parse($source, new Options(includes: $includes));
        foreach (['', "::: footnotes\n:::\n\n"] as $first) {
            $source = $first . "{{ one.crv }}\n\n%s\n\nb[^1]\n\n[^1]: note";
            $html = Carve::renderDiff(
                $parse(sprintf($source, 'old text')),
                $parse(sprintf($source, 'new text')),
                new Options(extensions: [$same]),
            );
            preg_match_all('/ id="([^"]*)"/', $html, $ids);

            self::assertStringContainsString('>Title</p>', $html);
            self::assertSame(array_unique($ids[1]), $ids[1], $html);
        }
    }

    private static function section(string $pad, string $one, string $two, string $line): string
    {
        $at = static fn (string $n): string => $line === '' ? '' : $line . '"' . $n . '"';
        $back = static fn (string $id, string $more = '', string $mark = ''): string => '<a href="#' . $id
            . '" role="doc-backlink" aria-label="Back to reference' . $more . '">↩' . $mark . '</a>';

        return $pad . implode("\n" . $pad, [
            '<section role="doc-endnotes" aria-labelledby="adm-1">',
            '  <p class="admonition-title" id="adm-1">T</p>',
            '  <p class="div-label">L</p>',
            '  <hr>',
            '  <ol>',
            '    <li id="fn1"' . $one . '>',
            '      <p' . $at('7') . '>n' . $back('fnref1') . '</p>',
            '    </li>',
            '    <li id="fn2"' . $two . '>',
            '      <p' . $at('9') . '>inner' . $back('fnref2', ' 1', '<sup>1</sup>') . ' '
                . $back('fnref2-2', ' 2', '<sup>2</sup>') . '</p>',
            '    </li>',
            '  </ol>',
            '</section>',
        ]);
    }

    /**
     * @param string $source
     * @param array<string, mixed> $render
     *
     * @return array<string, string>
     */
    private function renders(string $source, array $render): array
    {
        $includes = new Includes(static function (IncludeRequest $request): ?IncludeResponse {
            $file = self::FILES[$request->path] ?? null;

            return $file === null ? null : new IncludeResponse($file, $request->path);
        });
        $tree = Carve::parse($source, new Options(includes: $includes));

        return [
            'source' => Carve::render($source, new Options(...$render, includes: $includes)),
            'tree' => Carve::render($tree, new Options(...$render)),
            'engine' => Engine::render($source, new Options(...$render, includes: $includes)),
        ];
    }
}
