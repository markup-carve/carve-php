<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-087: the caption of a list table is the title of its div, so its notes are numbered before those of the cells
 * (EXT-178).
 */
final class ListTableCaptionNotes8787Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function sources(): array
    {
        return [
            'EXT-178' => ["::: list-table \"x^[n]\"\n- - pre x^[m] post\n:::\n", ['n', 'm']],
            'a shared definition' => ["::: list-table \"x[^k]\"\n- - a^[m] b[^k]\n:::\n\n[^k]: n\n", ['n', 'm']],
            'in a quote' => ["> ::: list-table \"x^[n]\"\n> - - a^[m]\n> :::\n", ['n', 'm']],
            'in a cell' => [
                ":::: list-table \"a^[1]\"\n- - ::: list-table \"b^[2]\"\n    - - c^[3]\n    :::\n  - d^[4]\n::::\n",
                ['1', '2', '3', '4'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $notes The note texts in number order.
     */
    #[DataProvider('sources')]
    public function testCaptionNotesComeFirst(string $source, array $notes): void
    {
        $options = new Options(extensions: [ListTable::bundle()]);
        $html = Carve::render($source, $options);
        self::assertStringContainsString('<caption>', $html);
        self::assertSame($notes, self::notes($html));
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $options)));
        self::assertSame($html, Carve::render($tree, $options));
    }

    public function testTheWholeOutput(): void
    {
        $html = Carve::render("::: list-table \"x^[n]\"\n- - pre x^[m] post\n:::\n", new Options(extensions: [ListTable::bundle()]));
        self::assertStringContainsString('<caption>x<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></caption>', $html);
        self::assertStringContainsString('<td>pre x<a id="fnref2" href="#fn2" role="doc-noteref"><sup>2</sup></a> post</td>', $html);
    }

    /**
     * @return list<string>
     */
    private static function notes(string $html): array
    {
        preg_match_all('~<li id="fn\d+">\s*<p>([^<]*)~', $html, $found);

        return $found[1];
    }
}
