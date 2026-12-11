<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7355: only the unattributed rule next to the note list is the renderer's separator.
 */
final class EndnotesBreakBeforeHeading7355Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sections(): array
    {
        $list = '<ol><li id="fn1"><p>Note</p></li></ol>';

        return [
            'break separated from the list by a heading' => [
                "<hr><h2>Notes</h2>{$list}",
                "Ref[^1]\n\n***\n\n[^1]: Note\n",
            ],
            'break after content and before the discarded heading' => [
                "<p>Intro</p><hr>\n<h3>Notes</h3>\n{$list}",
                "Ref[^1]\n\nIntro\n\n***\n\n[^1]: Note\n",
            ],
            'only the break next to the list is dropped' => [
                "<hr><h2>Notes</h2><hr>{$list}",
                "Ref[^1]\n\n***\n\n[^1]: Note\n",
            ],
            'generated break next to the list' => [
                "<h2>Notes</h2><hr>{$list}",
                "Ref[^1]\n\n[^1]: Note\n",
            ],
            'attributed break next to the list' => [
                "<h2>Notes</h2><hr class=\"rule\">{$list}",
                "Ref[^1]\n\n{.rule}\n***\n\n[^1]: Note\n",
            ],
        ];
    }

    #[DataProvider('sections')]
    public function testSeparatorPosition(string $section, string $expected): void
    {
        $html = '<p>Ref<a role="doc-noteref" href="#fn1">1</a></p>'
            . "<section role=\"doc-endnotes\">{$section}</section>";
        $result = Carve::importDocument($html);
        self::assertSame($expected, $result->source);
        self::assertSame([], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }
}
