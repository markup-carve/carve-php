<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/djot-nested-note-image-6029.test.ts (carve-js#6029, carve#7256).
final class DjotNestedNoteImage7256Test extends TestCase
{
    public function testKeepsTheInnerLinkAndVisibleTextOfTheReportedImageLabel(): void
    {
        $result = Carve::importDocument('![T[^a[b]c]](/i)', ...Opts::import(['from' => 'djot']));

        self::assertSame("!\\[T\\[^a[b\\]c\\]](/i)\n", $result->source);
        self::assertSame('<p>![T[^a<a href="/i">b]c]</a></p>', Carve::toHtml($result->source));
    }

    public function testKeepsAThousandDistinctMalformedImageLabelsAsTextAndLinks(): void
    {
        for ($at = 0; $at < 1000; $at++) {
            $html = Carve::toHtml(Carve::importDocument("![T[^a{$at}[b]c]](/i)", ...Opts::import(['from' => 'djot']))->source);
            self::assertStringContainsString('<a href="/i">b]c]</a>', $html);
            self::assertStringNotContainsString('<img', $html);
            self::assertStringContainsString("![T[^a{$at}", $html);
        }
    }

    public function testKeepsMalformedLabelsInQuotesAndListsWithoutAnImage(): void
    {
        foreach (['> ![T[^a[b]c]](/i)', '- ![T[^a[b]c]](/i)'] as $source) {
            $html = Carve::toHtml(Carve::importDocument($source, ...Opts::import(['from' => 'djot']))->source);
            self::assertStringContainsString('<a href="/i">b]c]</a>', $html);
            self::assertStringNotContainsString('<img', $html);
        }
    }

    public function testStillAcceptsAnEscapedNestedBracketInANoteLabel(): void
    {
        $html = Carve::toHtml(Carve::importDocument('![T[^a\\[b]c]](/i)', ...Opts::import(['from' => 'djot']))->source);

        self::assertStringStartsWith('<img src="/i" alt="T', $html);
        self::assertStringNotContainsString('<a href', $html);
    }
}
