<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotNestedTaskRaw6464Test extends TestCase
{
    public function testUnderIndentedLineAfterMarkerLineRawFenceBelongsToTask(): void
    {
        $input = "- [ ] - [x] : ``` =html\n            <b>x</b>\n            ```\n";
        $expected = "- [ ] - [x] :: %%\n            : ```=html\n\n              ```\n\n        \\<b>x\\</b>\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    public function testDeeperPayloadIndentationSurvivesNestedTaskDefinition(): void
    {
        $input = "- [ ] - [x] : ``` =html\n               <b>x</b>\n               ```\n";
        $expected = "- [ ] - [x] :: %%\n            : ```=html\n               <b>x</b>\n              ```\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    public function testClosedRawBlockDoesNotConsumeFollowingTopLevelParagraph(): void
    {
        $input = "- [ ] - [x] : ``` =html\n             x\n             ```\ntail\n";
        $expected = "- [ ] - [x] :: %%\n            : ```=html\n              x\n              ```\n\ntail\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    public function testTaskAncestorPaddingIsRemovedOnlyOnce(): void
    {
        $input = "- [ ] - [x] ``` =html\n             x\n             ```\n";
        $expected = "- [ ] - [x] ```=html\n             x\n            ```\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }
}
