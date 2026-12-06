<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// Port of carve-rs 0.1.14 a_tab_after_the_marker_takes_the_space_carve_requires.
final class DjotTabbedCaptionPort7107Test extends TestCase
{
    public function testTabAfterTheDjotCaptionMarkerBelongsToTheTable(): void
    {
        $source = Carve::importDocument("| a | b |\n\n^\tcap\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("| a | b |\n^ cap\n", $source);
        $this->assertSame(
            "<table>\n  <caption>cap</caption>\n  <tbody>\n    <tr><td>a</td><td>b</td></tr>\n  </tbody>\n</table>",
            Carve::render($source),
        );
    }
}
