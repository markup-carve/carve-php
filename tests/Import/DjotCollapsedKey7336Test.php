<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotCollapsedKey7336Test extends TestCase
{
    public function testReportsTheOuterKeyLostBesideUnresolvedInnerLinks(): void
    {
        $result = Carve::importDocument("> [[b][k2] y][] and [z](u)\n", ...Opts::import(['from' => 'djot']));
        $losses = array_values(array_filter(
            $result->diagnostics,
            static fn ($d): bool => $d->code->value === 'field-unspellable',
        ));
        self::assertCount(1, $losses);
        self::assertSame('render-loss', $losses[0]->channel->value);
        self::assertSame('/children/0/children/0/children/0/key', $losses[0]->path);
        self::assertTrue(HtmlImporter::lossFlags($result)->refusing);
    }
}
