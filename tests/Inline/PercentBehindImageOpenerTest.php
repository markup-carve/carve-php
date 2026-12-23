<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074 with C2-I-024, C2-I-077 and C2-I-089: a `%%` behind `![` is source where the image forms, also in a label,
 * and a comment where it does not (carve-php#7697, carve#8544, carve#8550).
 */
final class PercentBehindImageOpenerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function comments(): iterable
    {
        yield 'a backtick in the comment pairs with none below' => ["![ %%`\n^[`![[][^ %%][]^[", "<p>![\n^[`![[][^</p>"];
        yield 'the comment closes no note' => ["![^[ %%]\n[[][^[ x%]]]", "<p>![^[\n[[][^[ x%]]]</p>"];
        yield 'a label takes the bracket that would close the image' => ['![a [^ %% ](u)', '<p>![a [^</p>'];
        yield 'the own label of the image is cut' => ['![a][b %% c]', '<p>![a][b</p>'];
        yield 'a note closes behind an image that does not form' => [
            "x ![a ^[[^b %%\n](u)",
            "<p>x ![a ^[<a href=\"u\">^b\n</a></p>",
        ];

        yield 'an opener that closes only once a comment cuts a label' => [
            "![a [x] [^\n![ %% a[x]]][]",
            "<p>![a [x] [^\n![</p>",
        ];

        // More openers than passes.
        yield 'many openers' => [str_repeat('![a [^', 20) . ' %% b', '<p>' . str_repeat('![a [^', 20) . '</p>'];
        yield 'many comments that hide the next opener' => [
            str_repeat("x ![ %% hidden {%\n", 9) . 'end %}',
            '<p>' . str_repeat("x ![\n", 9) . 'end %}</p>',
        ];
    }

    #[DataProvider('comments')]
    public function testPercentIsACommentWhereNoImageForms(string $source, string $html): void
    {
        $this->assertSame($html, Carve::render($source));
    }

    public function testAFootnoteReferenceBelowTheCommentIsRead(): void
    {
        $this->assertStringStartsWith(
            "<p>![^[[\n<a ",
            Carve::render("![^[[ %%``]`\n[^ x%`]\n\n[^x%`]: note\n"),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function alts(): iterable
    {
        foreach (['a [^ %% b] c', 'a [x][k[ %% ] c', 'a [x][k %% b] c', 'a ![x][k[ %% ] c', '^[ %%[^]]'] as $alt) {
            yield $alt => [$alt];
        }
    }

    #[DataProvider('alts')]
    public function testPercentIsSourceInTheAltOfAnImage(string $alt): void
    {
        $image = '<img src="u" alt="' . $alt . '">';
        $this->assertSame($image, Carve::render("![$alt](u)"));
        $this->assertSame("<p>x $image</p>", Carve::render("x ![$alt](u)"));
        $this->assertSame([], Carve::lint("![$alt](u)"));
        $capped = ' ' . str_repeat('[', 200) . '![';
        $this->assertSame("<p>x $image$capped</p>", Carve::render("x ![$alt](u)$capped"));
    }

    public function testAnImageBehindOpenersThatFormNoneIsKept(): void
    {
        // Also behind more of them than passes.
        foreach ([1, 6, 20] as $count) {
            $openers = str_repeat('![a [^', $count);
            $this->assertSame("<p>x $openers<img src=\"u\" alt=\" %% \"></p>", Carve::render("x $openers![ %% ](u)"));
        }
    }

    public function testAnImageBelowManyCommentsIsKept(): void
    {
        foreach ([1, 4, 20] as $count) {
            $this->assertSame(
                '<p>' . str_repeat("x ![\n", $count) . 'y <img src="u" alt="[^[] %% ">]</p>',
                Carve::render(str_repeat("x ![ %% ^[\n", $count) . 'y ![[^[] %% ](u)]'),
            );
        }
    }

    public function testALabelInTheAltIsKeptAboveManyComments(): void
    {
        $source = "y ![a [^ %% b] c](u)\n" . str_repeat("x ![ %% ]\n", 9);
        $html = "<p>y <img src=\"u\" alt=\"a [^ %% b] c\">\n" . str_repeat("x ![\n", 9);
        $this->assertSame($html . 'z</p>', Carve::render($source . 'z'));
        $this->assertSame($html . '<a href="v">z</a></p>', Carve::render($source . '[z](v)'));
        // An image that a note takes the bracket from keeps no comment below it.
        $source = "x ^[ ![a [^x %% [b] c](u)\n" . str_repeat("x ![ %% [[\n", 9) . str_repeat(']', 10) . ' [z](v)';
        $this->assertStringNotContainsString('%%', Carve::render($source));
    }

    /**
     * Each line reads as it does alone, whatever many lines with a `%%` behind an unformed image stand below (carve#8563).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function linesBelow(): iterable
    {
        yield 'closed' => ['![ %% ]', '!['];
        yield 'closed behind text' => ['![ %% h ]', '!['];
        yield 'open' => ['![ %%', '!['];
        yield 'with an open tail' => ['![ %% ](u', '!['];
        yield 'behind an open note' => ['^[ ![ %% ]', '^[ !['];
        yield 'with a caret bracket behind a closed note' => ['![ [^ %% ]', '![ [^'];
    }

    #[DataProvider('linesBelow')]
    public function testManyUnformedImagesBelowLeaveALineAsItIs(string $line, string $read): void
    {
        foreach ([8, 9, 40] as $count) {
            $source = "x ^[![a [^x %% [b] c] d](u)]\n" . str_repeat("x $line\n", $count) . '[z](v)';
            $html = Carve::render($source);
            $this->assertStringContainsString('<img src="u" alt="a [^x %% [b] c] d">', $html);
            $this->assertStringContainsString("</a>\n" . str_repeat("x $read\n", $count) . '<a href="v">z</a></p>', $html);
        }
    }

    public function testMoreUnformedImagesThanTheDepthCapLeaveALineAsItIs(): void
    {
        $html = Carve::render("x ^[![a [^x %% [b] c] d](u)]\n" . str_repeat("x ![ %% ]\n", 400) . 'z');
        $this->assertStringContainsString('<img src="u" alt="a [^x %% [b] c] d">', $html);
        $html = Carve::render("x ^[![a [^x %% [b] c] d](u)]\n" . str_repeat("x ![ %% ]\n", 400) . '[z](v)');
        $this->assertStringContainsString('<img src="u" alt="a [^x %% [b] c] d">', $html);
    }

    /**
     * The note never closes, so its `^[` is text, and the image behind it forms (carve#8559).
     */
    public function testAnImageBehindAnUnclosedNoteKeepsACaretBracket(): void
    {
        foreach (['[^] %% ', '[^] %% [^] b', '[^][^] %% ', '[^][^ %% ][^](v)', '[^][^ %% a %% ] %% '] as $alt) {
            $this->assertSame("<p>^[<img src=\"u\" alt=\"$alt\"></p>", Carve::render("^[![$alt](u)"));
        }
        $this->assertSame('<p>^[![[^]</p>', Carve::render('^[![[^] %% ]'));
    }

    public function testAnUndefinedImageReferenceShowsItsSource(): void
    {
        foreach (['![^[ %[^ %%]]][]', '![ %%^[[^][^][]', '![^[ %%[^]]][]'] as $source) {
            $this->assertSame("<p>$source</p>", Carve::render($source));
            $codes = array_map(static fn ($entry): string => $entry->code->value, Carve::lint($source));
            $this->assertSame(['unresolved-reference-link'], $codes);
        }
    }
}
