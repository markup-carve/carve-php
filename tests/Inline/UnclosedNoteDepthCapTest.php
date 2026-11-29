<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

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

    public function testUnclosedNotesKeepTheNearestPushedLinkBracketAt199Lines(): void
    {
        $source = str_repeat("\\[^[\\`[`[[^]\\[]][]\\[\n", 199);
        $paragraph = Carve::parse($source)->children[0] ?? null;
        $this->assertNotNull($paragraph);
        $children = $paragraph->children;
        $this->assertNotNull($children);

        $this->assertCount(394, $children);
        $this->assertSame('link', $children[392]->type);
        $this->assertSame(4122, $children[392]->start);
        $this->assertSame('text', $children[393]->type);
    }
}
