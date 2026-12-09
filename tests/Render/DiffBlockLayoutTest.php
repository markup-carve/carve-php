<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `renderDiff()` keeps code content and the render layout (markup-carve/carve#7954) and compares the blocks a profile
 * writes (markup-carve/carve#7955). The families compare the after side of each diff with `render(after)`.
 */
final class DiffBlockLayoutTest extends TestCase
{
    /**
     * @var string
     */
    private const F = '```';

    /**
     * DR-016 to DR-019 of the carve conformance file `diff-render.json`.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: string}>
     */
    public static function pinnedCases(): array
    {
        $f = self::F;

        return [
            'DR-016' => [
                "|= Price |\n| \$5 |\n",
                "|= Price |\n| \$6 and \$1 |\n",
                [],
                "<table>\n  <thead>\n    <tr><th scope=\"col\">Price</th></tr>\n  </thead>\n  <tbody>\n"
                . "    <tr><td>\$<del class=\"carve-diff\">5</del><ins class=\"carve-diff\">6 and \$1</ins></td></tr>\n"
                . "  </tbody>\n</table>",
            ],
            'DR-017' => [
                "- old\n\n  {$f}\n  x\n    y\n  {$f}\n",
                "- new\n\n  {$f}\n  x\n    y\n  {$f}\n",
                [],
                "<ul>\n  <li><del class=\"carve-diff\">old</del><ins class=\"carve-diff\">new</ins>\n"
                . "    <pre><code>x\n  y\n</code></pre>\n  </li>\n</ul>",
            ],
            'DR-018' => [
                ":: t\n: d\n",
                ":: t\n: e\n",
                ['profile' => 'comment'],
                "<p>t</p>\n<p><del class=\"carve-diff\">d</del><ins class=\"carve-diff\">e</ins></p>",
            ],
            'DR-019' => [
                ":: t\n: d\n\n  {$f}\n  x\n    y\n  {$f}\n",
                ":: t\n: d\n\n  {$f}\n  x\n    y\n  z\n  {$f}\n",
                [],
                "<dl>\n  <dt>t</dt>\n  <dd>\n    <p>d</p>\n    <del class=\"carve-diff\">\n      <pre><code>x\n  y\n</code></pre>\n"
                . "    </del>\n    <ins class=\"carve-diff\">\n      <pre><code>x\n  y\nz\n</code></pre>\n    </ins>\n  </dd>\n</dl>",
            ],
        ];
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<string, string> $options
     * @param string $html
     */
    #[DataProvider('pinnedCases')]
    public function testPinnedCase(string $before, string $after, array $options, string $html): void
    {
        self::assertSame($html, Carve::renderDiff(Carve::parse($before), Carve::parse($after), Opts::of($options)));
    }

    public function testAnUnchangedMultiLineItemKeepsItsDepth(): void
    {
        $after = "- a\n\n  b\n- d\n";
        self::assertSame(
            str_replace('<li>d</li>', '<li><del class="carve-diff">c</del><ins class="carve-diff">d</ins></li>', Carve::render($after)),
            Carve::renderDiff(Carve::parse("- a\n\n  b\n- c\n"), Carve::parse($after)),
        );
    }

    public function testASoftBreakBeforeInlineMarkupStaysAtColumnZero(): void
    {
        self::assertSame(
            "<blockquote><p>a\n<del class=\"carve-diff\"><code>b</code></del>"
            . "<ins class=\"carve-diff\"><code>c</code></ins></p></blockquote>\n<blockquote><p>q</p></blockquote>",
            Carve::renderDiff(Carve::parse("> a\n> `b`\n\n> q\n"), Carve::parse("> a\n> `c`\n\n> q\n")),
        );
    }

    public function testATaskItemKeepsTheLabelOfItsAuthoredBlocks(): void
    {
        $f = self::F;
        $after = "- [ ] one three\n\n  {$f}\n  c\n  {$f}\n";
        $options = Opts::of(['profile' => 'minimal']);
        $diff = Carve::renderDiff(Carve::parse("- [ ] one two\n\n  {$f}\n  c\n  {$f}\n"), Carve::parse($after), $options);
        preg_match('/aria-label="[^"]*"/', $diff, $got);
        preg_match('/aria-label="[^"]*"/', Carve::render($after, $options), $want);
        self::assertSame($want, $got);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function codeFamilies(): array
    {
        $bodies = [['x', '  y'], ['  a', 'b', '    c'], ['<b>', '  </b>']];
        $wraps = [
            static fn (callable $code): string => "- T\n\n" . $code('  ') . "\n",
            static fn (callable $code): string => "1. T\n\n" . $code('   ') . "\n",
            static fn (callable $code): string => "- [ ] T\n\n" . $code('  ') . "\n",
            static fn (callable $code): string => "- a\n- T\n\n" . $code('  ') . "\n- z\n",
            static fn (callable $code): string => "- a\n  - T\n\n" . $code('    ') . "\n",
            static fn (callable $code): string => "> - T\n>\n" . $code('>   ') . "\n",
            static fn (callable $code): string => "# H\n\n- T\n\n" . $code('  ') . "\n",
            static fn (callable $code): string => "- T\n\n  para\n\n" . $code('  ') . "\n",
            static fn (callable $code): string => ":: T\n: d\n\n" . $code('  ') . "\n",
        ];
        $fence = static fn (string $indent, array $lines): string => implode("\n", array_map(
            static fn (string $line): string => $indent . $line,
            [self::F, ...$lines, self::F],
        ));
        $out = [];
        foreach ($wraps as $w => $wrap) {
            foreach ($bodies as $b => $body) {
                foreach (['full', 'comment', 'minimal'] as $profile) {
                    $before = $wrap(static fn (string $indent): string => $fence($indent, $body));
                    $grown = $wrap(static fn (string $indent): string => $fence($indent, [...$body, 'z']));
                    $old = self::first('T', 'old', $before);
                    $options = ['profile' => $profile];
                    $out["$w/$b/$profile text"] = [$old, self::first('T', 'new', $before), $options];
                    $out["$w/$b/$profile code"] = [$old, self::first('T', 'old', $grown), $options];
                    $out["$w/$b/$profile added"] = [$old, $old . "\nadded\n", $options];
                }
            }
        }

        return $out;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function profileFamilies(): array
    {
        $shapes = [
            ":: t\n: T\n", ":: t\n: T\n:: u\n: v\n", "- a\n\n  :: t\n  : T\n", "> :: t\n> : T\n", "|= h |= k |\n| T | 2 |\n",
            "- T\n  - deep\n    - deeper\n      - deepest\n", "> > > T\n", "# T\n\npara\n", "::: note\nT\n:::\n",
            ":: t\n: - T\n  - b\n",
        ];
        $out = [];
        foreach (['comment', 'minimal', 'article'] as $profile) {
            foreach ($shapes as $s => $shape) {
                $options = ['profile' => $profile];
                $out["$profile/$s edit"] = [self::first('T', 'old', $shape), self::first('T', 'new', $shape), $options];
                $out["$profile/$s words"] = [self::first('T', 'one two', $shape), self::first('T', 'one three', $shape), $options];
                $out["$profile/$s added"] = [self::first('T', 'x', $shape), "first\n\n" . self::first('T', 'x', $shape), $options];
            }
        }

        return $out;
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<string, string> $options
     */
    #[DataProvider('codeFamilies')]
    #[DataProvider('profileFamilies')]
    public function testTheAfterSideIsTheRender(string $before, string $after, array $options): void
    {
        $diff = Carve::renderDiff(Carve::parse($before), Carve::parse($after), Opts::of($options));
        self::assertSame(self::layout(Carve::render($after, Opts::of($options))), self::layout(self::afterView($diff)));
    }

    private static function first(string $search, string $replace, string $subject): string
    {
        $at = strpos($subject, $search);

        return $at === false ? $subject : substr_replace($subject, $replace, $at, strlen($search));
    }

    /**
     * The after side of a diff: block markers and deleted runs removed, inserted runs unwrapped.
     */
    private static function afterView(string $html): string
    {
        $lines = [];
        $deleted = 0;
        foreach (explode("\n", $html) as $line) {
            $bare = trim($line);
            if ($bare === '<del class="carve-diff">') {
                $deleted++;

                continue;
            }
            if ($deleted > 0) {
                $deleted -= $bare === '</del>' ? 1 : 0;

                continue;
            }
            if ($bare !== '<ins class="carve-diff">' && $bare !== '</ins>') {
                $lines[] = $line;
            }
        }
        $html = (string)preg_replace('~<del class="carve-diff">.*?</del>~s', '', implode("\n", $lines));

        return (string)preg_replace('~</?ins\b[^>]*>~', '', $html);
    }

    /**
     * Markup lines without their indentation, which a block marker moves; text and code lines as they are.
     */
    private static function layout(string $html): string
    {
        $pre = false;
        $out = [];
        foreach (explode("\n", $html) as $line) {
            $markup = !$pre && preg_match('/^\s*(?:<|$)/', $line) === 1;
            preg_match_all('~<(/?)pre[\s>]~', $line, $tags, PREG_SET_ORDER);
            foreach ($tags as $tag) {
                $pre = $tag[1] === '';
            }
            if (!$markup) {
                $out[] = $line;
            } elseif (trim($line) !== '') {
                $out[] = trim($line);
            }
        }

        return implode("\n", $out);
    }
}
