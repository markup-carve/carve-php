<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 MarkdownEarlyLabelCloserTest.
 */
final class AngleLabelPortTest extends TestCase
{
    public function testAnAlreadyEscapedCloserKeepsItsSingleEscape(): void
    {
        $source = '[a </#x\\]> b](u)';
        $markdown = Carve::writeTo('markdown', Carve::parse($source));

        self::assertSame($source . "\n", $markdown);
        $imported = Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']));
        self::assertStringContainsString('<a href="u">', Carve::render($imported->source));
    }

    public function testAClosingBracketInsideAnAngleCrossReferenceStaysInsideTheLink(): void
    {
        $source = '[a </#x]> b](u)';
        $markdown = Carve::writeTo('markdown', Carve::parse($source));

        self::assertSame("[a </#x\\]> b](u)\n", $markdown);
        $imported = Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']));
        self::assertSame('<p><a href="u">a &lt;/#x]&gt; b</a></p>', Carve::render($imported->source));
    }
}
