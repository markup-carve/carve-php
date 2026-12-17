<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\TestCase;

final class SemanticSpanCaseTest extends TestCase
{
    public function testOnlyTheExactSemanticKeyIsConsumed(): void
    {
        $cases = [
            '[x]{ABBR=a abbr=b}' => '<p><abbr title="b" ABBR="a">x</abbr></p>',
            '[x]{abbr=b ABBR=a}' => '<p><abbr title="b" ABBR="a">x</abbr></p>',
            '[x]{Time=a time=b}' => '<p><time datetime="b" Time="a">x</time></p>',
            '[x]{KBD=a kbd}' => '<p><kbd KBD="a">x</kbd></p>',
        ];
        foreach ($cases as $source => $expected) {
            self::assertSame($expected, Engine::toHtml($source));
            self::assertSame($expected, Carve::render(Carve::parse($source)));
        }
    }
}
