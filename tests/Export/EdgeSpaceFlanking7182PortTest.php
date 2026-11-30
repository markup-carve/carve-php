<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js for carve#7182: a mark whose edge spaces move outside its run is still checked for flanking.
 */
final class EdgeSpaceFlanking7182PortTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'strike trailing space' => ['a{~! ~}b', "a<del>!</del> b\n"],
            'strong trailing space' => ['a{*! *}b', "a<strong>!</strong> b\n"],
            'strike leading space' => ['a{~ !~}b', "a <del>!</del>b\n"],
            'strong leading space' => ['a{* !*}b', "a <strong>!</strong>b\n"],
            'strike before punctuation' => ['ab{~<中 ~}.c', "ab<del><中</del> .c\n"],
            'strike flanks' => ['a{~b ~}c', "a~~b~~ c\n"],
            'strong flanks after space' => ['a {*!b *}c', "a **!b** c\n"],
            'strong flanks before punctuation' => ['a{* b*}!', "a **b**!\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testEdgeSpaceRunIsCheckedForFlanking(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
