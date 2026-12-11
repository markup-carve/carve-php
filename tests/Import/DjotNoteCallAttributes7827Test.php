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

    public function testAuthoredCarrierLookingNameRemainsAnAttribute(): void
    {
        $input = "a[^n]{data-carve-djot-note-role=custom}\n\n[^n]: note\n";
        self::assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);

        $input = "a[^n]{role=authored data-carve-djot-note-role=custom}\n\n[^n]: note\n";
        $expected = "a[^n]{data-carve-djot-note-role=custom role=authored}\n\n[^n]: note\n";
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testMultilineRoleUsesNormalAttributeValueHandling(): void
    {
        $input = "a[^n]{role=\"a\nb\"}\n\n[^n]: note\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame("a[^n]{role=\"a b\"}\n\n[^n]: note\n", $result->source);
    }
}
