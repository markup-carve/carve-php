<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-030: an ordered marker left of its list that ends where the list's markers end is right-aligned, whatever stands
 * behind it; `uneven-list-indent` reports the other uneven columns (C2-B-054).
 */
final class RightAlignedMarkers8986Test extends TestCase
{
    /**
     * @var string
     */
    private const ALIGNED = 'ordered-marker-right-aligned';

    /**
     * @var string
     */
    private const UNEVEN = 'uneven-list-indent';

    /**
     * @return array<string, array{string, list<array{string, int}>}> The source, and each finding with its line.
     */
    public static function lists(): array
    {
        return [
            'one space each' => [" 9. a\n10. b\n", [[self::ALIGNED, 2]]],
            'two spaces above' => [" 9.  a\n10. b\n", [[self::ALIGNED, 2]]],
            'two spaces below' => [" 9. a\n10.  b\n", [[self::ALIGNED, 2]]],
            'a blank line between' => [" 9.  a\n\n10. b\n", [[self::ALIGNED, 3]]],
            'three widths' => ["  9.   a\n 10.  b\n100. c\n", [[self::ALIGNED, 2], [self::ALIGNED, 3]]],
            'an empty item' => [" 9. %% note\n10. b\n", [[self::ALIGNED, 2]]],
            'a task box' => [" 9.  [ ] a\n10. [x] b\n", [[self::ALIGNED, 2]]],
            'in a quote' => [">  9.  a\n> 10. b\n", [[self::ALIGNED, 2]]],
            'letters' => [" i.  a\nii. b\n", [[self::ALIGNED, 2]]],
            'content aligned, markers not' => ["  9. a\n10.  b\n", [[self::UNEVEN, 2]]],
            'neither aligned' => ["  9. a\n10. b\n", [[self::UNEVEN, 2]]],
            'the same number' => [" 1. a\n1. b\n", [[self::UNEVEN, 2]]],
            'bullets' => [" -  a\n- b\n", [[self::UNEVEN, 2]]],
            'one column' => ["9.  a\n10. b\n", []],
        ];
    }

    /**
     * @param string $source
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('lists')]
    public function testTheEndsOfTheMarkersDecide(string $source, array $expected): void
    {
        $found = [];
        foreach (Carve::lint($source) as $entry) {
            if (in_array($entry->code->value, [self::ALIGNED, self::UNEVEN], true)) {
                $found[] = [$entry->code->value, substr_count($source, "\n", 0, $entry->range->startOffset ?? 0) + 1];
            }
        }
        self::assertSame($expected, $found);
    }
}
