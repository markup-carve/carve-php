<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-069: a comment in nested inline content does not have the content around it written twice at each depth.
 */
final class NestedCommentCostTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function forms(): array
    {
        return [
            'links' => ['[', '](u)', '<a href="u">', '</a>'],
            'strong' => ['{*', '*}', str_repeat('<strong>', 60), str_repeat('</strong>', 1)],
        ];
    }

    #[DataProvider('forms')]
    public function testACommentAtEachDepthIsWrittenOnce(string $open, string $close, string $start, string $end): void
    {
        $html = Carve::render(str_repeat($open, 60) . 'a' . str_repeat(" %% c\nb" . $close, 60) . "\n");

        $this->assertStringStartsWith('<p>' . $start . 'a', $html);
        $this->assertStringEndsWith('b' . $end . '</p>', $html);
        $this->assertSame(60, substr_count($html, "\nb"));
        $this->assertStringNotContainsString('%%', $html);
    }

    public function testANoteMarkInALinkWithACommentMovesOnce(): void
    {
        $html = Carve::render("[a^[n] %% c\nb](u)\n");

        $this->assertStringStartsWith('<p><a href="u">a' . "\n" . 'b</a><a id="fnref1"', $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }
}
