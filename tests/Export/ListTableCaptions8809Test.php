<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The captions in the cells of a list table, in the Markdown export (markup-carve/carve#8809).
 */
final class ListTableCaptions8809Test extends TestCase
{
    /**
     * @return array<string, array{string, string, int}>
     */
    public static function rows(): array
    {
        return [
            'a quote and an image' => [
                "- - > q\n    ^ Source: Kant\n  - ![i](x.png)\n    ^ Figure one\n",
                "| q Source: Kant | ![i](x.png) Figure one |\n",
                2,
            ],
            'a code block between blocks' => [
                "- - a\n\n    ```\n    c\n    ```\n    ^ Cap *b*\n\n    d\n  - x\n",
                "| a c Cap **b** d | x |\n",
                1,
            ],
            'a block in a nested list' => [
                "- - - > q\n      ^ deep\n  - x\n",
                "| q deep | x |\n",
                1,
            ],
            'a cell that keeps its blocks' => [
                "- - ```\n    c\n    ```\n    ^ Listing #: L\n\n    |= a |\n    | b |\n  - x\n",
                "| c Listing 1: L \\| a \\| \\| --- \\| \\| b \\| | x |\n",
                1,
            ],
            'a nested list table' => [
                "- - a\n  - ::: list-table \"Do *not* renew\"\n    - - Phone\n      - Email\n    :::\n",
                "| a | Phone Email Do **not** renew |\n",
                1,
            ],
            'numbers' => [
                "- - ```\n    c\n    ```\n    ^ Listing #: L\n  - ```\n    d\n    ```\n    ^ Listing #: M\n",
                "| c Listing 1: L | d Listing 2: M |\n",
                2,
            ],
        ];
    }

    #[DataProvider('rows')]
    public function testTheCaptionFollowsItsBlock(string $rows, string $expected, int $losses): void
    {
        foreach ([[ListTable::bundle()], []] as $extensions) {
            $tree = Carve::parse("::: list-table\n" . $rows . ":::\n", new Options(extensions: $extensions));
            $result = (new MarkdownExporter())->export($tree);

            self::assertSame("|  |  |\n| --- | --- |\n" . $expected, $result->output);
            self::assertSame(
                array_fill(0, $losses, 'markdown-caption-flattened'),
                $result->codes(),
            );
        }
    }

    public function testADivKeepsItsTitleAndLabel(): void
    {
        $source = "::: list-table\n- - Team\n  - ::: offer \"Do not renew\" [Later]\n    Contact support.\n    :::\n:::\n";
        foreach ([[ListTable::bundle()], []] as $extensions) {
            $result = (new MarkdownExporter())->export(Carve::parse($source, new Options(extensions: $extensions)));

            self::assertSame("|  |  |\n| --- | --- |\n| Team | **Do not renew** **Later** Contact support. |\n", $result->output);
            self::assertSame(['markdown-container-flattened'], $result->codes());
        }
    }

    public function testTheAlignmentsAreReadWholeOrNotAtAll(): void
    {
        $none = '| --- | --- |';
        $rules = ['right, left' => '| ---: | :--- |', 'right,x' => $none, 'Right,left' => $none, 'right,' => $none];
        foreach ($rules as $aligns => $rule) {
            $source = '{aligns="' . $aligns . "\"}\n::: list-table\n- - a\n  - b\n:::\n";
            foreach ([[ListTable::bundle()], []] as $extensions) {
                $tree = Carve::parse($source, new Options(extensions: $extensions));
                self::assertSame("|  |  |\n" . $rule . "\n| a | b |\n", Carve::writeTo('markdown', $tree));
            }
        }
    }
}
