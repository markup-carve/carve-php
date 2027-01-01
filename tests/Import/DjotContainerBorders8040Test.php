<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lines whose reading depends on their source column or on the end of a container, read as in djot.js 0.3.2.
 */
final class DjotContainerBorders8040Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedGroups(): iterable
    {
        yield 'a term in an item' => ["- : {.a\n     - word\n\n- next\n", "- :: {.a\n     \\- word\n  : %%\n- next\n"];
        yield 'a term in the last item' => ["- : {.a\n     - word\n\n", "- :: {.a\n     \\- word\n  : %%\n"];
        yield 'a term in a task item' => [
            "- [ ] : {.a\n         - word\n\n- [ ] next\n",
            "- [ ] :: {.a\n         \\- word\n      : %%\n- [ ] next\n",
        ];

        yield 'an item' => ["- {.a\n   - word\n\nnext\n", "- \\{.a\n  \\- word\n\nnext\n"];
        yield 'a description' => ["- : a\n\n    {.a\n      - word\n\n- next\n", "- :: a\n  : \\{.a\n    \\- word\n- next\n"];
    }

    /**
     * A blank line in the container refuses an attribute group that failed on the line above it.
     */
    #[DataProvider('refusedGroups')]
    public function testRefusedGroupAboveBlankLineIsText(string $input, string $expected): void
    {
        $result = self::import($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function groupsAboveIndentedBlankLines(): iterable
    {
        yield 'at the end of the document' => ["- {.a\n   - word\n   \n", "- %%\n"];
        yield 'above more such lines and a text' => ["- {.a\n   - word\n     \nnext\n", "- %%\n\nnext\n"];
        yield 'in a quote' => ["> - {.a\n>    - word\n>     \n> x\n", "> - %%\n>\n> x\n"];
        yield 'above two such lines of a quote' => ["> {.a\n>  - word\n>    \n>    \nx\n", ">\n\nx\n"];
        yield 'above an item' => ["- {.a\n   - word\n   \n- b\n", "- %%\n- b\n"];
    }

    /**
     * A blank line right of the brace does not refuse the group; djot.js reads it with the group.
     */
    #[DataProvider('groupsAboveIndentedBlankLines')]
    public function testFailedGroupAboveIndentedBlankLineIsReported(string $input, string $expected): void
    {
        $result = self::import($input);

        self::assertSame($expected, $result->source);
        $codes = array_map(static fn (Diagnostic $loss): string => $loss->code->value, $result->diagnostics);
        self::assertSame(['import-attribute-dropped'], $codes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedGroupsAboveIndentedBlankLines(): iterable
    {
        yield 'in the column of the brace' => ["- {.a\n   - word\n  \n", "- \\{.a\n  \\- word\n"];
        yield 'above another blank line' => ["- {.a\n   - word\n   \n\n- b\n", "- \\{.a\n  \\- word\n\n- b\n"];
        yield 'an open group' => ["- {\n     \n    \n- b\n", "- {\n- b\n"];
    }

    #[DataProvider('refusedGroupsAboveIndentedBlankLines')]
    public function testRefusedGroupAboveIndentedBlankLineIsText(string $input, string $expected): void
    {
        $result = self::import($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    /**
     * djot.js closes the group as a complete one where the container ends right below it.
     */
    public function testRefusedGroupAtTheEndOfAQuoteIsReported(): void
    {
        $result = self::import("> : {.a\n>      - word\n\nx\n");

        self::assertSame("> :: %%\n> : %%\n\nx\n", $result->source);
        self::assertSame('import-attribute-dropped', $result->diagnostics[0]->code->value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function markerDefinitions(): iterable
    {
        yield 'a reference' => ["> :\n  > [x]: u\n\n[see][x]\n", "> :: %%\n> : %%\n\n[see](u)\n"];
        yield 'a reference in an item' => ["- > :\n    > [x]: u\n\n[see][x]\n", "- > :: %%\n  > : %%\n\n[see](u)\n"];
        yield 'a reference below a later marker' => [
            "> : a\n> :\n  > [x]: u\n\n[see][x]\n",
            "> :: a\n> : %%\n> :: %%\n> : %%\n\n[see](u)\n",
        ];

        yield 'a reference above a term' => ["> :\n  > [x]: u\n  > b\n\n[see][x]\n", "> :: b\n> : %%\n\n[see](u)\n"];
        yield 'a note' => ["> :\n  > [^n]: u\n\nsee[^n]\n", "> :: %%\n> : %%\n\n[^n]: u\n\nsee[^n]\n"];
    }

    /**
     * The white space in front of a quote marker indents the line below a bare definition marker.
     */
    #[DataProvider('markerDefinitions')]
    public function testDefinitionBelowBareMarker(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input)->source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function siblingFences(): iterable
    {
        yield 'right of the marker' => ["- [ ] : first\n  :\n    ~~~\n    code\n    ~~~\n"];
        yield 'one column left of the first marker' => ["- [ ] : first\n :\n     ~~~\n    code\n    ~~~\n"];
        yield 'in the column of the first marker' => ["- [ ] : first\n :\n      ~~~\n    code\n    ~~~\n"];
    }

    #[DataProvider('siblingFences')]
    public function testFenceBelowBareMarkerInTaskItemIsASibling(string $input): void
    {
        self::assertSame(
            "- [ ] :: first\n      : %%\n      :: %%\n      : %%\n\n  ```\n  code\n  ```\n",
            self::import($input)->source,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tabsInTerms(): iterable
    {
        yield 'a later term' => [": a\n: b `c\n  -\td`\n", ":: a\n: %%\n:: b `c\n   -\td`\n: %%\n"];
        yield 'blanks behind the closing backtick' => [": a `c\n  -\td`  \n", ":: a `c\n   -\td`\n: %%\n"];
        yield 'a term in an item' => ["- : a\n  : b `c\n    -\td` \n", "- :: a\n  : %%\n  :: b `c\n     -\td`\n  : %%\n"];
        yield 'a term below a bare marker' => [": a\n:\n  b `c\n  -\td`\n", ":: a\n: %%\n:: b `c\n   -\td`\n: %%\n"];
        yield 'a tab at the end of the term' => [": a `c\n  -\t\n", ":: a `c\n   -\t`\n: %%\n"];
        yield 'a tab at the end of the line' => [": a `c\n  -\t\n  d`\n", ":: a `c\n   -\t d`\n: %%\n"];
    }

    #[DataProvider('tabsInTerms')]
    public function testTabInCodeSpanOfTerm(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input)->source);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function looseTaskLists(): iterable
    {
        yield 'behind a tab' => ["- [ ] a\n\n- [ ] \t- x\n", "- [ ] a\n\n- [ ] - x\n"];
        yield 'behind a space' => ["- [ ] a\n\n- [ ] - x\n", "- [ ] a\n\n- [ ] - x\n"];
        yield 'below the box' => ["- [ ] a\n\n- [ ]\n  - x\n", "- [ ] a\n\n- [ ] - x\n"];
        yield 'below the box and a blank line' => ["- [ ] a\n\n- [ ]\n\n  - x\n", "- [ ] a\n\n- [ ] - x\n"];
        yield 'a blank line that ends an open group' => ["- [ ]\n  {\n\n- [ ] - x\n", "- [ ] {\n- [ ] - x\n"];
        yield 'a blank line below a group that failed before it' => ["1. {.a\n    b\n\n1. c\n", ". \\{.a\n  b\n\n. c\n"];
        yield 'a blank line below a group that ended before it' => ["- {\n   } tail\n\n- b\n", "- {\n  } tail\n\n- b\n"];
        yield 'a blank line below a class that ended before it' => ["* {.a\n   .b} c\n    \n* d\n", "- \\{.a\n  .b} c\n\n- d\n"];
        yield 'a list below more than one line of text' => ["- b\n\n- x\n  y\n\n  - z\n", "- b\n\n- x\n  y\n\n  - z\n"];
        yield 'the same below an empty item' => ["-\n\n- x\n  y\n\n  - z\n", "- %%\n\n- x\n  y\n\n  - z\n"];
        yield 'the same in a tight list' => ["- b\n- x\n  y\n\n  - z\n", "- b\n- x\n  y\n  - z\n"];
        yield 'a plain list stays tight' => ["- a\n\n- - x\n", "- a\n- - x\n"];
        yield 'a list above the blank line takes it' => ["- [ ] - x\n\n- [ ] a\n", "- [ ] - x\n- [ ] a\n"];
    }

    /**
     * A task box is content, so a list behind it leaves the blank line above the item to the task list.
     */
    #[DataProvider('looseTaskLists')]
    public function testBlankLineAboveTaskItemWithList(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input)->source);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function groupsBelowQuotedItems(): iterable
    {
        yield 'a comment below an open group' => ["> - x\n > {\n{%\n", "> - x\n>   {\n\n{%\n"];
        yield 'a comment below an open code span' => ["> - x\n>  ``` y\n{% d\n", "> - x\n>   ` y`\n\n{% d\n"];
        yield 'a group that fails on its line' => ["> - x\n>  ``` y\n{d e\n", "> - x\n>   ` y\n>   {d e`\n"];
    }

    /**
     * A line that leaves an attribute group open ends the quote of the item above it, as in djot.js.
     */
    #[DataProvider('groupsBelowQuotedItems')]
    public function testOpenGroupBelowQuotedItem(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input)->source);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedGroupsInTerms(): iterable
    {
        yield 'below a bare marker' => [":\n {\n }\n", ":: {\n   }\n: %%\n"];
        yield 'with attributes' => [":\n {.a\n .b}\n", ":: {.a\n   .b}\n: %%\n"];
        yield 'behind the marker' => [": a\n: {.a\n  }\n: c\n", ":: a\n: %%\n:: {.a\n   }\n: %%\n:: c\n: %%\n"];
        yield 'below a bare marker and above a line outside the item' => [":\n {\n }\nc\n", ":: {\n   }\n   c\n: %%\n"];
        yield 'above a line outside the item' => [": {.a\n  b\nc\n", ":: {.a\n   b\n   c\n: %%\n"];
        yield 'in a quote' => ["> :\n>  {\n>  x\n", "> :: {\n>    >  x\n> : %%\n"];
    }

    /**
     * A later line that is not right of the brace refuses the group, so both lines are text of the term.
     */
    #[DataProvider('refusedGroupsInTerms')]
    public function testRefusedGroupIsTextOfTheTerm(string $input, string $expected): void
    {
        $result = self::import($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function openFencesInNestedItems(): iterable
    {
        yield 'below a heading' => ["- # h\n  - ~~~\n    a\n\n", "- = h\n\n  - ```\n    a\n\n    ```\n"];
        yield 'behind a marker' => ["- - ~~~\n    a\n\n\n", "- - ```\n    a\n\n\n    ```\n"];
        yield 'above an item' => ["- # h\n  - ~~~\n    a\n\n- b\n", "- = h\n\n  - ```\n    a\n\n    ```\n- b\n"];
        yield 'in a quote' => ["> - # h\n>   - ~~~\n>     a\n>\n", "> - = h\n>\n>   - ```\n>     a\n>\n>     ```\n"];
    }

    /**
     * An open fence keeps every blank line down to the end of its container.
     */
    #[DataProvider('openFencesInNestedItems')]
    public function testOpenFenceInNestedItemKeepsBlankLines(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input)->source);
    }

    private static function import(string $input): ImportResult
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
    }
}
