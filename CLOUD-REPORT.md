# Report: generated cases shared by the engines, part 1

Branch `cloud/b13-php-shared1`, base `origin/main` at dc15492. "Comment N" is the number in the text of carve 8736 as the task gives it. Everything below was run in this container (PHP 8.3.6).

## What changed

| Comment | Fix | Commit |
|---|---|---|
| 8, 14, part of 13 | A `roundtrip` diff keeps the snippet carriers and writes each definition template once, at the place of its run | 72b41a9 |
| 13 (1 to 3), 15 | The note section stands at the `footnotes` directive, and its comparison leaves out the annotations | e9e1d22 |
| 63 (1) | An item that starts with a comment gets the layout of `render` | 5e7f3e8 |
| 51 (fence) | The fence of a nested code block counts a tab from its column | ca5ad51 |
| 38 | A delimiter row takes its backslash only below a line | a2170ca |
| 35 | Empty lines at the start of raw HTML are dropped | 3f8451f |
| 66 | A dropped attribute is placed at the attribute in an included file too | db288bd, test d42ce15 |
| 70 | `**HTML**` around an abbreviation is found by lint | ac2f6a0 |
| 80 | Lint of a section finds a definition or id that repeats one outside the section | c14485e |
| 77 | Raw tags alone in a tight item stay inline raw HTML | b0caf2e |
| 51 (row span) | Below a cut row span stands an empty cell, not a `^` that reads as text | 03fd4b4 |
| 50 | A reference does not resolve to a heading in the children of an extension without a fallback | 4882c2a |
| 72 (second part) | A pair that holds only an empty ruby is left out; both are reported, `- %%` in an item | 77bb0db |
| 20 | A blank before a ruby that starts with a line break is no loss | 5ad2bee |

3c0372a and 2fad8c8 only wrap long lines. 35a2600 shares the search for the `footnotes` directive and keeps the type ratchet at its baseline.

One existing expectation changed: three offsets in `tests/Html/LossIncludeChain7871Test.php` (5 to 9, 14 to 18, 3 to 4). They pinned the start of the element in an included file. C2-W-138 puts the range at the attribute, and comment 66 names that result.

### Changelog lines

- Fixed: a diff with `roundtrip` keeps `data-carve-snippet` on the snippet uses of changed blocks and writes each abbreviation and snippet template once.
- Fixed: a diff places the footnote section at the `footnotes` directive and no longer marks it when only its annotations or labels changed.
- Fixed: a diff writes the text of an item or description that starts with a comment in the layout of `render`.
- Fixed: the Markdown export picks a longer fence when a tab in a nested code block would leave a closing fence.
- Fixed: the Markdown export no longer escapes a delimiter row that stands below no line.
- Fixed: the Markdown export drops the empty lines at the start of raw HTML.
- Fixed: `carrier-attribute-dropped` names the attribute, not its element, in an included file.
- Fixed: lint reports `markdown-strong-double-star` around an abbreviation.
- Fixed: lint of an included section reports a link definition, snippet, footnote or id that repeats one outside the section.
- Fixed: the GFM and Markdown import keeps raw HTML tags that stand alone in a list item, such as `<button></button>`, as raw HTML instead of visible text.
- Fixed: the HTML import writes an empty cell, not `^`, below a row span that a shorter row cuts.
- Fixed: the Markdown, plain and terminal exports do not resolve a reference to a heading in the children of an extension without a fallback.
- Fixed: the writer leaves out a mark that holds only a ruby without pairs, and reports both.
- Fixed: the writer drops a blank before a ruby that starts with a line break without a report.

## Repro

```console
$ printf -- "- <button></button>\n" > a.md; bin/carve import --from gfm a.md
- `<button>`{=html}`</button>`{=html}
```

On the base:

````console
- ```=html
  <span>&lt;button&gt;</span>
  ```

  ```=html
  <span>&lt;/button&gt;</span>
  ```
````

## Tests

Run file by file with `-d pcov.enabled=0 -d memory_limit=3G`.

| Folder | Tests | Assertions | Failures |
|---|---|---|---|
| tests/Writer (554 files) | 9418 | 65695 | 0 |
| tests/Html, tests/Lint | 13472 | 68725 | 0 |
| tests/Import, tests/Export | 5351 | 125364 | 20 |
| tests/Conformance | 15273 | 21931 | 89 |
| tests/Extension, Render, Block, Inline | 4954 | 43079 | 0 |
| tests/PublicApi, Cli | 1949 | 36701 | 0 |
| all other folders but Performance, and the tests directly in tests/ | 7367 | 194092 | 0 |
| tests/Performance | 1 | 0 | 0 (skipped) |

- The 89 failures of `ImportFixturesTest` are the same on the base.
- The 20 import failures are in `DjotAttributeKeys6557Test` (8), `GfmControlUrl7212Test` (5), `GfmImportBatch6PortTest` (3) and `SharedImportCauses7831Test` (4). The base fails with the same number in each file. They are about control characters and attribute keys; the cause was not looked into, the installed library versions or the PHP version are likely.
- phpcs over the whole repository: clean.
- phpstan over the whole repository: 43 errors, the same 43 as on the base. `tests/Html/LossIncludeChain7871Test.php:147`, analyzed alone, has one more that the base has too.
- `check-complexity.php`: 0 functions over 15. `check-internal-types.php`, `generate-tables.php --check` and `check-ledger-refs.mjs --engine carve-php`, `check-type-ratchet.php`, `api-reference.php --check`: pass. `writer-gates.php`: no failures (last block: 2304 inputs, 0 refused, 0 losses).
- After the last code change (35a2600) these ran again without a failure of their own: Html, Export, Lint, PublicApi, Render, Extension, Include, Cli, Conformance and Writer. The other folders ran before it.

`roundtrip.php` did not end within 60 seconds and was stopped, so it has no result. Not run: `fuzz.php`, `linearity.php`, the consumer smoke test, and the codex review.

### Output of the spec repository

1322 `.crv` and `.md` files: HTML, render losses, formatted source, lint, Markdown and plain export, written source with its reports, a diff against the file before it in the run (1272 pairs, files below 20 KB), and GFM and Markdown import of the 1310 `.md` files. 13146 outputs compared by hash, **no difference**. The diffs ran without `roundtrip` and `sourceLines`.

### Time

Milliseconds, best of several runs in one process, with two processes at a time. The machine varies by about 50% between runs, so ranges of two or three runs are given.

| Input | Base | Branch |
|---|---|---|
| ordinary 128 KB, `renderDiff` | 1224 to 1990 | 1173 to 1853 |
| footnotes repeated, 16 KB, diff with `roundtrip` | 5450 to 7918 | 5167 to 7885 |
| comment items repeated, 16 KB, diff with `roundtrip` | 77 to 80 | 70 to 76 |
| abbreviations repeated, 16 KB, diff with `roundtrip` | 7344 to 9872 | 2152 to 2162 |
| ordinary 128 KB, Markdown export | 107 to 165 | 109 to 186 |
| fence in an item, 128 KB | 15 to 27 | 19 to 29 |
| raw HTML, 128 KB | 39 to 61 | 31 to 45 |
| dropped first line, 128 KB | 95 to 191 | 92 to 153 |
| ordinary 128 KB, lint | 845 to 1466 | 853 to 1331 |
| `**HTML** a` repeated, 128 KB, lint | 881 to 1486 | 910 to 1333 |
| ordinary 128 KB, GFM import | 1507 to 1678 | 1462 to 1874 |
| `- <button></button>` repeated, 128 KB | 1211 to 1926 | 1545 to 2269 |
| ordinary 128 KB, `fmt` | 1665 | 1662 |
| ordinary 128 KB, write of a tree | 1497 | 1441 |
| cut row spans, 21 KB | 1249 | 879 |
| ruby paragraphs, 500 in one tree | 2025 | 797 |

The diff, row span and ruby inputs are smaller than 128 KB, because the base is already slow on them. The footnote diff takes seconds for 16 KB before and after this work; that is worth a ticket of its own. Lint of an included section and the range in an included file were not timed.

## Already right on the base

Output seen on the base:

| Comment | Output |
|---|---|
| 1 (1) | ends with `:n[[]` for 198 and 199 brackets |
| 3 | `x [b]{style="font-weight:  bold"}` with the no-break space |
| 10 | `ab` |
| 11 | `\| /x/ \|` inside `[a ... text]{.k}`, no finding |
| 12 | the output of carve-js, `fmt` stable |
| 18 | the link is reported, for the small caps and both rubies |
| 21 (1) | the inner note is reported |
| 23 | 60 back-links |
| 26 | an empty index |
| 27, 39, 40 | the code span is written on one line, so the fence takes nothing; the table, list and caption read back |
| 28 | both lines linked; both breaks of the caption written |
| 31 | `%% m`, `%% p` |
| 34 | `` > \`(\` ``, the empty paragraph reported |
| 36 | `X` |
| 41, 42 | `- a`, `- %%`, `- c` |
| 45 | reports at `/children/0/children/0` and `/children/0/children/1` |
| 46 | `^\[a]` |
| 47 | `data-wikilink=""` |
| 49 | `[X](#x)` |
| 53 | `a \[a](b)` |
| 24 (second row) | `fmt` leaves the input unchanged, and the import of the last example is stable under `fmt` |
| 54 | `<del class="carve-diff">[one][H]</del><ins class="carve-diff">[two][H]</ins>` |
| 55 | `<p>a[^1] one</p>` |
| 56 | `- z`, `- a`, the break reported |
| 57 | `: \*b*` |
| 58 | `:: %%`, `: a` |
| 59 | `\[a](u)` |
| 61 | only the soft break is reported |
| 64 | unchanged, finding reported |
| 71 | `p.crv:1:3` when `p.crv` exists |
| 72 (first part) | `- b`, `- z`, and `- %%` for the ruby alone |
| 74 | the comment is reported, beside the spacing |
| 76 | `+ \[z](u)` |
| 78, 79 | the finding with its include |

## Points that did not match

- **16**: no loss. C2-B-010 says that a lone CR is no line end. `b␍c` reads back as one text with the value `b␍c`, in the paragraph and in the cell. Nothing to report.
- **25**: C2-W-151 drops the blank at a line end without a report. The base reports the CR text only, which follows the clause. The comment expects both texts.
- **29**: the base writes `a` and reports the outer mark only. Shared case CC-9147 pins that, so it stays. The comment expects both marks.
- **43**: the blank at the start of a line is written for any text, not only behind a left-out pair. Shared cases CC-9340 (`= ` and a tab) and CC-9341 pin the written blank, and `EmptyTextAndLeadingBlank7707Test` does too. The expected output needs a change of the spec first.
- **44**: C2-W-151 decides it: no report. The base does that.
- **30**: the base reports the break and `LineBlockLosses8712Test` pins it, although the comment says that this test pins the text. Not changed.
- **33**: the base writes `#head`, neither the `#headnote` of the comment nor the expected `#head1`. `TypedMarkdownSlugs` leaves the notes out on purpose, and no clause decides it.
- **2**: C2-M-102 writes a kept name in lower case. The clause needs the exception first.
- **52**: C2-H-081 does not name wikilinks.
- **60**: this engine writes the output the comment expects for the note. The index entry needs a check of the spec.
- **6**: no finding any more and the mark is kept, but the spelling is `{*a`, `\| x \|`, `y*}` instead of `*a`, `\| x |`, `y*`.
- **50**: fixed for the whole class: a reference to such a heading stays unresolved in the exports, as in the HTML.

Left out because a ruling or a sentence of the spec is needed: 9, 67, 68, 69 (the false finding of lint is still there), 75. Left out because they are about other engines or the spec runner: 5, 32, 48, 63 (2), 73.

## Still open

Lost or changed text:

- **1 (2)**: the image behind 100 groups is lost (60 is right). The allowance for long reads runs out. A fix belongs to the work of comment 22, which is on hold, and is larger than 150 lines.
- **22**: on hold, not touched.
- **17**: the NUL in the cell reads back as U+FFFD, and only the two code spans are reported.
- **65**: the second `fmt` removes the indent of the `+` row. No expected output is given.

Reports:

- **19**: the empty text beside the comment in a line block is not reported.
- **21 (2)**: the outer note is reported instead of the inner one.
- **37**: the paragraph is reported instead of the empty text; in a cell the empty text is not reported. The code says on purpose that the parent reports it, as the other engines do, so this needs one decision for all engines.
- **62**: a code span with CR LF beside raw HTML is reported at the node and at its value, and a code span that reads back is reported in front of a math span over a blank line. The literal span over a blank line is now written as ``!`a⏎⏎b\`[q](u)`b` ``; the link and the second code span read back, so only the literal span is lost and the single report is right. The other entries of this comment were not worked on.
- **4**: the source is as in the comment, but the base reports more than the comment says for this engine: also `1/value` and `2/value`. The text `x` reads back, so `2/value` looks false. Found at the end, not fixed.

Forms:

- **7**: `\![\]*b*[^](u)`; expected `\![\]*b*\[^](u)`.
- **18**: the collapsed ruby is written `\[^a(y)]\[]`; `[\^a(y)][]` would read back.
- **24** (first row): `/x/{/\{\//}`; carve-js writes `/x/{/\{//}`. Both read back.

## Cases for the spec

Expected outputs without a shared case that I know of. The tests named `*8736Test.php` hold the full inputs and outputs.

| Input | Expected | Clause |
|---|---|---|
| diff with `roundtrip`: comment 8, both sources | the `<template>` once, carrier on the use | C2-H-215, C2-H-222 |
| diff with `roundtrip`: comment 14 | one template at the place of the run | C2-H-178, C2-H-216 |
| diff: comment 15 | the section at the directive | C2-H-158 |
| diff with `roundtrip` or `sourceLines`: comment 13 | the section unmarked | C2-H-219, C2-H-220 |
| diff: `- {% c %}` with the paragraph `x`, then `y` | the changed text without `<p>` | C2-H-221 |
| `{a=b data-carve-raw=x}` above `p` in an included file | range at column 6 | C2-W-138 |
| `**HTML**` with `*[HTML]: H` | `markdown-strong-double-star` at 1:1 | C2-I-049 |
| `{{ f.crv #T }}` with `[l]: /a` above `# T` and `[l]: /b` below it | the duplicate at 5:1 of `f.crv`; the same for a snippet, a footnote and an id | C2-N-086 |
| a strong that holds `{"type":"ruby","pairs":[]}` behind the text `a` | `a`, `structure-unspellable` at the strong and at the ruby; `- %%` in an item | C2-W-117, C2-W-057 |
| the text `b ` and a ruby with the base soft break, `x` | `b`, `x(r)`; only the ruby reported | C2-W-151 |
| a row span of 3 in the third column, second row with one cell | `\| e \| f \| \|` and `field-unspellable` at the row span | C2-W-117 |

The cases of comments 35, 38, 50, 51 (fence) and 77 are about exports and the GFM import, which C2-T-003 leaves outside the spec.

DONE
