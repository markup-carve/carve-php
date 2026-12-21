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
            '15 KB window' => [2400, 'ebc4110e03182a9a761b27bb0b93ce885c4a5626c41475771fc3ee4e2dea6c4a'],
            '17 KB beside window' => [2700, '1da188afc94b85cf0eb70b6d8f6dc90183e48a14ad2fe2f9c538d760d88a6615'],
            '54 KB window' => [8580, '4443433c0551d652601069808da8f18d8833da43adb0ac8d64973579014efea9'],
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
