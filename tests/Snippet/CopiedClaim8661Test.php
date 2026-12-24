<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-091: the copy in a claimed caption reads as the text written there (markup-carve/carve 8661).
 */
final class CopiedClaim8661Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function claims(): array
    {
        return [
            'index' => [':index[a]', '<span class="ext-index">a</span>'],
            'empty index' => [':index[]', '<span class="ext-index"></span>'],
            'index with fields' => [':index[*a* b]{.k :fr}', '<span class="ext-index k" lang="fr"><strong>a</strong> b</span>'],
            'wiki in index' => [
                ':index[:wiki[P|*T*]]', '<span class="ext-index"><span class="ext-wiki">P|<strong>T</strong></span></span>',
            ],
            'wiki with a label' => [':wiki[P|T]', '<span class="ext-wiki">P|T</span>'],
            'wiki without a target' => [':wiki[|x]', '<span class="ext-wiki">|x</span>'],
            'link reference' => [':wiki[P|[x][r]]', '<span class="ext-wiki">P|<a href="/u">x</a></span>'],
            'abbreviation' => [':wiki[P|ABC]', '<span class="ext-wiki">P|<abbr title="abc">ABC</abbr></span>'],
            'citation' => [':cite[a, *p*. 4]', '<span class="ext-cite">a, <strong>p</strong>. 4</span>'],
        ];
    }

    #[DataProvider('claims')]
    public function testACopyReadsAsWritten(string $written, string $html): void
    {
        $fence = "```mermaid\ngraph\n```\n^ Cap ";
        $source = '{$s}: ' . $written . "\n\n[r]: /u\n\n*[ABC]: abc\n\n"
            . $fence . '{{ $s }}' . " z\n\n" . $fence . $written . " z\n";
        $options = Opts::of(['extensions' => ['carve.fencedRender.mermaid', 'carve.index', 'carve.wiki', 'carve.cite']]);

        self::assertSame(2, substr_count(Carve::render($source, $options), '<figcaption>Cap ' . $html . ' z</figcaption>'));
    }

    /**
     * C2-N-094: the copy costs the content that is read back, so the use past the budget is written as its source text.
     */
    public function testTheContentReadBackIsChargedToTheBudget(): void
    {
        $source = '{$s}: :wiki[P|' . implode(' ', array_fill(0, 2000, '*a*')) . "]\n\n```mermaid\ngraph\n```\n^ Cap "
            . implode(' ', array_fill(0, 300, '{{ $s }}')) . "\n";
        $html = Carve::render($source, Opts::of(['extensions' => ['carve.fencedRender.mermaid', 'carve.wiki']]));

        self::assertSame(4, substr_count($html, '<span class="ext-wiki">'));
        self::assertSame(296, substr_count($html, '{{ $s }}'));
    }
}
