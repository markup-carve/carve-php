<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class Port01HeadingFragmentsTest extends TestCase
{
    public function testMarkdownHeadingFragmentsUniqueCase(): void
    {
        // 0.1.17: carve-js test/markdown-heading-fragments.test.ts; carve#7024.
        $result = Carve::importDocument("# Install Steps\n\n[steps](#install-steps)", ...Opts::import(['from' => 'gfm']));
        $this->assertSame("= Install Steps\n\n[steps](#Install-Steps)\n", $result->source);
        $this->assertSame(
            "<section id=\"Install-Steps\">\n  <h1>Install Steps</h1>\n"
                . "  <p><a href=\"#Install-Steps\">steps</a></p>\n</section>",
            Carve::render($result->source),
        );
        $this->assertSame(
            [
                [
                    'code' => 'link-fragment-case-rewritten',
                    'severity' => 'hint',
                    'channel' => 'parse',
                    'message' => 'Rewrote link fragment #install-steps to #Install-Steps, '
                        . 'the one heading id it matches without regard to case.',
                    'path' => '/children/1/children/0',
                ],
            ],
            array_map(
                static fn ($diagnostic): array => $diagnostic->jsonSerialize(),
                array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->channel->value !== 'import-assessment')),
            ),
        );
    }

    public function testMarkdownHeadingFragmentsAmbiguousCaseRemains(): void
    {
        $result = Carve::importDocument("# Foo\n\n# FOO\n\n[a](#foo)", ...Opts::import(['from' => 'gfm']));
        $this->assertStringContainsString('[a](#foo)', $result->source);
        $this->assertNotContains('link-fragment-case-rewritten', $result->codes());
    }

    public function testMarkdownHeadingFragmentsExactRawIdRemains(): void
    {
        $result = Carve::importDocument(
            "# Install Steps\n\n<a id=\"install-steps\"></a>\n\n[x](#install-steps)",
            ...Opts::import(['from' => 'gfm']),
        );
        $this->assertStringContainsString('[x](#install-steps)', $result->source);
        $this->assertNotContains('link-fragment-case-rewritten', $result->codes());
    }

    public function testMarkdownHeadingFragmentsExactFootnoteIdRemains(): void
    {
        $result = Carve::importDocument("# Fn1\n\nnote[^1] [note](#fn1)\n\n[^1]: body", ...Opts::import(['from' => 'gfm']));
        $this->assertStringContainsString('[note](#fn1)', $result->source);
        $this->assertNotContains('link-fragment-case-rewritten', $result->codes());
    }

    /**
     * An open comment hides the page behind it, not the headings of the document (carve#3323).
     */
    public function testHeadingsBehindAnOpenCommentAreFound(): void
    {
        $open = "- <h1>q</h1>\n  <!-- x\n\n# Foo\n\n";
        $result = Carve::importDocument($open . "[l](#FOO)\n", ...Opts::import(['from' => 'gfm']));
        $this->assertStringEndsWith("[l](#Foo)\n", $result->source);
        $this->assertContains('link-fragment-case-rewritten', $result->codes());

        $exact = Carve::importDocument($open . "<a id=\"foo\"></a>\n\n[l](#foo)\n", ...Opts::import(['from' => 'gfm']));
        $this->assertStringEndsWith("[l](#foo)\n", $exact->source);

        $several = Carve::importDocument($open . "# foo\n\n[l](#FOO)\n", ...Opts::import(['from' => 'gfm']));
        $this->assertStringEndsWith("[l](#FOO)\n", $several->source);

        $raw = Carve::importDocument($open . "<h1 id=\"foo\">foo</h1>\n\n[l](#FOO)\n", ...Opts::import(['from' => 'gfm']));
        $this->assertStringEndsWith("[l](#FOO)\n", $raw->source);

        $anchor = "<a id=\"Foo\"></a>\n\n<template>\n\n# Foo\n\n</template>\n\n[l](#FOO)\n";
        $this->assertStringEndsWith("[l](#Foo)\n", Carve::importDocument($anchor, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testMarkdownHeadingFragmentsUnicodeAndNestedHeading(): void
    {
        // 0.1.17: a-markdown-destination-keeps-non-ascii.test.ts.
        $unicode = Carve::importDocument("# Über Uns\n\nSee [a](#über-uns).", ...Opts::import(['from' => 'gfm']));
        $this->assertStringContainsString('[a](#Über-Uns)', $unicode->source);
        $this->assertContains('link-fragment-case-rewritten', $unicode->codes());

        $quote = Carve::importDocument("> # Quote Head\n\n[quote](#quote-head)", ...Opts::import(['from' => 'gfm']));
        $this->assertStringContainsString('[quote](#Quote-Head)', $quote->source);
    }
}
