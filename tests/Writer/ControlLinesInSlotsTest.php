<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Generated\Options;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-144 inside an extension's slot: the read-back finds the control comment in the slot lists too.
 */
final class ControlLinesInSlotsTest extends TestCase
{
    /**
     * @var string
     */
    private const CONTROL = '%% carve-lint-disable-next-line';

    public function testACommentInADetailsBodyStaysAboveTheItemItSuppresses(): void
    {
        $c = self::CONTROL;
        $options = new Options(extensions: [Details::bundle()]);

        self::assertSame(
            "::: details \"More\"\n- a\n\n  $c\n- b\n:::\n",
            Carve::format("::: details \"More\"\n- a\n\n$c\n- b\n:::\n", $options),
        );
        self::assertSame(
            "::: details \"More\"\n:: t\n: d\n\n  $c\n\n: [a]()\n:::\n",
            Carve::format("::: details \"More\"\n:: t\n: d\n\n$c\n\n: [a]()\n:::\n", $options),
        );
    }
}
