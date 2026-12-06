<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CappedWindow6038Test extends TestCase
{
    /**
     * @return array<string, array{int, string}>
     */
    public static function sizes(): array
    {
        return [
            '15 KB window' => [2400, 'fa836b7f707701d8bfc23f1e565e5c244e9e0b6ffaca0b23ef1cc2fcbdff5d99'],
            '17 KB beside window' => [2700, '1da188afc94b85cf0eb70b6d8f6dc90183e48a14ad2fe2f9c538d760d88a6615'],
            '54 KB window' => [8580, 'dc050bdc5df6552a754f994c4fd2848bae75ba2ac5300ca8ba484db4006e6efb'],
        ];
    }

    #[DataProvider('sizes')]
    public function testCappedRoundsKeepTheirBytesAndTree(int $count, string $hash): void
    {
        $parts = ['[a ', '*[a](u)*', "[x]: /u\n"];
        $source = '';
        for ($i = 0; $i < $count; $i++) {
            $source .= $parts[$i % 3];
        }

        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([], $written->diagnostics);
        self::assertSame($hash, hash('sha256', $written->source));
        self::assertTrue(TreeEquality::equal(
            TreeEncoder::decodedForWriter(Engine::parse($source)),
            TreeEncoder::decodedForWriter(Engine::parse($written->source)),
        ));
    }
}
