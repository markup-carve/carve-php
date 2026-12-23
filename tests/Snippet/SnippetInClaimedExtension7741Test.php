<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #7741: a changed snippet in a claimed extension shows in the diff (C2-H-219, C2-H-221), and a copy a transform
 * changed keeps its roundtrip carrier (C2-H-215). The expected output is that of carve-js.
 */
final class SnippetInClaimedExtension7741Test extends TestCase
{
    /**
     * @var string
     */
    private const GLOSSARY = "\n\n::: glossary\n:: API\n: An.\n:::\n";

    /**
     * @var string
     */
    private const LINK = '<a href="#gloss-API" class="term">API</a>';

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function diffs(): array
    {
        $snippet = '{$s}: API' . "\n\n";
        $rest = '{$s}: REST' . "\n\n";
        $changed = static fn (string $old, string $new): string => '<del class="carve-diff">' . $old . '</del>'
            . '<ins class="carve-diff">' . $new . '</ins>';
        $term = static fn (string $text): string => '<span class="term">' . $text . '</span>';

        return [
            'whole slot' => [
                $snippet . 'See :term[{{ $s }}].', $rest . 'See :term[{{ $s }}].',
                'See ' . $changed($term('API'), $term('REST')) . '.',
            ],
            'part of the slot' => [
                $snippet . 'See :term[a {{ $s }} b].', $rest . 'See :term[a {{ $s }} b].',
                'See ' . $changed($term('a API b'), $term('a REST b')) . '.',
            ],
            'below another node' => [
                $snippet . 'See *:term[{{ $s }}]*.', $rest . 'See *:term[{{ $s }}]*.',
                'See <strong>' . $changed($term('API'), $term('REST')) . '</strong>.',
            ],
            'core extension' => [
                $snippet . 'See :b[{{ $s }}].', $rest . 'See :b[{{ $s }}].',
                'See <span class="ext-b">' . $changed('API', 'REST') . '</span>.',
            ],
            'link title' => [
                'See [x](/u "a").', 'See [x](/u "b").',
                'See ' . $changed('<a href="/u" title="a">x</a>', '<a href="/u" title="b">x</a>') . '.',
            ],
        ];
    }

    #[DataProvider('diffs')]
    public function testADiffShowsTheChange(string $before, string $after, string $html): void
    {
        $read = Opts::of(['extensions' => ['carve.term']]);
        [$old, $new] = [Carve::parse($before . "\n", $read), Carve::parse($after . "\n", $read)];
        self::assertSame('<p>' . $html . '</p>', Carve::renderDiff($old, $new, self::options(['carve.term'])));
    }

    public function testTheEnginePathShowsAChangedTitle(): void
    {
        [$old, $new] = [Carve::parse('[x](/u "a")' . "\n"), Carve::parse('[x](/u "b")' . "\n")];
        self::assertSame(
            '<p><del class="carve-diff"><a href="/u" title="a">x</a></del>'
            . '<ins class="carve-diff"><a href="/u" title="b">x</a></ins></p>',
            DiffRenderer::render(TypedSources::internal($old), TypedSources::internal($new), []),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function copies(): array
    {
        $use = "\n\n" . 'See {{ $s }}.';

        return [
            'claimed extension' => ['{$s}: :term[API]' . $use, 'See <span data-carve-snippet="1:inline:$s">' . self::LINK . '</span>.'],
            'one element' => [
                '{$s}: *:term[API]*' . $use, 'See <strong data-carve-snippet="1:inline:$s">' . self::LINK . '</strong>.',
            ],
            'two copies' => [
                '{$s}: :term[API]' . "\n\n" . 'A {{ $s }} and {{ $s }}.', 'A <span data-carve-snippet="1:inline:$s">' . self::LINK
                    . '</span> and <span data-carve-snippet="2:inline:$s">' . self::LINK . '</span>.',
            ],
            'nested copies' => [
                '{$s}: *{{ $t }}*' . "\n" . '{$t}: :term[API]' . $use, 'See <strong data-carve-snippet="1:inline:$s">'
                    . '<span data-carve-snippet="2:inline:$t">' . self::LINK . '</span></strong>.',
            ],
            'in a claimed slot' => [
                '{$s}: a :term[API]' . "\n\n" . 'See :term[{{ $s }}].', 'See <span class="term">'
                    . '<span data-carve-snippet="1:inline:$s">a ' . self::LINK . '</span></span>.',
            ],
        ];
    }

    #[DataProvider('copies')]
    public function testARoundtripRenderKeepsTheCarrier(string $source, string $html): void
    {
        $extensions = ['carve.glossary', 'carve.term'];
        $options = self::options($extensions, true);
        $source .= self::GLOSSARY;
        $tree = Carve::parse($source, Opts::of(['extensions' => $extensions]));
        self::assertStringContainsString('<p>' . $html . '</p>', Carve::render($source, $options));
        self::assertStringContainsString('<p>' . $html . '</p>', Carve::render($tree, $options));
    }

    /**
     * An import replaces the content of a carrier with the use, so a carrier on other content loses it.
     */
    public function testNoCarrierMovesToOtherContent(): void
    {
        $bundle = Navigation::linkPolicy(deniedDomains: ['bad.org'], rel: ['nofollow']);
        $source = '{$x}: [hello](https://bad.org)' . "\n\n" . 'See {{ $x }}<https://ok.org>.';
        self::assertStringEndsWith(
            '<p>See hello<a href="https://ok.org" rel="nofollow">https://ok.org</a>.</p>',
            Carve::render($source, new Options(extensions: [$bundle], roundtrip: true)),
        );
    }

    public function testAWrapperOfACopyGetsNoCarrier(): void
    {
        $wrap = new DocumentTransform('wrap', static fn (Document $view): Document => (
            new ChildListRewriter(static fn (array $nodes): array => array_map(
                static fn (Node $node): Node => $node instanceof Span ? new Span([new Span([$node])]) : $node,
                $nodes,
            ), enter: static fn (Node $node): bool => !$node instanceof Span)
        )->document($view));
        $source = '{$s}: [API]{}' . "\n\n" . 'See {{ $s }}.';
        $html = Carve::renderWithDocumentTransforms($source, [$wrap], new Options(roundtrip: true))->html;
        self::assertStringEndsWith('<p>See <span><span><span data-carve-snippet="1:inline:$s">API</span></span></span>.</p>', $html);
    }

    /**
     * @param array<string> $extensions
     * @param bool $roundtrip
     */
    private static function options(array $extensions, bool $roundtrip = false): Options
    {
        $renderers = array_fill_keys($extensions, 'standard');

        return Opts::of(['extensions' => $extensions, 'renderers' => $renderers, 'roundtrip' => $roundtrip]) ?? new Options();
    }
}
