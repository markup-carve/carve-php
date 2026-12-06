<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A braced span closes where djot.js 0.3.2 closes it: at the closer that matches the last open opener of its kind.
 */
final class DjotNestedBraced6489Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function nestedSpans(): array
    {
        return [
            'strong in strong' => ['{*a {*b*} c*}', '{*a {*b*} c*}'],
            'emphasis in emphasis' => ['{_a {_b_} c_}', '{/a {/b/} c/}'],
            'highlight in highlight' => ['{=a {=b=} c=}', '{=a {=b=} c=}'],
            'insert in insert' => ['{+a {+b+} c+}', '{+a {+b+} c+}'],
            'delete in delete' => ['{-a {-b-} c-}', '{-a {-b-} c-}'],
            'superscript in superscript' => ['{^a {^b^} c^}', '{^a {^b^} c^}'],
            'subscript in subscript' => ['{~a {~b~} c~}', '{,a {,b,} c,}'],
            'closers back to back' => ['{*a {*b*}*}', '{*a {*b*}*}'],
            'three levels' => ['{*a {_b {*c*} d_} e*}', '{*a /b {*c*} d/ e*}'],
            'other kind between' => ['{=a {+b {=c=} d+} e=}', '{=a {+b {=c=} d+} e=}'],
            'unclosed outer' => ['{*a {*b*} c', '{*a *b* c'],
            'unclosed inner' => ['{*a {*b c*}', '{*a *b c*'],
            'crossing kinds' => ['{*a {_b*} c_}', '*a {_b* c_}'],
            'bare closer drops the inner opener' => ['{*a _b {*c_ d*} e*}', '*a /b {*c/ d* e*}'],
            'later sibling' => ['x {*a {*b*} c*} y {*d*}', 'x {*a {*b*} c*} y *d*'],
            'inside a link' => ['[{*a {*b*} c*}](u)', '[{*a {*b*} c*}](u)'],
            'with attributes' => ['{*a {*b*} c*}{.k}', '{*a {*b*} c*}{.k}'],
        ];
    }

    #[DataProvider('nestedSpans')]
    public function testNestedBracedSpan(string $djot, string $carve): void
    {
        self::assertSame($carve . "\n", Carve::importDocument($djot . "\n", ...Opts::import(['from' => 'djot']))->source);
    }
}
