<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class GfmDefinitionCarriers7260Test extends TestCase
{
    public function testNestedDefinitionList(): void
    {
        $input = "<!-- carve: :: Outer -->\n**Outer**\n\n<!-- carve: : -->\nbody\n\n<!-- carve:2 :: Inner -->\n**Inner**\n\n"
            . "<!-- carve:2 : -->\ninner body\n\n<!-- carve:2 -->\n\n<!-- carve: -->\n";
        $source = ":: Outer\n: body\n\n  :: Inner\n  : inner body\n";
        self::assertSame($source, self::fromGfm($input));
        self::assertSame(
            "<dl>\n  <dt>Outer</dt>\n  <dd>\n    <p>body</p>\n    <dl>\n      <dt>Inner</dt>\n"
                . "      <dd>inner body</dd>\n    </dl>\n  </dd>\n</dl>",
            Carve::render($source),
        );
    }

    public function testTermsDescriptionsAndTermContent(): void
    {
        $input = "<!-- carve: :: A -->\n**A *x***\n\n<!-- carve: :: B -->\n**B**\n\n<!-- carve: : -->\none\n\ntwo\n\n"
            . "<!-- carve: : -->\nthree\n\n<!-- carve: -->\n";
        self::assertSame(":: A /x/\n:: B\n: one\n\n  two\n: three\n", self::fromGfm($input));
    }

    public function testListItemAndBlockQuoteHosts(): void
    {
        self::assertSame(
            "- item\n\n  :: T\n  : d\n",
            self::fromGfm("- item\n\n  <!-- carve: :: T -->\n  **T**\n\n  <!-- carve: : -->\n  d\n\n  <!-- carve: -->\n"),
        );
        self::assertSame(
            "> :: Q\n> : q\n",
            self::fromGfm("> <!-- carve: :: Q -->\n> **Q**\n>\n> <!-- carve: : -->\n> q\n>\n> <!-- carve: -->\n"),
        );
    }

    public function testAttributePreludes(): void
    {
        self::assertSame(
            "{#d .c}\n:: T\n: d\n",
            self::fromGfm("<!-- carve: {#d .c} -->\n<!-- carve: :: T -->\n**T**\n\n<!-- carve: : -->\nd\n\n<!-- carve: -->\n"),
        );
        $nested = "<!-- carve: :: T -->\n**T**\n\n<!-- carve: : -->\nd\n\n<!-- carve: {#n} -->\n<!-- carve:2 :: U -->\n**U**\n\n"
            . "<!-- carve:2 : -->\ne\n\n<!-- carve:2 -->\n\n<!-- carve: -->\n";
        self::assertSame(":: T\n: d\n\n  {#n}\n  :: U\n  : e\n", self::fromGfm($nested));
    }

    public function testAdmonitionCarriersInEitherOrder(): void
    {
        self::assertSame(
            ":: T\n: d\n\n  ::: note\n  n\n  :::\n",
            self::fromGfm("<!-- carve: :: T -->\n**T**\n\n<!-- carve: : -->\nd\n\n<!-- carve: ::: note -->\nn\n\n"
                . "<!-- carve: ::: -->\n\n<!-- carve: -->\n"),
        );
        self::assertSame(
            "::: tip\n:: T\n: d\n:::\n",
            self::fromGfm("<!-- carve: :::: tip -->\n<!-- carve: :: T -->\n**T**\n\n<!-- carve: : -->\nd\n\n<!-- carve: -->\n\n"
                . "<!-- carve: :::: -->\n"),
        );
    }

    public function testUnbalancedSetsStayComments(): void
    {
        self::assertSame(
            "%% carve: :: T\n\n*T*\n\n%% carve: :\n\nd\n",
            self::fromGfm("<!-- carve: :: T -->\n**T**\n\n<!-- carve: : -->\nd\n"),
        );
        self::assertSame(
            "%% carve:2 :: T\n\n*T*\n\n%% carve:2 :\n\nd\n\n%% carve:2\n",
            self::fromGfm("<!-- carve:2 :: T -->\n**T**\n\n<!-- carve:2 : -->\nd\n\n<!-- carve:2 -->\n"),
        );
        self::assertSame(
            "%% carve: :: T\n\nplain\n\n%% carve: :\n\nd\n\n%% carve:\n",
            self::fromGfm("<!-- carve: :: T -->\nplain\n\n<!-- carve: : -->\nd\n\n<!-- carve: -->\n"),
        );
        self::assertSame(
            "%% carve: :: T\n\n*T*\n\nKEEP\n\n%% carve: :\n\nd\n\n%% carve:\n",
            self::fromGfm("<!-- carve: :: T -->\n**T**\n\nKEEP\n\n<!-- carve: : -->\nd\n\n<!-- carve: -->\n"),
        );
    }

    private static function fromGfm(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }
}
