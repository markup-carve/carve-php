<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6598: each open brace spelled every tag or mention up to the end of its line.
 */
final class BraceBeforeAtomsLinearityTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function shapes(): array
    {
        return [
            'a tag behind the brace' => ['a{#bc '],
            'a mention behind the brace' => ['a{@b '],
            'a tag in an open value' => ['a{k="#t '],
        ];
    }

    #[DataProvider('shapes')]
    public function testWriteIsLinear(string $unit): void
    {
        $small = 'x ' . str_repeat($unit, 250) . "\n";
        $large = 'x ' . str_repeat($unit, 2000) . "\n";
        $excess = Linearity::excess(static fn () => Carve::format($small), static fn () => Carve::format($large), 8, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testCanonicalFormIsKept(): void
    {
        $this->assertSame("x a{#bc a{#bc a{#bc\n", Carve::format("x a{#bc a{#bc a{#bc\n"));
    }
}
