<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotNestedReferenceSourceTest extends TestCase
{
    public function testNestedLinkReferenceUsesItsResolvedDestination(): void
    {
        $result = Carve::importDocument("# %% x\n\n[[q][z]][%% x]\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("= \\%% x\n\n[[q][z]](#x)\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
    }

    public function testNestedLinkKeepsAuthoredReferenceWithTitle(): void
    {
        $result = Carve::importDocument("[[q][z]][%% x]\n\n{title=Title}\n[%% x]: /u\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("[[q][z]][%% x]\n\n[%% x]: /u \"Title\"\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
    }

    public function testDefinitionTextInsideCodeDoesNotBlockHeadingReference(): void
    {
        $input = "# %% x\n\n[[q][z]][%% x]\n\n```\n[%% x]: /u\n```\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame("= \\%% x\n\n[[q][z]](#x)\n\n```\n[%% x]: /u\n```\n", $result->source);
    }

    public function testAuthoredReplacementCharacterKeySurvivesTheDjotSentinel(): void
    {
        $input = "# %% \u{FFFD}\n\n[[q][z]][%% \u{FFFD}]\n\n[%% \u{FFFD}]: /u\n\n\0\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame("= \\%% \u{FFFD}\n\n[[q][z]][%% \u{FFFD}]\n\n\u{FFFD}\n\n[%% \u{FFFD}]: /u\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
    }
}
