<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A fragment that is the GitHub anchor of a heading takes the id of that heading (carve#8811).
 */
final class GfmHeadingAnchors8811Test extends TestCase
{
    public function testRepeatedHeadingIsFoundAndReported(): void
    {
        $result = Carve::importDocument("# X\n\n# X\n\n[a](#x) [b](#x-1)\n", ...Opts::import(['from' => 'gfm']));
        $this->assertSame("= X\n\n= X\n\n[a](#X) [b](#X-2)\n", $result->source);
        $messages = [];
        foreach ($result->diagnostics as $row) {
            if ($row->code->value === 'link-fragment-case-rewritten') {
                $messages[] = $row->message;
            }
        }
        $this->assertSame([
            'Rewrote link fragment #x to #X, the one heading id it matches without regard to case.',
            'Rewrote link fragment #x-1 to #X-2, the id of the heading with that GitHub anchor.',
        ], $messages);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function anchors(): array
    {
        return [
            'three equal headings' => ["# X\n\n# X\n\n# X\n\n[a](#x) [b](#x-1) [c](#x-2)\n", '[a](#X) [b](#X-2) [c](#X-3)'],
            'a heading `X-1` behind two headings `X`' => ["# X\n\n# X\n\n# X-1\n\n[a](#x-1) [b](#x-1-1)\n", '[a](#X-2) [b](#X-1)'],
            'a heading `X-1` between two headings `X`' => ["# X\n\n# X-1\n\n# X\n\n[a](#x-1) [b](#x-2)\n", '[a](#X-1) [b](#X-2)'],
            'an equal id of another heading (carve#8832)' => ["# x\n\n# x\n\n# x-1\n\n[a](#x-1) [b](#x-1-1)\n", '[a](#x-2) [b](#x-1)'],
            'a raw HTML id' => ["# X\n\n# X\n\n<a id=\"x-1\"></a>\n\n[b](#x-1)\n", '[b](#x-1)'],
            'dots, code and a link' => ["# v1.2 `a.b` [Li.nk](u)\n\n[x](#v12-ab-link)\n", '[x](#v1-2-a-b-Li-nk)'],
            'an emoji and umlauts' => [
                "# 🚀 Über uns!\n\n# 🚀 Über uns!\n\n[x](#-über-uns) [y](#-%C3%BCber-uns-1)\n",
                '[x](#🚀-Über-uns) [y](#🚀-Über-uns-2)',
            ],
            'a no-break space' => ["# a\u{A0}b\n\n[x](#ab)\n", '[x](#a%C2%A0b)'],
            'an image' => ["# ![l](a.png) Title\n\n[x](#-title)\n", '[x](#l-Title)'],
            'containers' => ["> # X\n\n- # X\n\n[b](#x-1)\n", '[b](#X-2)'],
            'a raw HTML heading, which takes a number' => ["<h1>X</h1>\n\n# X\n\n# X\n\n[b](#x-1) [c](#x-2)\n", '[b](#X) [c](#X-2)'],
            'a raw HTML heading with spaces, which GitHub keeps' => ["<h1> X </h1>\n\n# X\n\n# X\n\n[b](#x-1)\n", '[b](#X-2)'],
            'a raw HTML heading inside a link' => ["<a id=\"t\"><h1>X</h1></a>\n\n# X\n\n# X\n\n[b](#x-1)\n", '[b](#X)'],
            'a code block in a raw HTML heading' => ["<h2>\n\n    d\n\n</h2>\n\n# d\n\n[b](#d-1)\n", '[b](#d)'],
            'a reference to a control character' => ["<h1>a&#150;</h1>\n\n# a\n\n[b](#a-1)\n", '[b](#a)'],
            'a reference to a null character' => ["<h1>&#0;a</h1>\n\n# a\n\n[b](#a-1)\n", '[b](#a)'],
            'a single heading that composes without its mark' => ["# e!\u{301}\n\n[b](#\u{e9})\n", "[b](#e-\u{301})"],
            'a tag name that goes on' => ["<div>\n<h1\u{a0}>a</h1><h1\u{b}>a</h1>\n</div>\n\n# a\n\n[b](#a-1)\n", '[b](#a-1)'],
            'a raw HTML heading in a cell' => ["| <h1>&#88;</h1> |\n|---|\n\n# X\n\n[b](#x-1)\n", '[b](#X)'],
            'a raw HTML heading over several blocks' => [
                "<h1 title=\"a>b\">\n\nX <!-- <h2>c</h2> -->\n\n</h1>\n\n# X\n\n# X\n\n[b](#x-1)\n",
                '[b](#X-2)',
            ],
            'a raw HTML heading that holds a block' => ["<h1><p>X</p></h1>\n\n# X\n\n# X\n\n[b](#x-1)\n", '[b](#X)'],
            'a text that composes only in lower case' => ["# J\u{30C}\n\n# J\u{30C}\n\n[b](#\u{1F0}-1)\n", "[b](#J\u{30C}-2)"],
            'a reference definition' => ["# X\n\n# X\n\n[a][r]\n\n[r]: #x-1\n", '[r]: #X-2'],
            'ids that differ in case only' => ["# Foo\n\n# FOO\n\n[a](#foo) [b](#foo-1)\n", '[a](#Foo) [b](#FOO)'],
            'a case that is no anchor of two ids' => ["# Foo\n\n# FOO\n\n[a](#fOO)\n", '[a](#fOO)'],
            'an id that is no anchor' => ["# X\n\n# X\n\n[a](#X-2)\n", '[a](#X-2)'],
            'a numbered id in another case' => ["# Xy\n\n# Xy\n\n[a](#XY) [b](#xY-2)\n", '[a](#Xy) [b](#xY-2)'],
            'an authored id of a raw HTML heading' => [
                "# x\n\n# x\n\n# x\n\n<h2 id=\"x-1\">r</h2>\n\n[a](#x-1) [b](#x-2)\n",
                '[a](#x-1) [b](#x-3)',
            ],
            'a name in raw HTML' => ["# x\n\n# x\n\n# x\n\n<a name='x-1'></a>\n\n[a](#x-1)\n", '[a](#x-1)'],
            'a commented id' => ["# x\n\n# x\n\n<!-- <a id=\"x-1\"></a> -->\n\n[a](#x-1)\n", '[a](#x-2)'],
            'two anchors that compose to one' => [
                "# \u{c9}\n\n# e!\u{301}\n\n[a](#\u{e9}) [b](#e\u{301})\n",
                "[a](#\u{c9}) [b](#e-\u{301})",
            ],
        ];
    }

    #[DataProvider('anchors')]
    public function testAnchorsFollowTheNumberingAndTheTextOfGithub(string $input, string $links): void
    {
        $blocks = explode("\n\n", rtrim(Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source));
        $this->assertSame($links, end($blocks));
    }

    public function testHeadingsOfNotesCountBehindThoseOfTheBody(): void
    {
        $source = Carve::importDocument("[^1]: # X\n\nq[^1]\n\n# X\n\n[b](#x-1)\n", ...Opts::import(['from' => 'gfm']))->source;
        $this->assertStringContainsString('[b](#X-2)', $source);
    }

    public function testALinkToAHeadingOfANoteStaysWhereANoteRefersToAnother(): void
    {
        $input = "# X\n\nq[^a]\n\n[^a]: # X\n\n    see[^c]\n\nr[^b]\n\n[^b]: # X\n\n[^c]: # X\n\n[2](#x-2) [1](#x-1)\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        $this->assertStringContainsString('[2](#x-2) [1](#x-1)', $source);
    }

    public function testAnHtmlImportKeepsItsLinks(): void
    {
        $html = '<h1>X</h1><h1>X</h1><p><a href="#x-1">b</a></p>';
        $this->assertStringContainsString('[b](#x-1)', Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
    }
}
