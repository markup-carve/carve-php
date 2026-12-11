<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7327: ordinary content in an HTML endnotes section stays at the section's place.
 */
final class EndnotesSectionContent7327Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sections(): array
    {
        $list = '<ol><li id="fn1"><p>Note</p></li></ol>';

        return [
            'paragraph before separator and list' => [
                "<p>Visible</p><hr>{$list}",
                "Ref[^1]\n\nVisible\n\n[^1]: Note\n",
            ],
            'blocks on both sides of the list' => [
                "<p>Before</p><hr>{$list}<p>After</p>",
                "Ref[^1]\n\nBefore\n\nAfter\n\n[^1]: Note\n",
            ],
            'renderer heading dropped, paragraph kept' => [
                "<h2>Notes</h2><p>Visible</p><hr>{$list}",
                "Ref[^1]\n\nVisible\n\n[^1]: Note\n",
            ],
            'content ahead of a titled placement' => [
                "<p class=\"admonition-title\">Notes</p><p>Visible</p><hr>{$list}",
                "Ref[^1]\n\nVisible\n\n::: footnotes \"Notes\"\n\n:::\n\n[^1]: Note\n",
            ],
        ];
    }

    #[DataProvider('sections')]
    public function testVisibleContentIsKept(string $section, string $expected): void
    {
        $html = '<p>Ref<a role="doc-noteref" href="#fn1">1</a></p>'
            . "<section role=\"doc-endnotes\">{$section}</section>";
        $result = Carve::importDocument($html);
        self::assertSame($expected, $result->source);
        self::assertSame([], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }
}
