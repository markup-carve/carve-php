<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlusAttachTest extends TestCase
{
    /**
     * C2-B-242, C2-B-245 (carve#7873): an open fence body does not take a column-0 plus its item does not own, so the
     * plus takes effect, reads as a blank body line, and the region keeps the next lines in the open body (C2-B-248).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function openBodies(): array
    {
        return [
            'fence in an item' => ["- ```=html\n  x\n+\n+\n\ntail\n", "- ```=html\n  x\n\n  +\n\n  tail\n"],
            'fence with a lazy body line' => ["1. a\n   ```\n - y\n+\n> q\n", "1. a\n   ```\n - y\n\n   > q\n"],
            'fence in an item, text below' => ["- ```\n  x\n+\ny\n", "- ```\n  x\n\n  y\n"],
            'fence in a quote' => ["> ```\n> x\n+\ny\n", "> ```\n> x\n>\n> y\n"],
            'comment block in an item' => ["- %%%\n  x\n+\ny\n", "- %%%\n  x\n\n  y\n"],
            'line block without a stanza' => ["- ::: |\n+\ny\n", "- ::: |\n\n  y\n"],
            'line block target with a blank line' => ["- a\n+\n::: |\nb\n\nc\n:::\n", "- a\n\n  ::: |\n  b\n\n  c\n  :::\n"],
        ];
    }

    #[DataProvider('openBodies')]
    public function testPlusAfterAnOpenBodyTakesEffect(string $input, string $plusFree): void
    {
        $this->assertSame($plusFree, Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]));
        $this->assertSame(Carve::render($plusFree), Carve::render($input));
    }

    public function testPlusInsideAnOpenLineBlockIsALazyLine(): void
    {
        $input = "- ::: |\n  a\n+\nb\n";
        $this->assertSame($input, Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]));
        $this->assertStringContainsString("a<br>\n+<br>\nb", Carve::render($input));
    }

    /**
     * C2-B-253: a quote prefix starts at column 0, so a produced marker-line plus followed by a region line takes
     * `\+`.
     */
    public function testProducedMarkerPlusBeforeAQuotedRegionLineIsEscaped(): void
    {
        $input = "> - +\n+\ntail\n";
        $fixed = Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]);
        $this->assertSame("> - \\+\n>   tail\n", $fixed);
        $this->assertSame(Carve::render($input), Carve::render($fixed));
    }

    public function testProducedPlusBehindABareDotMarkerIsEscaped(): void
    {
        $input = ". +\n+\n- sibling\n";
        $fixed = Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]);
        $this->assertSame(". \\+\n- sibling\n", $fixed);
        $this->assertSame(Carve::render($input), Carve::render($fixed));
    }

    public function testLayoutReadsRegionLinesAsIndented(): void
    {
        $nodes = Carve::parseWithLayout("- a\n+\nText\n")->layout->jsonSerialize()['nodes'];
        $item = array_values(array_filter($nodes, static fn (array $n): bool => $n['path'] === '/children/0/children/0'));
        $this->assertSame('indent', $item[0]['continuationStyle']);
    }

    public function testUpgradeLintSkipsLiteralPlusInFence(): void
    {
        $codes = array_map(static fn ($d): string => $d->code->value, Carve::lint("```\n+\n```\n", Opts::of(['upgrade' => true])));
        $this->assertNotContains('deprecated-continuation-marker', $codes);
    }

    /**
     * C2-W-103: the finding carries the path of the block that reads the plus as text, as in carve-php 0.2.0.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function legacyPlusPaths(): array
    {
        return [
            'lazy line of a quoted paragraph' => ["> q\n+\n", '/children/0/children/0'],
            'paragraph after a list' => ["- a\n\n+\nb\n", '/children/1'],
            'own paragraph' => ["+\n", '/children/0'],
            'item body line' => ["- a\n  +\n", '/children/0/children/0/children/0'],
            'item in a quote' => ["> - a\n>   +\n> b\n", '/children/0/children/0/children/0/children/0'],
            'item marker line' => ["- +\n", '/children/0/children/0/children/0'],
            'nested quote' => ["> > x\n> > +\n", '/children/0/children/0/children/0'],
        ];
    }

    #[DataProvider('legacyPlusPaths')]
    public function testUpgradeLintReportsThePathOfTheLegacyPlus(string $input, string $path): void
    {
        $paths = [];
        foreach (Carve::lint($input, Opts::of(['upgrade' => true])) as $diagnostic) {
            if ($diagnostic->code->value === 'deprecated-continuation-marker') {
                $paths[] = $diagnostic->path;
            }
        }
        $this->assertSame([$path], $paths);
    }

    /**
     * C2-B-249, C2-B-250: a term or description at the target list's column stays in the region, and any other line
     * that closes the list ends it. A caption line stays only below a target that takes a caption (C2-B-147).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function descriptionTargets(): array
    {
        return [
            'description' => ["- +\n:: x\n: y", "- :: x\n  : y\n"],
            'ordered item' => ["1. +\n:: x\n: y\n", "1. :: x\n   : y\n"],
            'standalone plus' => ["- a\n+\n:: x\n: y\n", "- a\n\n  :: x\n  : y\n"],
            'quote host' => ["> a\n+\n:: x\n: y\n", "> a\n>\n> :: x\n> : y\n"],
            'second term' => ["- +\n:: x\n:: z\n: y\n", "- :: x\n  :: z\n  : y\n"],
            'comment below the term' => ["- +\n:: x\n%% c\n: y\n", "- :: x\n  %% c\n  : y\n"],
            'text below the term' => ["- +\n:: x\nlazy\n", "- :: x\nlazy\n"],
            'caption below the term' => ["- +\n:: x\n^ cap\n", "- :: x\n^ cap\n"],
            'caption below a table' => ["- +\n| a |\n^ cap\n", "- | a |\n  ^ cap\n"],
            'caption below an image' => ["- +\n![a](b)\n^ cap\n", "- ![a](b)\n  ^ cap\n"],
        ];
    }

    #[DataProvider('descriptionTargets')]
    public function testDescriptionListTargetTakesItsEntries(string $input, string $plusFree): void
    {
        $this->assertSame(Carve::render($plusFree), Carve::render($input));
    }

    public function testDescriptionStaysWithItsTerm(): void
    {
        $input = "- +\n:: x\n: y";
        $this->assertSame(
            "<ul>\n  <li>\n    <dl>\n      <dt>x</dt>\n      <dd>y</dd>\n    </dl>\n  </li>\n</ul>",
            Carve::render($input),
        );
        $this->assertSame("- :: x\n  : y\n", Carve::format($input));
    }

    /**
     * C2-B-190: a description that no longer fits is no entry of the target, so it ends the region; a term still fits.
     */
    public function testDescriptionPastTheNestingLimitEndsTheRegion(): void
    {
        $source = str_repeat('> ', 199) . "a\n+\n:: x\n";
        $this->assertStringEndsWith("</blockquote>\n<p>: y</p>", Carve::render($source . ": y\n"));
        $this->assertStringContainsString('<dt>z</dt>', Carve::render($source . ":: z\n"));
        $this->assertStringEndsWith('</blockquote>', Carve::render($source . ":: z\n"));
        $fits = str_repeat('> ', 198) . "a\n+\n:: x\n: y\n";
        $this->assertStringContainsString('<dd>y</dd>', Carve::render($fits));
    }

    /**
     * C2-B-137, C2-B-249: a comment line closes no container, so it stays in the region while the target is open.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function commentsInOpenTargets(): array
    {
        return [
            'description list' => ["- +\n:: x\n: ***\n%% c\n: y\n", "- :: x\n  : ***\n  %% c\n  : y\n"],
            'ordered list' => ["- +\n1. ***\n%% c\n2. k\n", "- 1. ***\n  %% c\n  2. k\n"],
            'quote' => ["- a\n+\n> ***\n%% c\n> k\n", "- a\n\n  > ***\n  %% c\n  > k\n"],
            'text below the comment' => ["- a\n+\n1. ***\n%% c\nz\n", "- a\n\n  1. ***\n  %% c\n\nz\n"],
        ];
    }

    #[DataProvider('commentsInOpenTargets')]
    public function testCommentKeepsAnOpenTarget(string $input, string $plusFree): void
    {
        $this->assertSame(Carve::render($plusFree), Carve::render($input));
    }
}
