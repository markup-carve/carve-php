<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-175, C2-W-125: the link or span around a ruby reads back (carve#7176, port of carve-js
 * test/writer-ruby-owner-readback.test.ts).
 */
final class RubyOwnerReadback7176Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array{list<array<string, mixed>>, list<array<string, mixed>>} ...$pairs
     *
     * @return array<string, mixed>
     */
    private static function ruby(array ...$pairs): array
    {
        return [
            'type' => 'ruby',
            'pairs' => array_map(static fn (array $p): array => ['type' => 'ruby_pair', 'base' => $p[0], 'annotation' => $p[1]], $pairs),
        ];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function span(array ...$children): array
    {
        return ['type' => 'span', 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function link(array ...$children): array
    {
        return ['type' => 'link', 'href' => '/u', 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function smallCaps(array ...$children): array
    {
        return ['type' => 'small_caps', 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function emphasis(array ...$children): array
    {
        return ['type' => 'emphasis', 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function doc(array ...$children): array
    {
        return ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return list<string>
     */
    private static function paths(array $tree): array
    {
        return array_map(static fn ($d): string => (string)$d->path, Carve::writeWithDiagnostics(Opts::doc($tree))->diagnostics);
    }

    /**
     * @return list<string>
     */
    private static function readTypes(string $source): array
    {
        $read = Carve::parse($source)->children[0] ?? null;

        return array_map(static fn ($n): string => $n->type()->value, $read->children ?? []);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function spanTrees(): array
    {
        return [
            'a closer in one pair and an opener in the next' => [
                self::doc(self::span(self::ruby([[self::text('c')], [self::text('x]')]], [[self::text('a[b')], []]))),
                "[c(x\\])a\\[b()]{}\n",
            ],
            'a span nested in a base' => [
                self::doc(self::span(self::ruby([[self::span(self::text('x]'))], [self::text('y')]]))),
                "[[x\\]]{}(y)]{}\n",
            ],
            'a lone opener in a base and one behind the ruby' => [
                self::doc(self::span(self::ruby([[self::text('p[')], [self::text('x')]]), self::text('a[b'))),
                "[p\\[(x)a\\[b]{}\n",
            ],
            'a lone opener in a base and a pair in the annotation' => [
                self::doc(self::span(self::ruby([[self::text('a[b')], [self::text('a[b]c')]]))),
                "[a\\[b(a[b]c)]{}\n",
            ],
            'a closer in a base and an opener behind it' => [
                self::doc(self::span(self::ruby([[self::text('q]r')], [self::text('*a*')]]), self::text('p['))),
                "[q\\]r(\\*a*)p\\[]{}\n",
            ],
            'a link nested in a base and a closer behind it' => [
                self::doc(self::span(self::ruby([[self::link(self::text('[y'))], [self::text('x]')]]), self::text('a\\]'))),
                "[[\\[y](/u)(x\\])a\\\\\\]]{}\n",
            ],
        ];
    }

    /**
     * @param array<string, mixed> $tree
     * @param string $expected
     */
    #[DataProvider('spanTrees')]
    public function testKeepsTheSpan(array $tree, string $expected): void
    {
        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame($expected, $written->source);
        $this->assertSame(['/children/0/children/0/children/0'], self::paths($tree));
        $this->assertSame(['span'], self::readTypes($written->source));
    }

    public function testKeepsTheSpanWhereStrongPairTextStandsBeforeALoneOpener(): void
    {
        $tree = self::doc(self::span(self::text('x]'), self::ruby([[self::text('*a*')], [self::text('[')]])));

        $this->assertSame("[x\\]\\*a*(\\[)]{}\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
        $this->assertSame(['/children/0/children/0/children/1'], self::paths($tree));
    }

    public function testKeepsTheSpanAroundARubyNestedInABase(): void
    {
        $inner = self::ruby([[self::text('q]r')], [self::text('[')]]);
        $tree = self::doc(self::span(self::text('x]'), self::ruby([[$inner], []], [[self::text('[y')], [self::text('[y')]])));

        $this->assertSame("[x\\]q\\]r(\\[)()\\[y(\\[y)]{}\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
        $this->assertSame(
            ['/children/0/children/0/children/1', '/children/0/children/0/children/1/pairs/0/base/0'],
            self::paths($tree),
        );
    }

    public function testKeepsALinkWithPairTextThatBracketsTheNextPair(): void
    {
        $tree = self::doc(self::link(self::ruby([[self::text('c')], [self::text('x]')]], [[self::text('a[b')], []])));

        $this->assertSame("[c(x\\])a\\[b()](/u)\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
        $this->assertSame(['/children/0/children/0/children/0'], self::paths($tree));
    }

    public function testGivesTheLinkNoSecondLinkFromALoneOpenerAndCloserInTwoPairs(): void
    {
        $tree = self::doc(self::link(self::ruby([[self::text('a')], [self::text('p[')]], [[self::text('x]')], []])));
        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame("[a(p\\[)x\\]()](/u)\n", $written->source);
        $this->assertSame(['/children/0/children/0/children/0'], self::paths($tree));
        $this->assertSame(['link'], self::readTypes($written->source));
    }

    public function testReadsTheSpanInsideTheRubyBackWhereNothingIsAroundIt(): void
    {
        $tree = self::doc(self::ruby([[self::span(self::text('x]'))], [self::text('y')]]));

        $this->assertSame("[x\\]]{}(y)\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
        $this->assertSame(['span', 'text'], self::readTypes("[x\\]]{}(y)\n"));
    }

    public function testKeepsTheSpanAroundSmallCapsWrittenAsTheirContent(): void
    {
        $tree = self::doc(self::span(self::smallCaps(self::text('x]')), self::smallCaps(self::text('a[b'))));

        $this->assertSame("[x\\]a\\[b]{}\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
        $this->assertSame(['/children/0/children/0/children/0', '/children/0/children/0/children/1'], self::paths($tree));
    }

    public function testWritesAGroupWithARubyAsTheGroupWithTheRubyAsItsText(): void
    {
        $withRuby = self::doc(
            self::link(self::text('x'), self::ruby([[self::emphasis(self::text('a[b'))], [self::text(']')]]), self::text(']')),
            self::text('x]'),
        );
        $asText = self::doc(
            self::link(self::text('x'), self::emphasis(self::text('a[b')), self::text('(])'), self::text(']')),
            self::text('x]'),
        );

        // C2-W-069 Stage B: the emphasis before `(])` takes its braced form, in the ruby (carve#8612) as in text.
        WrittenAs::assert("[x{/a[b/}(])\\]](/u)x]\n", Carve::writeWithDiagnostics(Opts::doc($withRuby))->source);
        WrittenAs::assert("[x{/a[b/}(])\\]](/u)x]\n", Carve::writeWithDiagnostics(Opts::doc($asText))->source);
    }

    public function testEscapesATextOutsideARubyAsBeforeAfterItStoodInARubyOfAnEarlierWrite(): void
    {
        $code = self::text('`c`');
        $outside = self::doc(self::link($code, self::text(']')));
        $alone = Carve::writeWithDiagnostics(Opts::doc($outside))->source;
        Carve::writeWithDiagnostics(Opts::doc(self::doc(self::span(self::ruby([[$code], [self::text('x]')]])))));

        $this->assertSame($alone, Carve::writeWithDiagnostics(Opts::doc($outside))->source);
    }

    public function testEscapesTheTextOfASpanNestedInABaseAsItsOwnContent(): void
    {
        $tree = self::doc(self::ruby([[self::span(self::text('*a*'))], [self::text('x')]]));
        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame("[\\*a*]{}(x)\n", $written->source);
        $this->assertSame(['/children/0/children/0'], self::paths($tree));
        $nested = Carve::parse($written->source)->children[0]->children[0] ?? null;
        $this->assertSame(['text'], array_map(static fn ($n): string => $n->type()->value, $nested->children ?? []));
    }

    public function testGivesPairTextThePairedMarkEscapesOfOtherText(): void
    {
        $tree = self::doc(self::span(self::ruby([[self::text('`c`')], [self::text('x]')]])));

        $this->assertSame("[\\`c\\`(x\\])]{}\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
    }
}
