<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ReadonlyInput;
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
            '15 KB window' => [2400, 'c2e396bf0e359c8a39b2f0e661a7d731df41a9dd0393fabb14b8cda3080a8526'],
            '17 KB beside window' => [2700, '1da188afc94b85cf0eb70b6d8f6dc90183e48a14ad2fe2f9c538d760d88a6615'],
            '54 KB window' => [8580, 'f6d57580a996201c76ceb91b1bb24406a444fbc1542eefd19d02d999363dccdb'],
        ];
    }

    #[DataProvider('sizes')]
    public function testCappedWindowsKeepTheirBytesAndTree(int $count, string $hash): void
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
            (new ReadonlyInput())->tree(Carve::parse($source, null, false)),
            (new ReadonlyInput())->tree(Carve::parse($written->source, null, false)),
        ));
    }
}
