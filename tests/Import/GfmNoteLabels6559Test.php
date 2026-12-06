<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmNoteLabels6559Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function labels(): iterable
    {
        foreach (['a__', '__a', 'a__b', '__proto__', 'constructor', '0', '01', '-1', '1.0'] as $label) {
            yield $label => [$label];
        }
    }

    #[DataProvider('labels')]
    public function testEveryCallReachesItsNote(string $label): void
    {
        $source = "n[^{$label}] m[^{$label}]\n\n[^{$label}]: x\n";

        $this->assertSame($source, Carve::importDocument($source, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testLabelThatLooksLikeARepeatedCall(): void
    {
        $source = "n[^a] m[^a] o[^a__2]\n\n[^a]: y\n\n[^a__2]: x\n";

        $this->assertSame($source, Carve::importDocument($source, ...Opts::import(['from' => 'gfm']))->source);
    }
}
