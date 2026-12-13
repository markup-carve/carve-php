<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Djot fences close with their quote when the next line lacks that quote's marker.
 */
final class DjotQuoteFence7142Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'code fence after list' => [
                "> > 1. a\n> > ~~~\n> x\n",
                "> > . a\n> >\n> > ```\n> > ```\n>\n> x\n",
            ],
            'div after list' => [
                "    > - a\n   >\t:::\nx\n",
                "> - a\n>\n> :::\n>\n> :::\n\nx\n",
            ],
            'bare outer quote after nested list fence' => [
                "      > * 10. > ```\n\t> >\n",
                "> - {start=10}\n>   . > ```\n>     > ```\n>\n> >\n",
            ],
            'unclosed quoted fence spaces sibling list items' => [
                "1) - # h\n   > ~~~\n\n1) x\n",
                "1) - = h\n\n   > ```\n   > ```\n\n2) x\n",
            ],
            'underindented list after definition stays with enclosing item' => [
                "1. : x\n : x\n\n  - x\n",
                ". :: x\n  : %%\n  :: x\n  : %%\n\n  - x\n",
            ],
            'ordinary fenced quote keeps next item tight' => [
                "1) - a\n    > ```\n\n1) x\n",
                "1) - a\n     >\n2) x\n",
            ],
            'raw fenced quote keeps next item tight' => [
                "1) - a\n    > ```=html\n\n1) x\n",
                "1) - a\n     > `=html`\n2) x\n",
            ],
            'list marker in an open quoted paragraph remains text' => [
                "> a\n> - b\n> ~~~\nx\n",
                "> a\n> - b\n> ~~~\n> x\n",
            ],
            'description owns its indented sublist' => [
                "- : x\n  : y\n\n   * x\n",
                "- :: x\n  : %%\n  :: y\n  : - x\n",
            ],
            'indented quoted fence line is code' => [
                "> - > ```\n  > >\n",
                "> - > ```\n>   >\n>   > ```\n",
            ],
            'nested fence does not loosen its outer list' => [
                "- - # h\n   > ```\n\n- x\n",
                "- - = h\n\n    > ```\n    > ```\n- x\n",
            ],
            'moved list keeps its authored spacing' => [
                "1. : x\n : y\n\n  - a\n\n  - b\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - a\n\n  - b\n",
            ],
            'list at the enclosing item content column stays a sibling' => [
                "- : x\n : y\n\n  - x\n\n",
                "- :: x\n  : %%\n  :: y\n  : %%\n\n  - x\n",
            ],
            'definition after a moved list stays after the list' => [
                "* : x\n : y\n\n  1. x\n\n : z\n",
                "- :: x\n  : %%\n  :: y\n  : %%\n\n  . x\n\n  :: z\n  : %%\n",
            ],
            'definition nested after a moved list follows it' => [
                "1. : x\n : y\n\n  - x\n   - z\n\n  : z\n    - q\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - x\n    \\- z\n\n  :: z\n     \\- q\n  : %%\n",
            ],
            'list returns from description to enclosing item' => [
                "1) : x\n  : y\n\n    - x\n\n   - z\n\n",
                "1) :: x\n   : %%\n   :: y\n   : - x\n\n   - z\n",
            ],
            'outdented list item returns without an intervening blank' => [
                "1. : x\n : y\n\n    - x\n   - z\n\n",
                ". :: x\n  : %%\n  :: y\n  : - x\n\n  - z\n",
            ],
            'continuation text remains with the definition-owned item' => [
                "1. : x\n : y\n\n    - a\n      text\n   - b\n",
                ". :: x\n  : %%\n  :: y\n  : - a\n      text\n\n  - b\n",
            ],
            'blank after unmatched code marker restores list ownership' => [
                "1. : x\n : y\n  `unmatched\n\n    - a\n   - b\n",
                ". :: x\n  : %%\n  :: y\n     `unmatched`\n  : - a\n\n  - b\n",
            ],
            'different list types after a definition are both siblings' => [
                "1. : x\n : y\n\n  - a\n\n  1. b\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - a\n\n  . b\n",
            ],
            'different list type returns from a definition-owned list' => [
                "1. : x\n : y\n\n    - a\n   1. b\n",
                ". :: x\n  : %%\n  :: y\n  : - a\n\n  . b\n",
            ],
            'later ordered list does not loosen a tight bullet list' => [
                "1. : x\n : y\n\n  - a\n  - b\n\n  1. c\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - a\n  - b\n\n  . c\n",
            ],
            'nested-list blank does not loosen moved outer list' => [
                "1. : x\n : y\n\n  - a\n    - b\n\n    - c\n  - d\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - a\n    \\- b\n    - c\n  - d\n",
            ],
            'inline description list stays with its description' => [
                "1. : x\n : - a\n\n  - s\n",
                ". :: x\n  : %%\n  :: %%\n  : - a\n\n  - s\n",
            ],
            'split ordered list keeps its authored start' => [
                "1. : x\n : y\n\n    5. a\n   10. b\n",
                ". :: x\n  : %%\n  :: y\n  : {start=5}\n    . a\n\n  {start=10}\n  . b\n",
            ],
            'alphabetic outer marker restores sibling list' => [
                "a. : x\n : y\n\n  - s\n",
                "a. :: x\n   : %%\n   :: y\n   : %%\n\n   - s\n",
            ],
            'info-bearing tilde fence hides its list markers' => [
                "1. : x\n : y\n\n    - a\n    ~~~php\n    - fake\n    ~~~\n   - b\n",
                ". :: x\n  : %%\n  :: y\n  : - a\n\n    ```php\n    - fake\n    ```\n\n  - b\n",
            ],
            'different bullet markers keep the preceding list tight' => [
                "1. : x\n : y\n\n  - a\n  - b\n\n  * c\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - a\n  - b\n\n\n\n  - c\n",
            ],
            'continuation paragraph loosens its moved list' => [
                "1. : x\n : y\n\n  - a\n\n    paragraph\n  - b\n",
                ". :: x\n  : %%\n  :: y\n  : %%\n\n  - a\n\n    paragraph\n\n  - b\n",
            ],
            'div content does not add a definition list item' => [
                "1. : x\n : y\n\n    :::\n    - fake\n    :::\n\n    - a\n   - b\n",
                ". :: x\n  : %%\n  :: y\n  : :::\n    - fake\n    :::\n\n    - a\n\n  - b\n",
            ],
            'alphabetic inline list stays in its definition' => [
                "1. : a. a\n\n  - s\n",
                ". :: %%\n  : a. a\n\n  - s\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testFenceEndsWithQuote(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testCodeSpanMarkerDoesNotCountAsSiblingListItem(): void
    {
        $input = "1. : x\n : y\n   ```\n   - fake\n   ```\n\n  - a\n  - b\n";
        $actual = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertStringContainsString("\n  - a\n  - b\n", $actual);
    }

    public function testTildeFenceMarkerDoesNotSplitSiblingList(): void
    {
        $input = "1. : x\n : y\n   ~~~\n   - fake\n   ~~~\n\n  - a\n  - b\n";
        $actual = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertStringContainsString("\n  - a\n  - b\n", $actual);
    }

    public function testOutdentedCodeLineDoesNotMoveFollowingDefinitionList(): void
    {
        $input = "1. : x\n : y\n\n    ~~~\n\n  - fake\n    ~~~\n\n    - a\n";
        $actual = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertStringContainsString("\n    - a\n", $actual);
        self::assertStringNotContainsString("\n  - a\n", $actual);
    }

    public function testFenceAtEnclosingItemColumnFollowsDefinition(): void
    {
        $input = "1. : x\n : y\n   ~~~\n   - fake\n   ~~~\n\n  - a\n  - b\n";
        $expected = ". :: x\n  : %%\n  :: y\n  : %%\n\n  ```\n  - fake\n  ```\n\n  - a\n  - b\n";

        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testDefinitionMarkerFenceKeepsFollowingListOutsideCode(): void
    {
        $input = "1. : x\n : ~~~\n   code\n   ~~~\n\n  - next\n";
        $actual = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertSame(2, substr_count($actual, '```'));
    }

    public function testBareDefinitionMarkerOwnsFollowingFence(): void
    {
        $input = "1. : x\n :\n   ~~~\n   code\n   ~~~\n\n  - next\n";
        $actual = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertStringContainsString("\n  - next\n", $actual);
        self::assertStringContainsString("  : ```\n", $actual);
    }
}
