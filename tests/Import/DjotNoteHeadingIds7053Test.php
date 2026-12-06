<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// carve#7053: a heading inside a Djot note keeps the id djot.js gives it in source order; body heading ids stay
// generated. Ports the carve-js test `import/test/djot-note-heading-ids-7053.test.ts`.
final class DjotNoteHeadingIds7053Test extends TestCase
{
    /**
     * @var string
     */
    private const INPUT = "# a\n\n- r[^n]\n\n  [^n]: # a\n\n# a\n";

    public function testNoteHeadingKeepsItsDjotId(): void
    {
        $source = Carve::importDocument(self::INPUT, ...Opts::import(['from' => 'djot']))->source;

        $this->assertStringContainsString("[^n]: {#a-1}\n  = a\n", $source);
        $this->assertStringNotContainsString('{#a}', $source);
        $this->assertSame(implode("\n", [
            '<section id="a">',
            '  <h1>a</h1>',
            '  <ul>',
            '    <li>r<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></li>',
            '  </ul>',
            '</section>',
            '<section id="a-2">',
            '  <h1>a</h1>',
            '</section>',
            '<section role="doc-endnotes" aria-label="Footnotes">',
            '  <hr>',
            '  <ol>',
            '    <li id="fn1">',
            '      <h1 id="a-1">a</h1>',
            '      <p><a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>',
            '    </li>',
            '  </ol>',
            '</section>',
        ]), Carve::render($source));
    }

    public function testHeadingNestedInANote(): void
    {
        $this->assertStringContainsString(
            "[^n]: > {#a-1}\n  > = a\n",
            Carve::importDocument("# a\n\n- r[^n]\n\n  [^n]: > # a\n\n# a\n", ...Opts::import(['from' => 'djot']))->source,
        );
    }

    public function testInlineIdsBeforeTheNoteAreReserved(): void
    {
        $this->assertStringContainsString(
            "[^n]: {#a-2}\n  = a\n",
            Carve::importDocument("[x]{#a} and [y]{#a-1}\n\np[^n]\n\n[^n]: # a\n", ...Opts::import(['from' => 'djot']))->source,
        );
    }

    public function testQuotePairsAddNothingToTheId(): void
    {
        $this->assertStringContainsString(
            "[^n]: {#x-y-z}\n",
            Carve::importDocument("p[^n]\n\n[^n]: # x \"y\" 'z'\n", ...Opts::import(['from' => 'djot']))->source,
        );
    }
}
