# Cloud report: Djot import on library version 0.1.39

Branch `cloud/b8-php-djot`, base `origin/cloud/base-php` (1b65bbdbf). Reference: djot.js 0.3.2 from npm.
Library: `php-collective/djot` 0.1.39 on the branch, 0.1.37 on the base.

## What changed

1. Two cherry-picks with their author: "support version 0.1.39 of the Djot library" and "read marker blocks, quotes and lazy lines as djot.js does".
2. "mark a definition line with a suffix that no line ends with": the block mark is now a run of white space that is chosen per document, longer than any that ends a line. Review point 3.
3. "keep quote markers that are code": each code line is read from the untagged source at the column of the fence, marker-only lines included. Review point 1.
4. "count the white space before a quote marker for a definition". Review point 2.
5. "name both parameters of the mark": docblock only.
6. "keep what was right before the library update": the regressions that the generated comparison found: definitions in nested items, tabs between container markers, attribute groups that close or are refused inside an item, tables below a lazy line, thematic breaks of mixed markers. It also removes a false "attribute dropped" report.

## Changelog lines

- Djot import: a line that ends with mixed spaces and tabs no longer ends its list item.
- Djot import: a quote marker inside quoted fenced code stays code.
- Djot import: an indented quote marker keeps its definition inside the description above it.
- Djot import: definitions, tables, attribute groups and tabs between markers in nested containers are read as djot.js reads them.

## Repro

Run in the repository root:

```sh
php -r 'require "vendor/autoload.php"; require "tests/Support/Opts.php";
foreach (["> ~~~\n  > {.d}\n> ~~~\n", "> ~~~\n  > \n> ~~~\n", "> : a\n>\n  > : b\n", "- a\t \t \t \nb\n"] as $s) {
    echo json_encode(MarkupCarve\Carve\Carve::importDocument($s, ...MarkupCarve\Carve\Test\Support\Opts::import(["from" => "djot"]))->source), "\n";
}'
```

Base:

```
"> ```\n> > {.d}\n> ```\n"
"> ```\n> > \n> ```\n"
"> :: a\n> : :: b\n>   : %%\n"
"- a\n  b\n"
```

Cherry-picks alone (all four wrong):

```
"> ```\n>   {.d}\n> ```\n"
"> ```\n>\n> ```\n"
"> :: a\n> : %%\n> :: b\n> : %%\n"
"- a\n\nb\n"
```

This branch (all four agree with djot.js):

```
"> ```\n> > {.d}\n> ```\n"
"> ```\n> > \n> ```\n"
"> :: a\n> : :: b\n>   : %%\n"
"- a\n  b\n"
```

## Generated comparison

The sources have 2 to 6 lines, built from quote, list, task, definition and note markers, tables, fences, attribute groups, references, lazy lines, tabs and trailing white space. The rendered HTML of the import is compared with the HTML of djot.js after normalization. White space in text, the grouping of `p` in tight items and heading ids are not compared.

Last run, on the final code (seed 11): 24,000 sources.

| | count |
| --- | --- |
| right on the base | 21,709 |
| right now | 22,791 |
| wrong before, right now | 1,082 |
| right before, wrong now | 0 |
| wrong before and now | 1,209 |

Nine earlier runs (seeds 2 to 10, 20,000 to 24,000 sources each) found the regressions fixed in commit 6. The generator is not part of the branch.

### Right before, wrong now, and left

These came from the earlier runs. None is fixed.

- `> []:\n > a |\n{\n`: djot.js ends the quote at the open `{` line; the import keeps it as a lazy line. The existing test `DjotLazyRefusedAttribute6503Test` ("unclosed group stays in lazy quote") demands that, and the base also does so for `> foo\n{.a\n`.
- `-\n  :\n : ]\n  *\nx\n`: the last line stays in the outer item, as a paragraph; djot.js puts it behind the list. The cause is a private scanner of the library that does not know the column of a list inside a definition. **This is a real regression.** It needs a change in the library.
- `#\n[]:+ \n` and `# h\n[x]:u \n`: a definition with a trailing blank is text in djot.js. The import reads it as a definition on purpose (`DjotDefinitionSpaces7495Test`). The base does the same outside a heading, and below one when a space follows the colon.
- `[^n]: a\n{\n :\n`: the import writes the paragraph `{ :`, djot.js outputs nothing. The base put these lines into the unused note, so the output was right by accident. With a reference to the note the base is wrong and this branch is right.

### Wrong before and now (not worked on)

About 5% of the generated sources. Causes seen in a sample of 30:

- An attribute group that ends an item or a note: djot.js gives it to the next block (`[^n]: {.c}\na\n`), the import drops it with a diagnostic.
- An attribute group at the start of an ordered or bullet item with text below (`1. {.d}\n   x\n`): djot.js shows no class.
- An open group that reaches the end of the document (`{.c\n  b\n`, `- a\n{\n b\n`): djot.js outputs nothing, the import keeps the text.
- The same class in two groups: `class="c c"` in djot.js, `class="c"` here.
- A definition with trailing blanks or with an indented line below it (`{.c}\n  [x]: v\n   a  \n`).

## Tests

- `phpunit tests/Import/DjotMarkerBlocks8040Test.php`: 56 tests, 58 assertions, all pass. 28 of them fail on the cherry-picks alone; the others guard cases that were right already.
- `phpunit --filter Djot tests/Import`: 1,371 tests, 5,542 assertions, 8 failures, the same 8 as on the base.
- `phpunit tests/Import`: 4,632 tests, 53,068 assertions, 20 failures, 788 skipped. Base: 4,568 tests, 53,002 assertions, the same 20 failures, 788 skipped.
- `tests/Cli` (1,518 tests), `tests/Lint` (11,995), `tests/PublicApi` (431) and `tests/Support` (5) pass.
- The five test files of `tests/Writer` that name Djot and `tests/Inline/ApostropheKind7152Test.php` pass (36 tests).

Failing on the untouched base too:

- `DjotAttributeKeys6557Test::testKey`: link; block, first key; block, later key; classes of two groups; block over two lines; word; image and reference; table row
- `GfmControlUrl7212Test`: testRuledPointyAutolink, testControlSchemesTailsAndContexts, testAdjacentAndNestedForms, testLinkLabelTailAndHostRules, testTableColumnShiftAndSiblingBlocks
- `GfmImportBatch6PortTest`: testATrailingFormFeedIsKept, testATrailingFormFeedIsKeptAfterEveryInline, testATaskBoxBeforeOnlyAFormFeedStaysATask
- `SharedImportCauses7831Test::testSource`: a control character in a destination; a control character behind a destination; an expansion with a trailing form feed; a shortcut before a control character

## Checks

- phpcs on the changed files: clean.
- phpstan: no error in a Djot file. 44 errors elsewhere (`HtmlParser.php` 37, `HtmlImageTableTokens.php` 4, `WideTags.php`, `DeclaredExtensions.php`, `Width.php`), in files this branch does not change. Most are `Dom\*` classes that PHP 8.3 does not have. No complete phpstan run of the base was made for comparison.
- `check-complexity.php`: 0 functions over 15. `check-internal-types.php`: ok.
- `check-type-ratchet.php` **fails**: `files_over_800_lines` is 9, the baseline has 8. The untouched base fails with the same 9. All other counts equal the baseline, which the first cherry-pick lowered.

## Time

Djot parser alone, about 128 KB, the best of three, in ms (prose: from three repeats):

| input | base | cherry-picks | now |
| --- | --- | --- | --- |
| prose | 18 | 22 | 22 |
| quotes | 144 | 89 | 106 |
| defs | 804 | 290 | 468 |
| one def list | 499 | 260 | 280 |
| ws lists | 498 | 27 | 341 |
| marked | 445 | 268 | 288 |
| fence | 20 | 7 | 9 |
| tabs | 657 | 525 | 517 |
| item defs | 859 | 125 | 428 |

Prose without markers is the one exception: the parser takes about 4 ms more than the base in every repeat. The cherry-picks bring that cost, not the fixes. In the whole import of 128 KB of prose it does not show: 470 and 484 ms on the base, 480 and 477 ms on this branch.

Against the cherry-picks alone, the fixes make definition and list inputs slower. The 27 ms for "ws lists" was fast only because the lists were cut off.

## What did not match the task

- The task says that issue texts are included below. The message had none, so only the three review points and the comparison were done.
- The type ratchet cannot be green on this base (see above).

## Not run

- The whole suite in one run, and the rest of `tests/Writer`: stopped unfinished after several minutes, no failure list exists.
- No CI and no codex review, as told.

## Still open

- The regression `-\n  :\n : ]\n  *\nx\n` (needs the library).
- The other differences listed above.

DONE
