<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotNoteCallAttributes7827Test extends TestCase
{
    public function testCallRolesStayWithTheirAuthoredCallsWhenDefinitionMoves(): void
    {
        $input = "- [^n]: [^m]{role=inside}\n- after[^m]{role=outside}\n\n[^m]: note\n";
        $expected = "- %%\n- after[^m]{role=outside}\n\n[^n]: [^m]{role=inside}\n\n[^m]: note\n";
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testAStandaloneCallKeepsItsAuthoredRole(): void
    {
        $input = "before[^m]{role=authored}\n\n[^m]: note\n";
        $expected = "before[^m]{role=authored}\n\n[^m]: note\n";
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
