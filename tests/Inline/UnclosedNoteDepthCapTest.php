<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-118: an unclosed note keeps its scan-time depth after it becomes text.
 */
final class UnclosedNoteDepthCapTest extends TestCase
{
    public function testUnclosedNotesKeepLaterStrongOpenersPastTheCapAsText(): void
    {
        $html = Carve::render(str_repeat("[a ^[b *c*\n", 150));
        $lines = explode("\n", $html);

        $this->assertSame(99, substr_count($html, '<strong>c</strong>'));
        $this->assertSame('[a ^[b <strong>c</strong>', $lines[98]);
        $this->assertSame('[a ^[b *c*', $lines[99]);
        $this->assertSame('[a ^[b *c*</p>', $lines[149]);
    }

    /**
     * carve#7922: a note that turns out unclosed hands back no depth room; star 101 is text at the cap.
     */
    public function testUnclosedNotesKeepBoundingTheirStarsPastTheCap(): void
    {
        $html = Carve::render(str_repeat('^[*', 101) . 'x*');

        $this->assertSame('<p>' . str_repeat('^[<strong>^[</strong>', 50) . '^[*x*</p>', trim($html));
        $this->assertSame(50, substr_count(Carve::render(str_repeat('^[*', 100) . 'x*'), '<strong>'));
        $this->assertSame(51, substr_count(Carve::render(str_repeat('^[*', 103) . 'x*'), '<strong>'));
    }

    /**
     * carve-php#6997: unit 101's bracket is text at the cap, so `]]` closes notes 100 and 99; note 99 forms.
     */
    public function testNoteClosingPastTheCapFormsAfterStarOpeners(): void
    {
        $html = Carve::render(str_repeat('^[*', 101) . 'x*]]');
        $paragraph = str_repeat('^[<strong>^[</strong>', 49);
        $note = '<li id="fn1">' . "\n" . '      <p><strong>^[</strong>^[*x*]<a href="#fnref1"';

        $this->assertStringStartsWith('<p>' . $paragraph . '<a id="fnref1" href="#fn1" role="doc-noteref">', $html);
        $this->assertStringContainsString($note, $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }

    public function testNoteClosingPastTheCapFormsBehindEmptyCaretLabels(): void
    {
        $html = Carve::render(str_repeat('^[^[*[^]', 100) . 'x*]]');
        $paragraph = '<p>^[^[' . str_repeat('<strong>[^]^[^[</strong>[^]^[^[', 48) . '*[^]^[';
        $note = '<li id="fn1">' . "\n" . '      <p><strong>[^]^[^[</strong>[^]^[^[*[^]x*]<a href="#fnref1"';

        $this->assertStringStartsWith($paragraph . '<a id="fnref1" href="#fn1" role="doc-noteref">', $html);
        $this->assertStringContainsString($note, $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }

    /**
     * Inside a note that closes, a caret pair that starts a note read as text is still an ordinary bracket.
     */
    public function testCaretPairOfATextNoteInsideAClosingNoteIsABracket(): void
    {
        $html = Carve::render(str_repeat('^[', 199) . '*[^[^[*[^]^[^[*[^]^[*^[***]^[^[*[^][^[*[^]x*]');
        $note = '<p><strong>[^[^[</strong>[^]^[^[*[^]^[*^[***]^[^[*[^][^[*[^]x*<a href="#fnref1"';

        $this->assertStringStartsWith('<p>' . str_repeat('^[', 198) . '<a id="fnref1"', $html);
        $this->assertStringContainsString($note, $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }

    /**
     * carve-php#7014: past the cap the note passes read on, so the last `^[` of each unit still forms its note.
     */
    public function testLaterNoteAfterUnclosedOpenersFormsPastTheCap(): void
    {
        $html = Carve::render(str_repeat('^[^[[^[[]]^[] a ', 67));

        $this->assertSame(67, substr_count($html, 'role="doc-noteref"'));
        $unit = '^[^[[^[[]]<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a> a ';
        $this->assertStringStartsWith('<p>' . $unit . '^[^[[^[[]]<a id="fnref2"', $html);
        $this->assertStringContainsString('<li id="fn67">' . "\n" . '      <p><a href="#fnref67"', $html);
    }

    public function testUnclosedNotesKeepTheNearestPushedLinkBracketAt199Lines(): void
    {
        $source = str_repeat("\\[^[\\`[`[[^]\\[]][]\\[\n", 199);
        $paragraph = Carve::parse($source)->children[0] ?? null;
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $children = $paragraph->children;

        $this->assertCount(394, $children);
        $this->assertSame('link', $children[392]->type()->value);
        $this->assertSame(4122, $children[392]->pos?->startOffset);
        $this->assertSame('text', $children[393]->type()->value);
    }

    public function testNoteRefusedAtTheCapLeavesRoomForALaterLink(): void
    {
        $source = '^[a ' . str_repeat('{*', 199) . '^[b ' . str_repeat('*}', 199)
            . str_repeat('{*', 198) . '[x](u)';

        $this->assertStringEndsWith('<a href="u">x</a></p>', Carve::render($source));
    }

    public function testAllCaretProbeDoesNotLetACappedBracketTakeTheNoteCloser(): void
    {
        $source = '^[a ' . str_repeat('{*', 197) . '^[b ' . str_repeat('*}', 197)
            . str_repeat('{*', 197) . '[a](u)';
        $paragraph = Carve::parse($source)->children[0] ?? null;
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $children = $paragraph->children;

        $this->assertSame('inline_footnote', $children[1]->type()->value);
        $this->assertSame(398, $children[1]->pos?->startOffset);
    }

    /**
     * carve-php#7049: past the cap a braced closer behind an open bracket reads as a bare `*` that can only open, so
     * it is text and `{*` pairs with nothing; one entry lower the bare `*` counts and `{*` pairs.
     */
    public function testBracedCloserReadAsABareOpenerAtTheCapIsText(): void
    {
        $this->assertSame('<p>' . str_repeat('[', 198) . '{*[ *}</p>', trim(Carve::render(str_repeat('[', 198) . '{*[ *}')));
        $this->assertSame(
            '<p>' . str_repeat('^[', 198) . '{*[/ *}</p>',
            trim(Carve::render(str_repeat('^[', 198) . '{*[/ *}')),
        );
        $this->assertSame(
            '<p>' . str_repeat('[', 197) . '<strong>[ </strong></p>',
            trim(Carve::render(str_repeat('[', 197) . '{*[ *}')),
        );
    }

    /**
     * markup-carve/carve#7956: read with every caret pair open, `[^1]` takes the `]` of the first note, so the second
     * `^[` is read with its caret pairs open as well and stays unclosed text; only the first note forms.
     */
    public function testSecondNoteBehindANoteAtTheCapStaysText(): void
    {
        $html = Carve::render(str_repeat('[', 198) . '*^[[^1]^[[^1]');

        $this->assertStringStartsWith(
            '<p>' . str_repeat('[', 198) . '*<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>^[[^1]</p>',
            $html,
        );
        $this->assertStringContainsString('<p>[^1<a href="#fnref1"', $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }
}
