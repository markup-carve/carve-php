<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmAdmonitionCarriers7217Test extends TestCase
{
    public function testReportedListItem(): void
    {
        $input = "- Item.\n\n  <!-- carve: ::: note -->\n  Body.\n\n  <!-- carve: ::: -->\n";
        $source = "- Item.\n\n  ::: note\n  Body.\n  :::\n";
        self::assertSame($source, self::fromGfm($input));
        self::assertSame(
            "<ul>\n  <li>Item.\n    <aside class=\"admonition note\" aria-label=\"Note\">\n"
                . "      <p>Body.</p>\n    </aside>\n  </li>\n</ul>",
            Carve::render($source),
        );
    }

    public function testFieldsShiftedColumnAndNeighbor(): void
    {
        $input = "- Item.\n\n   <!-- carve: ::: tip \"Head\" -->\n   Body.\n"
            . "   <!-- carve: ::: -->\n\n- Next.\n";
        self::assertSame("- Item.\n\n  ::: tip \"Head\"\n  Body.\n  :::\n\n- Next.\n", self::fromGfm($input));
        self::assertSame("::: warning [Label]\nBody.\n:::\n", self::fromGfm(
            "<!-- carve: ::: warning [Label] -->\nBody.\n<!-- carve: ::: -->\n",
        ));
    }

    public function testSiblingsAndNestedPairs(): void
    {
        $siblings = "<!-- carve: ::: note -->\nOne.\n<!-- carve: ::: -->\n\n"
            . "<!-- carve: ::: warning -->\nTwo.\n<!-- carve: ::: -->\n";
        self::assertSame("::: note\nOne.\n:::\n\n::: warning\nTwo.\n:::\n", self::fromGfm($siblings));
        $nested = "<!-- carve: :::: note -->\nOuter.\n\n<!-- carve: ::::: tip -->\nInner.\n"
            . "<!-- carve: ::::: -->\n\nAfter.\n<!-- carve: :::: -->\n";
        self::assertSame(":::: note\nOuter.\n\n::: tip\nInner.\n:::\n\nAfter.\n::::\n", self::fromGfm($nested));
    }

    public function testTitlePunctuationAndFallbacks(): void
    {
        $linked = "<!-- carve: ::: note \"see [x][r]\" -->\nBody.\n<!-- carve: ::: -->\n\n[r]: /u\n";
        self::assertSame("::: note \"see [x][r]\"\nBody.\n:::\n\n[r]: /u\n", self::fromGfm($linked));
        $escaped = "<!-- carve: ::: note \"a --\\> b\" -->\nBody.\n<!-- carve: ::: -->\n";
        self::assertSame("::: note \"a --> b\"\nBody.\n:::\n", self::fromGfm($escaped));
        $titled = "<!-- carve: ::: tip \"Head\" -->\n**Head**\n\nBody.\n\n<!-- carve: ::: -->\n";
        self::assertSame("::: tip \"Head\"\nBody.\n:::\n", self::fromGfm($titled));
        $both = "<!-- carve: ::: tip \"Head\" [Label] -->\n**Head**\n**Label**\nBody.\n<!-- carve: ::: -->\n";
        self::assertSame("::: tip \"Head\" [Label]\nBody.\n:::\n", self::fromGfm($both));
    }

    public function testAttributePreludeAndInvalidMarkers(): void
    {
        $attributed = "<!-- carve: {#foo .custom} -->\n<!-- carve: ::: tip -->\nBody.\n<!-- carve: ::: -->\n";
        self::assertSame("{#foo .custom}\n::: tip\nBody.\n:::\n", self::fromGfm($attributed));
        self::assertSame("%% carve: ::: note\n\nBody.\n", self::fromGfm("<!-- carve: ::: note -->\nBody.\n"));
        self::assertSame("%% ordinary\n", self::fromGfm("<!--ordinary-->\n"));
        self::assertSame(
            "A `<!-- carve: ::: note -->`{=html} B `<!-- carve: ::: -->`{=html} C\n",
            self::fromGfm("A <!-- carve: ::: note --> B <!-- carve: ::: --> C\n"),
        );
    }

    private static function fromGfm(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }
}
