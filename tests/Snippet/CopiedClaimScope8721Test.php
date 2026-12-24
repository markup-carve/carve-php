<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-092: a copied claim reads with the definitions of the file that holds the snippet definition
 * (markup-carve/carve 8721).
 */
final class CopiedClaimScope8721Test extends TestCase
{
    /**
     * @var string
     */
    private const CLAIM = ':wiki[P|[x][r] ABC]';

    /**
     * @var string
     */
    private const FENCE = "```mermaid\ng\n```\n^ Cap ";

    private const USE = self::FENCE . '{{ $s }}' . "\n";

    public function testTheCopyTakesTheDefinitionsOfItsFile(): void
    {
        $child = '{$s}: ' . self::CLAIM . "\n\n[r]: /child\n\n*[ABC]: Child\n";

        self::assertSame(
            ['Cap <span class="ext-wiki">P|<a href="/child">x</a> <abbr title="Child">ABC</abbr></span>'],
            $this->captions("{{ child.crv }}\n\n" . self::USE, ['child.crv' => $child]),
        );
    }

    /**
     * @param string $main
     * @param array<string, string> $files The file of the snippet also holds the claim written in place.
     */
    #[DataProvider('layouts')]
    public function testTheCopyReadsAsTheClaimInItsFile(string $main, array $files): void
    {
        $captions = $this->captions($main, $files);

        self::assertCount(2, $captions);
        self::assertSame($captions[0], $captions[1]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function layouts(): iterable
    {
        $snippet = '{$s}: ' . self::CLAIM . "\n";
        $own = "\n[r]: /child\n\n*[ABC]: Child\n";
        $root = "[r]: /root\n\n*[ABC]: Root\n\n";
        $place = "\n" . self::FENCE . self::CLAIM . "\n";
        $use = "\n" . self::USE;
        $other = "[r]: /d\n\n*[ABC]: D\n";

        yield 'its own definitions first' => [$root . "{{ c }}\n" . $use, ['c' => $snippet . $own . $place]];
        yield 'then those around it' => [$root . "{{ c }}\n" . $use, ['c' => $snippet . $place]];
        yield 'two levels' => ["*[ABC]: Root\n\n{{ b }}\n" . $use, ['b' => "[r]: /b\n\n{{ c }}\n", 'c' => $snippet . $place]];
        yield 'not those of an inner file' => ["{{ c }}\n" . $use, ['c' => $snippet . "\n{{ d }}\n" . $place, 'd' => $other]];
        yield 'not those of a file beside it' => ["{{ d }}\n\n{{ c }}\n" . $use, ['c' => $snippet . $place, 'd' => $other]];
        yield 'a quoted include' => ["> {{ c }}\n" . $use, ['c' => $snippet . $own . $place]];
        yield 'a use in another file' => ["{{ c }}\n\n{{ d }}\n", ['c' => $snippet . $own . $place, 'd' => "*[ABC]: D\n" . $use]];
    }

    /**
     * @param string $claim
     */
    #[DataProvider('claims')]
    public function testTheViewHoldsWhatTheClaimWrittenInPlaceGives(string $claim): void
    {
        $source = '{$s}: ' . $claim . "\n\n[r]: /u\n\n*[ABC]: Long\n\n" . self::USE . "\n" . self::FENCE . $claim . "\n";
        $view = json_decode(Carve::renderView($source, $this->options([]))->json(), true, 512, JSON_THROW_ON_ERROR);
        $spans = $this->spans($view);

        self::assertCount(2, $spans);
        self::assertSame($this->withoutPositions($spans[1]), $spans[0]);
        self::assertStringContainsString('"type":"link"', (string)json_encode($spans[0]));
        self::assertStringContainsString('"expansion":"Long"', (string)json_encode($spans[0]));
    }

    public function testTheViewChargesTheClaimInProseApartFromTheOneInACaption(): void
    {
        $source = '{$s}: :wiki[P|*a* *b* *c*]' . "\n\n" . self::USE . "\n" . 'Text {{ $s }}' . "\n";
        Expander::$testLimits = ['snippetNodes' => 12];
        try {
            $view = Carve::renderView($source, $this->options([]))->json();
            $html = Carve::render($source, $this->options([]));
        } finally {
            Expander::$testLimits = null;
        }

        self::assertStringNotContainsString('{{ $s }}', $html);
        self::assertStringNotContainsString('{{ $s }}', $view);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function claims(): iterable
    {
        yield 'a wiki link' => [':wiki[P|[r] ABC [x][r]]'];
        yield 'nested content' => [':wiki[P|*[a /b/][r]* {+ABC+} ![i][r]]'];
        yield 'a citation' => [':cite[a, [x][r] ABC]'];
    }

    /**
     * @param string $main
     * @param array<string, string> $files
     *
     * @return list<string>
     */
    private function captions(string $main, array $files): array
    {
        preg_match_all('~<figcaption>(.*)</figcaption>~', Carve::render($main, $this->options($files)), $found);

        return $found[1];
    }

    /**
     * @param array<string, string> $files
     */
    private function options(array $files): Options
    {
        return Opts::of([
            'extensions' => [FencedRender::mermaid(), 'carve.wiki', 'carve.cite'],
            'renderers' => ['carve.wiki' => 'standard', 'carve.cite' => 'standard'],
            'includes' => [

                'resolver' => static fn (array $request): array => isset($files[$request['path']])
                ? ['text' => $files[$request['path']], 'id' => $request['path']] : ['error' => 'not-found'],
            ],
        ]);
    }

    /**
     * The children of each wiki or citation span, in document order.
     *
     * @param mixed $value
     *
     * @return list<mixed>
     */
    private function spans(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (in_array($value['attrs']['classes'][0] ?? null, ['ext-wiki', 'ext-cite'], true)) {
            return [$value['children']];
        }

        return array_merge([], ...array_map($this->spans(...), array_values($value)));
    }

    private function withoutPositions(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos']);

        return array_map($this->withoutPositions(...), $value);
    }
}
