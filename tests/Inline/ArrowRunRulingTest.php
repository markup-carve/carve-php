<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use PHPUnit\Framework\TestCase;

final class ArrowRunRulingTest extends TestCase
{
    public function testRulingRenderAndCanonicalFormat(): void
    {
        $source = "a <-> b, a <--> b, a <---> b, a <=> b, a <==> b, a <===> b\n"
            . "a ---> b, a <=== b, a ===> b, a -> b, a <- b, a => b, a <= b\n";
        self::assertSame(
            "<p>a ↔ b, a ↔ b, a ↔ b, a ⇔ b, a ⇔ b, a ⇔ b\n"
            . 'a → b, a ⇐ b, a ⇒ b, a -&gt; b, a &lt;- b, a =&gt; b, a ≤ b</p>',
            Carve::render($source),
        );
        self::assertSame(
            "a <--> b, a <--> b, a <--> b, a <==> b, a <==> b, a <==> b\n"
            . "a --> b, a <== b, a ==> b, a -> b, a <- b, a => b, a <= b\n",
            Carve::format($source),
        );
    }

    public function testArrowTreesDecodeAndWrite(): void
    {
        foreach (['<->' => '<-->', '--->' => '-->', '<==>' => '<==>', '<=>' => '<==>'] as $source => $canonical) {
            $tree = Carve::parse($source);
            self::assertStringContainsString('"source":"' . $canonical . '"', Carve::encodeTree($tree), $source);
            self::assertSame($canonical . "\n", Carve::write($tree), $source);
            $decoded = Carve::decodeTree(Carve::encodeTree($tree));
            self::assertSame($canonical . "\n", Carve::write($decoded), $source);
        }
    }

    public function testTreeReaderRejectsNoncanonicalArrowSource(): void
    {
        $tree = Carve::encodeTree(Carve::parse('<--->'));
        $noncanonical = str_replace('"source":"<-->"', '"source":"<--->"', $tree);

        $this->expectException(CarveTreeError::class);
        Carve::decodeTree($noncanonical);
    }

    public function testLegacyTreeMigrationUsesCanonicalDoubleArrowSource(): void
    {
        $legacy = '{"type":"document","astVersion":"1.2","children":[{"type":"paragraph",'
            . '"children":[{"type":"smart_punctuation","kind":"left_right_double_arrow","value":"⇔"}]}]}';
        $migrated = Carve::migrateTree($legacy)->tree;

        self::assertStringContainsString('"source":"<==>"', Carve::encodeTree($migrated));
    }
}
