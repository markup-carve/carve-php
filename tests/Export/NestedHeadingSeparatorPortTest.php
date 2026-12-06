<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.14 markdown_blank_below_a_nested_list_before_an_image, interrupting-block case.
 */
final class NestedHeadingSeparatorPortTest extends TestCase
{
    public function testInterruptingHeadingFollowsNestedListWithoutBlank(): void
    {
        $source = "- - text\n\n  # h\n\n- c\n";

        self::assertSame("- - text\n  # h\n\n- c\n", Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testParentParagraphAndNestedListKeepHeadingAtParentLevel(): void
    {
        $source = "- a\n  - b\n\n  # h\n";
        $markdown = Carve::writeTo('markdown', Carve::parse($source));

        self::assertSame("- a\n  - b\n  # h\n", $markdown);
        self::assertSame(
            Carve::render($source),
            Carve::render(Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source),
        );
    }
}
