<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7003, C2-I-089: `^[` openers that never close are text, so a later `^[` opens a note that closes, as in
 * carve-js and carve-rs.
 */
final class SwallowedNoteSettleTest extends TestCase
{
    /**
     * @var string
     */
    private const REF = '<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>';

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function notes(): array
    {
        return [
            'note behind unclosed openers' => ['^[^[[^[[]]^[]', '^[^[[^[[]]' . self::REF, ''],
            'note holding a demoted caret pair' => ['^[[^[][a^[^[]]', '^[[^[][a' . self::REF, '^[]'],
            'note before a code span closer' => ['^[[^`]^[^[]]`', '^[[^`]' . self::REF . '`', '^[]'],
            'notes over two lines' => ["^[![^[[]][\n^[^[]]", '^[![' . self::REF . "[\n" . str_replace('1', '2', self::REF), '[]'],
            'note behind a closed note (carve-rs#5704)' => ['^[^[^[][[]][^[]]', '^[' . self::REF . '[^[]]', '^[][[]'],
        ];
    }

    #[DataProvider('notes')]
    public function testLaterNoteForms(string $input, string $paragraph, string $note): void
    {
        $html = Carve::toHtml($input);
        $this->assertStringStartsWith('<p>' . $paragraph . "</p>\n", $html);
        $this->assertStringContainsString("<li id=\"fn1\">\n      <p>" . $note . '<a href="#fnref1"', $html);
    }

    public function testUnclosedRunKeepsItsDepth(): void
    {
        $html = Carve::toHtml(str_repeat('^[*', 101) . 'x*');
        $this->assertSame(50, substr_count($html, '<strong>'));
    }
}
