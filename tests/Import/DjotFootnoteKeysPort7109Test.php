<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// Port of carve-rs 0.1.14 a_non_empty_footnote_body_is_untouched.
final class DjotFootnoteKeysPort7109Test extends TestCase
{
    public function testAuthoredFootnoteKeySurvivesDjotImport(): void
    {
        $this->assertSame(
            "x[^a]\n\n[^a]: y\n",
            Carve::importDocument("x[^a]\n\n[^a]: y\n", ...Opts::import(['from' => 'djot']))->source,
        );
        $this->assertSame(
            "x[^foo] y[^bar] z[^foo]\n\n[^foo]: first\n\n[^bar]: second\n",
            Carve::importDocument(
                "x[^foo] y[^bar] z[^foo]\n\n[^foo]: first\n\n[^bar]: second\n",
                ...Opts::import(['from' => 'djot']),
            )->source,
        );
        $this->assertSame(
            "x[^a]\n\n[^a]: note[^b]\n\n[^b]: child\n",
            Carve::importDocument("x[^a]\n\n[^a]: note[^b]\n\n[^b]: child\n", ...Opts::import(['from' => 'djot']))->source,
        );
        $this->assertSame(
            "x[^a\$1]\n\n[^a\$1]: y\n",
            Carve::importDocument("x[^a\$1]\n\n[^a\$1]: y\n", ...Opts::import(['from' => 'djot']))->source,
        );
        $this->assertSame(
            "x[^12]\n\n[^12]: y\n",
            Carve::importDocument("x[^12]\n\n[^12]: y\n", ...Opts::import(['from' => 'djot']))->source,
        );
    }
}
