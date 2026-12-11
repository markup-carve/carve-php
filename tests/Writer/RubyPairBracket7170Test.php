<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-175, C2-W-125: ruby pair text keeps the bracket escapes of the link or span label it stands in (carve#7170,
 * port of carve-js test/writer-ruby-pair-bracket-7170.test.ts).
 */
final class RubyPairBracket7170Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<array<array<string, mixed>>> ...$pairs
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
    private static function link(array ...$children): array
    {
        return ['type' => 'link', 'href' => '/u', 'children' => $children];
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
     * @return array<string>
     */
    private static function paths(array $tree): array
    {
        $diagnostics = Carve::writeWithDiagnostics(Opts::document($tree))->diagnostics;

        return array_map(static fn ($d): string => $d->code->value . ' ' . $d->path, $diagnostics);
    }

    /**
     * The owner of the ruby reads back with its type, so only the ruby is lost.
     *
     * @param array<string, mixed> $tree
     * @param string $owner
     */
    private function assertOwnerReadsBack(array $tree, string $owner): void
    {
        $read = Carve::parse(Carve::writeWithDiagnostics(Opts::document($tree))->source)->children[0] ?? null;
        $this->assertInstanceOf(Paragraph::class, $read);
        $this->assertSame(
            [$owner],
            array_map(static fn ($n): string => $n->type()->value, $read->children),
        );
    }

    public function testTicketTree(): void
    {
        $tree = self::doc(self::link(self::ruby([[self::text('a]b')], [self::text('x')]])));
        $this->assertSame("[a\\]b(x)](/u)\n", Carve::writeWithDiagnostics(Opts::document($tree))->source);
        $this->assertSame(['structure-unspellable /children/0/children/0/children/0'], self::paths($tree));
        $this->assertOwnerReadsBack($tree, 'link');
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function owners(): array
    {
        $t = self::text(...);
        $ruby = self::ruby(...);

        return [
            'a closer in the annotation' => [self::doc(self::link($ruby([[$t('a')], [$t('x]y')]]))), "[a(x\\]y)](/u)\n", 'link'],
            'an opener in the base' => [self::doc(self::link($ruby([[$t('a[b')], [$t('x')]]))), "[a\\[b(x)](/u)\n", 'link'],
            'an opener in the annotation' => [self::doc(self::link($ruby([[$t('a')], [$t('x[')]]))), "[a(x\\[)](/u)\n", 'link'],
            'a pair across base and annotation' => [self::doc(self::link($ruby([[$t('a[b')], [$t('x]')]]))), "[a[b(x])](/u)\n", 'link'],
            'a pair across two pairs' => [
                self::doc(self::link($ruby([[$t('a[')], [$t('x')]], [[$t('b')], [$t(']y')]]))),
                "[a[(x)b(]y)](/u)\n",
                'link',
            ],
            'a pair with link text before' => [
                self::doc(self::link($t('p['), $ruby([[$t('a]b')], [$t('x')]]))),
                "[p[a]b(x)](/u)\n",
                'link',
            ],
            'a ruby inside emphasis' => [
                self::doc(self::link(['type' => 'emphasis', 'children' => [$ruby([[$t('a]b')], [$t('x')]])]])),
                "[/a\\]b(x)/](/u)\n",
                'link',
            ],
            'strong inside the base' => [
                self::doc(self::link($ruby([[['type' => 'strong', 'children' => [$t('a]b')]]], [$t('x')]]))),
                "[*a\\]b*(x)](/u)\n",
                'link',
            ],
            'a span' => [self::doc(['type' => 'span', 'children' => [$ruby([[$t('a]b')], [$t('x')]])]]), "[a\\]b(x)]{}\n", 'span'],
            'an opener in a span' => [
                self::doc(['type' => 'span', 'children' => [$ruby([[$t('a[b')], [$t('x')]])]]),
                "[a\\[b(x)]{}\n",
                'span',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $tree
     * @param string $expected
     * @param string $owner
     */
    #[DataProvider('owners')]
    public function testKeepsTheOwner(array $tree, string $expected, string $owner): void
    {
        $this->assertSame($expected, Carve::writeWithDiagnostics(Opts::document($tree))->source);
        $this->assertCount(1, self::paths($tree));
        $this->assertOwnerReadsBack($tree, $owner);
    }

    public function testPairTextOutsideABracketIsUnchanged(): void
    {
        $tree = self::doc(self::ruby([[self::text('a]b')], [self::text('x')]]));
        $this->assertSame("a]b(x)\n", Carve::writeWithDiagnostics(Opts::document($tree))->source);
    }
}
