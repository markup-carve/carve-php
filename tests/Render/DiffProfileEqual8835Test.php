<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * carve#8835: a change that leaves the text a profile writes as it is, is no change of the view (C2-H-165, C2-H-219).
 */
final class DiffProfileEqual8835Test extends TestCase
{
    /**
     * @var string
     */
    private const ONE_TWO = '<del class="carve-diff">one</del><ins class="carve-diff">two</ins>';

    #[DataProvider('equalTexts')]
    public function testWritesNoMark(string $before, string $after): void
    {
        $next = Carve::render($after, new Options(profile: RenderProfile::Comment));
        self::assertSame($next, Carve::render($before, new Options(profile: RenderProfile::Comment)));
        foreach (self::diffs($before, $after, RenderProfile::Comment) as $path => $html) {
            self::assertSame($next, $html, $path);
        }
    }

    #[TestWith(['article', '`r`{=html} ', DiagnosticCode::ProfileConstructDegraded])]
    #[TestWith(['minimal', '$`m` ', DiagnosticCode::ProfileConstructDegraded])]
    #[TestWith(['minimal', '{# c #}', DiagnosticCode::ProfileConstructDegraded])]
    #[TestWith(['comment', '[x](javascript:1) ', DiagnosticCode::DestinationDenied])]
    public function testThrowsOnlyForALossThatIsNotAllowed(string $profile, string $lost, DiagnosticCode $code): void
    {
        $other = $code === DiagnosticCode::DestinationDenied ? DiagnosticCode::ProfileConstructDegraded : DiagnosticCode::DestinationDenied;
        [$old, $next] = [Carve::parse($lost . 'a'), Carve::parse($lost . 'b')];
        foreach ([[], [Name::Citations]] as $extensions) {
            $options = static fn (DiagnosticCode $allowed): Options => new Options(
                profile: RenderProfile::from($profile),
                strictLosses: true,
                allowLosses: [$allowed],
                extensions: $extensions,
            );
            self::assertStringContainsString(
                '<del class="carve-diff">a</del><ins class="carve-diff">b</ins>',
                Carve::renderDiff($old, $next, $options($code)),
            );
            self::assertSame(Carve::render($lost . 'b', $options($code)), Carve::renderDiff($next, $next, $options($code)));
            // The loss of the old tree alone throws as well.
            foreach ([$next, Carve::parse('b')] as $after) {
                try {
                    Carve::renderDiff($old, $after, $options($other));
                    self::fail('A loss that is not allowed must throw.');
                } catch (CarveRenderError) {
                    self::addToAssertionCount(1);
                }
            }
        }
    }

    /**
     * @return array<array{string, string}>
     */
    public static function equalTexts(): array
    {
        return [
            ['a [x]{.p}', 'a [x]{.q}'],
            ['a [x]{.p} b', 'a x b'],
            ['[one *two*]{.x}', '[*one* two]{.x}'],
            ['[one two]{.x}', '[one]{.x} two'],
            ["[it's]{.x} so", "it's so"],
            ['a [n](javascript:x)', 'a [*n*](javascript:y)'],
            ['a [n](javascript:x) b', 'a n b'],
            ['[a [n](javascript:x) b][zz]', '[a n b][zz]'],
            ['[a [n](javascript:x) b](/u)', '[a n b](/u)'],
            ['a {# c #}b', 'a b'],
            ['a {% c %}b', 'a b'],
            ["a\n%% c\nb", "a\nb"],
            ['*a [x]{.p}* b', '*a x* b'],
            ['- a [x]{.p}', '- a [x]{.q}'],
            [":: t\n: a [x]{.p}", ":: t\n: a [x]{.q}"],
            ['> a [x]{.p}', '> a [x]{.q}'],
            ["a [x[^n]]{.p}\n\n[^n]: N", "a x[^n]\n\n[^n]: N"],
            ["a [^n]\n\n[^n]: N", "a \\[^n]\n\n[^n]: N"],
        ];
    }

    #[DataProvider('changedTexts')]
    public function testMarksTheChangeOfTheTextAlone(string $before, string $after, RenderProfile $profile, string $text): void
    {
        foreach (self::diffs($before, $after, $profile) as $path => $html) {
            self::assertSame('<p>' . $text . '</p>', $html, $path);
        }
    }

    /**
     * @return array<array{string, string, \MarkupCarve\Carve\Option\RenderProfile, string}>
     */
    public static function changedTexts(): array
    {
        $comment = RenderProfile::Comment;

        return [
            ['[a [x]{.p}]{.s} one', '[a [x]{.q}]{.s} two', $comment, 'a x ' . self::ONE_TWO],
            ['a [x]{.p} b one', 'a x b two', $comment, 'a x b ' . self::ONE_TWO],
            ['a [*n* one](javascript:x)', 'a [n two](javascript:y)', $comment, 'a n ' . self::ONE_TWO],
            ['a `r`{=html} one', 'a r two', RenderProfile::Article, 'a r ' . self::ONE_TWO],
        ];
    }

    public function testReadsALoneImageWrittenAsTextAsAParagraph(): void
    {
        foreach (self::diffs('- ![i](i.png)', "- ![i](i.png)\n  ^ x", RenderProfile::Minimal) as $path => $html) {
            self::assertSame(
                "<ul>\n  <li>[img: i]\n    <ins class=\"carve-diff\">\n      <p>x</p>\n    </ins>\n  </li>\n</ul>",
                $html,
                $path,
            );
        }
    }

    public function testStillMarksTheAuthoredChangeWithoutAProfile(): void
    {
        foreach (self::diffs('a [x]{.p}', 'a [x]{.q}') as $path => $html) {
            self::assertSame(
                '<p>a <del class="carve-diff"><span class="p">x</span></del><ins class="carve-diff"><span class="q">x</span></ins></p>',
                $html,
                $path,
            );
        }
    }

    public function testStillRefusesALossOfTheOldTree(): void
    {
        try {
            Carve::renderDiff(
                Carve::parse('[x]{.p} y'),
                Carve::parse('z'),
                new Options(profile: RenderProfile::Comment, strictLosses: true),
            );
            self::fail('The diff was not refused');
        } catch (CarveRenderError $error) {
            self::assertSame(['profile-construct-degraded'], array_map(static fn ($entry) => $entry->code->value, $error->diagnostics));
        }
    }

    public function testAnUnchangedCodeBlockKeepsItsSourceLine(): void
    {
        $tree = Carve::parse("a\n\n```\nx\n```\n");
        $options = new Options(
            profile: RenderProfile::Article,
            sourceLines: true,
            codeBlockRenderer: static fn (CodeBlock $node, string $html): string => $html,
        );
        self::assertSame(Carve::render($tree, $options), Carve::renderDiff($tree, $tree, $options));
    }

    public function testAHostThatEditsACodeBlockKeepsTheSourceLineOfEachSide(): void
    {
        $tree = Carve::parse("a\n\n```\nx\n```\n");
        foreach ([RenderProfile::Full, RenderProfile::Article] as $profile) {
            $options = new Options(
                profile: $profile,
                sourceLines: true,
                codeBlockRenderer: static fn (CodeBlock $node, string $html): string => str_replace('<pre', '<pre class="c"', $html),
            );
            self::assertSame(Carve::render($tree, $options), Carve::renderDiff($tree, $tree, $options));
            $deleted = Carve::renderDiff($tree, Carve::parse("a\n"), $options);
            self::assertStringContainsString('&lt;pre class="c"&gt;', $deleted);
            self::assertStringNotContainsString('data-source-line="3"', $deleted);
        }
    }

    /**
     * @return array<string, string> The change view of the readonly path and of the engine path.
     */
    private static function diffs(string $before, string $after, RenderProfile $profile = RenderProfile::Full): array
    {
        $old = Carve::parse($before);
        $next = Carve::parse($after);

        return [
            'readonly path' => Carve::renderDiff($old, $next, new Options(profile: $profile)),
            'engine path' => DiffRenderer::render(
                TypedSources::internal($old),
                TypedSources::internal($next),
                ['profile' => $profile->value],
            ),
        ];
    }
}
