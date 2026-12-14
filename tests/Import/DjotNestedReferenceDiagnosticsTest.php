<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotNestedReferenceDiagnosticsTest extends TestCase
{
    public function testCollapsedLinkKeepsItsAuthoredNestedKey(): void
    {
        $result = Carve::importDocument("# %% x\n> [[q](u)][]\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("= \\%% x\n\n> [[q](u)][]\n", $result->source);
        self::assertSame(['structure-unspellable'], array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }

    public function testImageReportsTheLostLinkInItsAlt(): void
    {
        $result = Carve::importDocument("# A\n![[q][z]][A]\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("= A\n  ![q][A]\n", $result->source);
        self::assertSame(
            [
                'An unresolved Djot image reference loses its image element.',
                'An unresolved Djot reference loses its link element.',
            ],
            array_map(static fn ($entry): string => $entry->message, $result->diagnostics),
        );
    }

    public function testNestedImageAltReportsItsLostLink(): void
    {
        $result = Carve::importDocument('![![[a][z]](u)](v)', ...Opts::import(['from' => 'djot']));

        self::assertSame("![a](v)\n", $result->source);
        self::assertSame(
            ['An unresolved Djot reference loses its link element.'],
            array_map(static fn ($entry): string => $entry->message, $result->diagnostics),
        );
    }

    public function testImageOnlyCollapsedLinkKeepsItsOuterReference(): void
    {
        $result = Carve::importDocument('[![q](u)][]', ...Opts::import(['from' => 'djot']));

        self::assertSame("[![q](u)][]\n", $result->source);
        self::assertSame(
            ['structure-unspellable'],
            array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    public function testEmptyAltImageKeepsItsOuterReference(): void
    {
        $result = Carve::importDocument('[![](u)][]', ...Opts::import(['from' => 'djot']));

        self::assertSame("[![](u)][]\n", $result->source);
        self::assertSame(['structure-unspellable'], array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }

    public function testMarkedImageKeepsItsOuterReference(): void
    {
        $result = Carve::importDocument('[*![q](u)*][]', ...Opts::import(['from' => 'djot']));

        self::assertSame("[*![q](u)*][]\n", $result->source);
        self::assertSame(['structure-unspellable'], array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }

    public function testEmptyNestedLinkKeepsItsOuterReference(): void
    {
        $result = Carve::importDocument('[[](u)][]', ...Opts::import(['from' => 'djot']));

        self::assertSame("[[](u)][]\n", $result->source);
        self::assertSame(['structure-unspellable'], array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }

    public function testTheKeyLossNamesTheFieldInWriterOrder(): void
    {
        $result = Carve::importDocument("# A\n[[q][z]][]\n", ...Opts::import(['from' => 'djot']));
        $messages = array_map(static fn ($entry): string => $entry->message, $result->diagnostics);

        self::assertContains('Carve source cannot spell the field key of a link node here', $messages);
    }
}
