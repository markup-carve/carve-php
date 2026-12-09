<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7120, C2-I-089: with no `]` in the content, the candidate pass that turns the last candidate note into
 * text settles the passes; the reading stays as before.
 */
final class UnclosedNoteRunTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function runs(): array
    {
        return [
            'unclosed run' => ['^[^[^[x', '<p>^[^[^[x</p>'],
            'emphasis across unclosed notes' => ['^[*a^[b*', '<p>^[<strong>a^[b</strong></p>'],
            'unclosed image in an unclosed note' => ['^[![a %%b', '<p>^[![a</p>'],
            'run in a list item' => ['- ^[^[x', "<ul>\n  <li>^[^[x</li>\n</ul>"],
            'run past the depth cap' => [str_repeat('^[', 200) . '_x_', '<p>' . str_repeat('^[', 200) . '_x_</p>'],
        ];
    }

    #[DataProvider('runs')]
    public function testRunStaysText(string $input, string $html): void
    {
        $this->assertSame($html, Carve::toHtml($input));
    }

    public function testLaterBracketStillClosesANote(): void
    {
        $html = Carve::toHtml('^[^[a]');
        $this->assertStringStartsWith('<p>^[<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>', $html);
    }
}
