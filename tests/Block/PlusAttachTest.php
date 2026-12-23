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

    /**
     * C2-B-249, C2-B-250, C2-B-253: the lines that belong to the target, and the first line that does not.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function regionEnds(): array
    {
        return [
            'description below a marker-line plus' => ["- +\n:: x\n: y\n", "- :: x\n  : y\n"],
            'ordered item' => ["1. +\n:: x\n: y\n", "1. :: x\n   : y\n"],
            'standalone plus' => ["- a\n+\n:: x\n: y\n", "- a\n\n  :: x\n  : y\n"],
            'quote host' => ["> a\n+\n:: x\n: y\n", "> a\n>\n> :: x\n> : y\n"],
            'second term' => ["- +\n:: x\n: y\n:: z\n: w\n", "- :: x\n  : y\n  :: z\n  : w\n"],
            'text after a term' => ["- +\n:: x\nb\n", "- :: x\nb\n"],
            'caption below a target without one' => ["- a\n+\n= h\n^ c\n", "- a\n\n  = h\n^ c\n"],
            'caption below a description list' => ["- +\n:: x\n^ c\n", "- :: x\n^ c\n"],
            'comment, then a caption of an open quote' => ["- a\n+\n> ***\n%% k\n^ c\n", "- a\n\n  > ***\n  %% k\n  ^ c\n"],
            'comment inside an open description' => ["- +\n:: x\n: ***\n%% k\n: y\n", "- :: x\n  : ***\n  %% k\n  : y\n"],
            'comment after an unclosed fence' => ["- a\n+\n- ```\n%% k\n    d\n", "- a\n\n  - ```\n%% k\n    d\n"],
            'host sibling after an unclosed fence' => ["- a\n+\n- ```\n- l\n", "- a\n\n  - ```\n- l\n"],
            'second plus after an unclosed fence' => ["- a\n+\n- ```\n+\nb\n", "- a\n\n  - ```\n\n    b\n"],
            'lazy line of an open stanza' => ["> - +\n- ::: |\n  a\n> q\n", "> - - ::: |\n>     a\n> q\n"],
        ];
    }

    #[DataProvider('regionEnds')]
    public function testRegionTakesTheLinesOfItsTarget(string $input, string $plusFree): void
    {
        $this->assertSame(Carve::render($plusFree), Carve::render($input));
        $this->assertSame(Carve::format($plusFree), Carve::format($input));
    }

    public function testDescriptionBelowAnAttachedTermRendersInTheItem(): void
    {
        $this->assertSame(
            "<ul>\n  <li>\n    <dl>\n      <dt>x</dt>\n      <dd>y</dd>\n    </dl>\n  </li>\n</ul>",
            Carve::render("- +\n:: x\n: y"),
        );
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

    public function testACommentOfALineBlockNamesThePlusThatEndsIt(): void
    {
        $input = "- ::: |\n %%%\n+\nx\n  :::\n";
        $messages = array_map(static fn ($entry): string => $entry->message, Carve::lint($input));
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('a continuation marker on line 3 ends it', $messages[0]);
        $trees = array_map(
            static fn (string $source): string => preg_replace(
                '/"srcByteLength":\d+,/',
                '',
                Carve::encodeTree(Carve::parse($source, positions: false)),
            ) ?? '',
            [$input, "- ::: |\n %%%\n  %%%\n\n  x\n    :::\n"],
        );
        $this->assertSame($trees[1], $trees[0]);
    }

    /**
     * C2-B-242: the bare quote mark refuses the plus below it; merged with the marker line it would not.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function plusBelowAMergedQuoteMark(): array
    {
        $kept = static fn (string $source): array => [$source, $source];

        return [
            'in a quote' => $kept("> - +\n>\n+\nx\n"),
            'at the start' => $kept("- +\n>\n+\nx\n"),
            'with a comment below' => $kept("- +\n>\n+\n%% c\nx\n"),
            'with a comment that is no region marker' => $kept("- +\n>\n+\n%% #region\nx\n"),
            'with CRLF' => $kept("- +\r\n>\r\n+\r\nx\r\n"),
            'refused by a blank line too' => ["- +\n>\n+\n\nx\n", "- >\n+\n\nx\n"],
            'refused by an indented line too' => ["- +\n>\n+\n x\n", "- >\n+\n x\n"],
            'refused by a region marker too' => ["- +\n>\n+\n%% #region a\nx\n", "- >\n+\n%% #region a\nx\n"],
            'below a standalone plus' => ["> a\n+\n>\n+\nx\n", "> a\n>\n> >\n+\nx\n"],
        ];
    }

    #[DataProvider('plusBelowAMergedQuoteMark')]
    public function testARewriteLetsNoRefusedPlusTakeEffect(string $input, string $fixed): void
    {
        $this->assertSame($fixed, Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]));
        $this->assertSame(Carve::render($input), Carve::render($fixed));
    }

    public function testPlusInsideAttachedCodeKeepsItsSpelling(): void
    {
        foreach (["```\n- +\nb\n```", "::: note\nx `a\n- +\nb`\n:::"] as $target) {
            $input = "> a\n+\n" . $target . "\n";
            $fixed = Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]);
            $this->assertSame("> a\n>\n> " . str_replace("\n", "\n> ", $target) . "\n", $fixed);
            $this->assertSame(Carve::render($input), Carve::render($fixed));
        }
    }

    public function testPlusBesideAClosedFenceInAnAttachedDivIsEscaped(): void
    {
        foreach (["- x\n", "- ```\n"] as $above) {
            $input = "> a\n+\n::: note\n" . $above . "- +\nb\n:::\n";
            $fixed = Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]);
            $this->assertStringContainsString("\n> - \\+\n> b\n", $fixed);
            $this->assertSame(Carve::render($input), Carve::render($fixed));
        }
    }

    public function testProducedPlusBehindNestedMarkersIsEscaped(): void
    {
        $cases = [
            "- +\n1. +\n- l\n" => "- 1. \\+\n- l\n",
            "- +\n> - +\n```\n" => "- > - \\+\n```\n",
            "> a\n+\n:: x\n: -{.c} +\nb\n" => "> a\n>\n> :: x\n> : -{.c} \\+\n> b\n",
            "1. +\n- [x] +\nb\n" => "1. - [x] +\n   b\n",
            "> a\n+\n- [x] +\nb\n" => "> a\n>\n> - [x] \\+\n> b\n",
            "- +\n:: - +\nb\n" => "- :: - +\nb\n",
            "- +\n> +\n- b\n" => "- > +\n- b\n",
            "> a\n+\n:: x\n: - +\nb\n" => "> a\n>\n> :: x\n> : - \\+\n> b\n",
        ];
        foreach ($cases as $input => $expected) {
            $fixed = Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]);
            $this->assertSame($expected, $fixed);
            $this->assertSame(Carve::render($input), Carve::render($fixed));
        }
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

    /**
     * C2-B-052, C2-B-113, C2-B-250 (carve#8478): three blank lines end the target list, also where an unclosed body holds
     * them back, so the marker below them opens a sibling outside the region.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function listsEndedByBlankLines(): array
    {
        return [
            'description list' => ["- +\n:: x\n: ```\n\n\n\n:: y\n", "- :: x\n  : ```\n    ```\n\n:: y\n"],
            'ordered list' => ["- +\n1. ```\n\n\n\n2. y\n", "- 1. ```\n     ```\n\n2. y\n"],
            'comment block' => ["- +\n* %%%\n\n\n\n* y\n", "- * %%%\n    %%%\n\n* y\n"],
            'standalone plus' => ["> a\n+\n1. ```\n\n\n\n2. y\n", "> a\n>\n> 1. ```\n>    ```\n\n2. y\n"],
            'two blank lines' => ["- +\n1. ```\n\n\n2. y\n", "- 1. ```\n     ```\n\n  2. y\n"],
        ];
    }

    #[DataProvider('listsEndedByBlankLines')]
    public function testThreeBlankLinesEndTheTargetList(string $input, string $plusFree): void
    {
        $this->assertSame(Carve::render($plusFree), Carve::render($input));
    }

    /**
     * C2-B-256 (carve#8476): the plus ends a body that opened left of the content column of its item.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function leftBodies(): array
    {
        return [
            'second plus in a quote' => [
                "> a\n+\n- ***\n%% x\n ```\n+\nx\n",
                "> a\n>\n> - ***\n> %% x\n>  ```\n>   ```\n>\n>   x\n",
                "<blockquote>\n  <p>a</p>\n  <ul>\n    <li>\n      <hr>\n      <pre><code></code></pre>\n      <p>x</p>\n"
                . "    </li>\n  </ul>\n</blockquote>",
            ],
            'fence with a line of code' => [
                "- a\n\n ```\n y\n+\nx\n",
                "- a\n\n ```\n y\n  ```\n\n  x\n",
                "<ul>\n  <li>a\n    <pre><code>y\n</code></pre>\n    <p>x</p>\n  </li>\n</ul>",
            ],
            'line feeds with carriage returns' => [
                "- a\r\n\r\n ```\r\n+\r\nx\r\n",
                "- a\r\n\r\n ```\r\n  ```\r\n\r\n  x\r\n",
                "<ul>\n  <li>a\n    <pre><code></code></pre>\n    <p>x</p>\n  </li>\n</ul>",
            ],
            'comment block' => [
                "1. a\n\n  %%%%\n+\nx\n",
                "1. a\n\n  %%%%\n   %%%%\n\n   x\n",
                "<ol>\n  <li>a\n    <p>x</p>\n  </li>\n</ol>",
            ],
            'caption line below the plus' => [
                "- a\n\n ```\n+\n^ c\n",
                "- a\n\n ```\n  ```\n\n  ^ c\n",
                "<ul>\n  <li>a\n    <pre><code></code></pre>\n    <p>^ c</p>\n  </li>\n</ul>",
            ],
            'fence at the content column goes on' => [
                "- a\n\n  ```\n+\nx\n",
                "- a\n\n  ```\n\n  x\n",
                "<ul>\n  <li>a\n    <pre><code>\nx\n</code></pre>\n  </li>\n</ul>",
            ],
            'fence right of the content column goes on' => [
                "- a\n\n   ```\n+\nx\n",
                "- a\n\n   ```\n\n  x\n",
                "<ul>\n  <li>a\n    <pre><code>\nx\n</code></pre>\n  </li>\n</ul>",
            ],
            'fence in a quote goes on' => [
                "> ```\n+\nx\n",
                "> ```\n>\n> x\n",
                "<blockquote>\n  <pre><code>\nx\n</code></pre>\n</blockquote>",
            ],
            'comment block in a line block, which goes on' => [
                "- ::: |\n %%%\n+\nx\n  :::\n",
                "- ::: |\n %%%\n  %%%\n\n  x\n    :::\n",
                "<ul>\n  <li>\n    <div class=\"line-block\">\n      <p>x</p>\n    </div>\n  </li>\n</ul>",
            ],
            'line block goes on (C2-B-130)' => [
                "- a\n\n ::: |\n+\nx\n",
                "- a\n\n ::: |\n\n  x\n",
                "<ul>\n  <li>a\n    <div class=\"line-block\">\n      <p>x</p>\n    </div>\n  </li>\n</ul>",
            ],
        ];
    }

    #[DataProvider('leftBodies')]
    public function testPlusEndsABodyLeftOfTheContentColumn(string $input, string $plusFree, string $html): void
    {
        $this->assertSame($plusFree, Fixer::fix($input, ['rules' => ['plus-attach' => 'on']]));
        $this->assertSame($html, Carve::render($input));
        $this->assertSame($html, Carve::render($plusFree));
    }
}
