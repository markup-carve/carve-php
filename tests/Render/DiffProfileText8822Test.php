<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8822: a change in a node whose element the profile leaves out is marked around its text (C2-H-165, C2-H-221).
 */
final class DiffProfileText8822Test extends TestCase
{
    /**
     * @var string
     */
    private const ONE_TWO = '<del class="carve-diff">one</del><ins class="carve-diff">two</ins>';

    /**
     * Each inline node that holds inline nodes, around `%s`.
     *
     * @var array<string, string>
     */
    private const NODES = [
        'strong' => '*%s*',
        'emphasis' => '/%s/',
        'underline' => '_%s_',
        'strike' => '~%s~',
        'superscript' => '{^%s^}',
        'subscript' => '{,%s,}',
        'insert' => '{+%s+}',
        'delete' => '{-%s-}',
        'highlight' => '{=%s=}',
        'span' => '[%s]{.x}',
        'small caps' => '[%s]{.smallcaps}',
        'link' => '[%s](/u)',
        'refused link' => '[%s](javascript:x)',
        'unresolved link' => '[%s][zz]',
        'note' => '^[%s]',
        'extension' => ':foo[%s]',
        'qualified extension' => ':a.b[%s]',
        'index entry' => ':index[%s]',
    ];

    #[DataProvider('cases')]
    public function testMarksTheText(string $before, string $after, RenderProfile $profile, string $expected): void
    {
        foreach (self::diffs($before, $after, $profile) as $path => $html) {
            self::assertSame('<p>' . $expected . '</p>', $html, $path);
        }
    }

    /**
     * @return iterable<array{string, string, \MarkupCarve\Carve\Option\RenderProfile, string}>
     */
    public static function cases(): iterable
    {
        $comment = RenderProfile::Comment;
        $minimal = RenderProfile::Minimal;
        $link = '<a href="/u" rel="nofollow ugc">a n ';
        foreach (
            [
                ['a [the %s]{.x} b', $comment, 'a the %s b'],
                ['a [the *big* %s]{.x} b', $comment, 'a the big %s b'],
                ['a [the *big* %s]{.x} b', $minimal, 'a the big %s b'],
                ['a {=the %s=} b', $minimal, 'a the %s b'],
                ['a {=the %s=} b', $comment, 'a <mark>the %s</mark> b'],
                ['a [p [n *%s*]{.y} q]{.x} b', $comment, 'a p n %s q b'],
                ['a [n *%s*](javascript:x) b', $comment, 'a n %s b'],
                ['a *n [the %s]{.x}* b', $comment, 'a <strong>n the %s</strong> b'],
                ['[a [n *%s*]{.x} b](/u)', $comment, $link . '%s b</a>'],
                ['[a [n *%s*](javascript:x) b](/u)', $comment, $link . '<strong>%s</strong> b</a>'],
            ] as [$source, $profile, $expected]
        ) {
            yield $source . ' under ' . $profile->value => [
                sprintf($source, 'one'), sprintf($source, 'two'), $profile, sprintf($expected, self::ONE_TWO),
            ];
        }
    }

    public function testMarksTheOldTextWhereTheNewNodeWritesNone(): void
    {
        foreach ([['a [one]{.x} b', 'a []{.x} b'], ['a [one](javascript:x) b', 'a [{% c %}](javascript:x) b']] as [$before, $after]) {
            foreach (self::diffs($before, $after, RenderProfile::Comment) as $path => $html) {
                self::assertSame('<p>a <del class="carve-diff">one</del> b</p>', $html, $path . ': ' . $after);
            }
        }
    }

    public function testMarksALinkAsAWholeWhenItsDefinitionIsRefusedNow(): void
    {
        $before = "a [n one *k*][r]\n\n[r]: /u\n";
        $after = "a [n two *k*][r]\n\n[r]: javascript:x\n";
        $expected = '<p>a <del class="carve-diff"><a href="/u" rel="nofollow ugc">n one <strong>k</strong></a></del>'
            . '<ins class="carve-diff">n two k</ins></p>';
        foreach (self::diffs($before, $after, RenderProfile::Comment) as $path => $html) {
            self::assertSame($expected, $html, $path);
        }
    }

    #[DataProvider('nodes')]
    public function testMarksAChangeInEachNode(string $outer): void
    {
        foreach (RenderProfile::cases() as $profile) {
            $this->check('a ' . $outer . ' b', $profile);
            foreach (self::NODES as $inner) {
                $this->check('a ' . sprintf($outer, 'p ' . $inner . ' q') . ' b', $profile);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nodes(): iterable
    {
        foreach (self::NODES as $name => $node) {
            yield $name => [$node];
        }
    }

    private function check(string $source, RenderProfile $profile): void
    {
        $before = sprintf($source, 'the *big* one');
        $after = sprintf($source, 'the *big* two');
        $options = new Options(profile: $profile);
        $next = Carve::render($after, $options);
        $changed = Carve::render($before, $options) !== $next;
        foreach (self::diffs($before, $after, $profile) as $path => $html) {
            $message = $path . ': ' . $after . ' under ' . $profile->value;
            self::assertSame(self::text($next), self::text(self::accepted($html)), $message);
            if ($changed) {
                self::assertStringContainsString('class="carve-diff"', $html, $message);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function diffs(string $before, string $after, RenderProfile $profile): array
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

    /**
     * The change view with every deletion dropped and every insertion accepted.
     */
    private static function accepted(string $html): string
    {
        $kept = preg_replace('~<del class="carve-diff">(?:(?!</?del).|<del>.*?</del>)*</del>~s', '', $html);

        return preg_replace('~<ins class="carve-diff">((?:(?!</?ins).|<ins>.*?</ins>)*)</ins>~s', '$1', (string)$kept) ?? '';
    }

    private static function text(string $html): string
    {
        return preg_replace('~<[^>]*>|\s~', '', $html) ?? '';
    }
}
