# Report: three decided spec changes

Base: `main` at d98e35c. Spec text and cases: repository carve at 2fcd4fe1. The spec pin did not move.

`main` moved to eaf45df during the work. This branch is not rebased. A trial merge has one conflict, in the
`KNOWN_FAIL` list of `tests/Conformance/WriterClauseCasesTest.php`: keep the entries of both sides.

The branch was force-pushed once, to fold two follow-up fixes of mine into the commit for point 1.

## What changed

1. **A cell that spans rows and columns** (C2-B-172, C2-B-174, C2-A-092, C2-A-093, C2-W-145).
   - A `^` in the first column of a wider cell joins it when the run of `<` behind it covers exactly the other columns.
   - The rule is in the parser, head test, tree reader, derived counts, HTML renderer, writer, preservation checks, tree
     migration and ProseMirror bridge. `table-span-marker-blocked` follows from the parse.
   - The parser had the span code twice. Both paths now use `TypedTableSpans`.
   - `docs/prosemirror.md` described the old rule and is updated. The messages of the lint rule are the same in the new spec.
   - A list table keeps only the column span and reports the lost row span, as C2-M-112 and CC-2161 ask.
2. **Text beside code in a `pre`** (C2-M-030).
   - All `<code>` children are kept with the whitespace between them.
   - Other text gives one `import-structure-repaired` for the `<pre>`, so `--strict-losses` ends with status 1.
3. **Include sections outside ASCII** (C2-B-203, C2-N-089).
   - The one pattern for the section name is in `src/Block/IncludeShape.php`. Parser, `flatten`, formatter and the escaping in
     the writer all read it.
   - The two lint rules with their own pattern are in `spec/ahead/lint-model.json`, copied from the new spec.
   - No document of this repository states the old rule.

## Changelog lines

- Tables: a `^` with a run of `<` below a wider cell joins it, so a cell can span rows and columns at once.
- HTML import: a `pre` with several `code` elements keeps the text of all of them, and other text beside them is reported.
- Includes: a section name can hold every character outside ASCII, so `{{ a.crv #Übersicht }}` selects that heading.

## Reproduction, main and this branch

`printf '|= Region |= < |= Q1 |\n| North | < | 1 |\n| ^ | < | 2 |\n' > t.crv; bin/carve render t.crv; bin/carve lint t.crv`

    main:   <tr><td colspan="2">North</td><td>1</td></tr>
            <tr><td colspan="2">^</td><td>2</td></tr>
            t.crv:3:2: warning table-span-marker-blocked ...
    branch: <tr><td rowspan="2" colspan="2">North</td><td>1</td></tr>
            <tr><td>2</td></tr>
            (lint reports nothing)

`printf '<pre>$ <code>npm test</code>\nDone.</pre>' | bin/carve import --from html --strict-losses -`

    main:   the code block with "npm test", status 0
    branch: carve[render-loss]: <stdin>: import reported a loss
            <stdin>:1:1: error import-structure-repaired Text beside the code of a pre element dropped
            status 1

`bin/carve flatten --include-root=DIR DIR/x.crv`, where x.crv holds `{{ project.crv #Übersicht }}`

    main:   {{ project.crv #Übersicht }}
    branch: == Übersicht

            Text.

`{{ #über }}`: main reports `empty-include-path`, the branch `reserved-syntax`.

The new cases on main: 32 of 51 fail, the same ones that the spec's `STATUS.md` lists for carve-php. On the branch all 51 pass.

### The two import tickets

- **carve-php#8058** reproduces on main: `| a | < | b | c |` and `| ^ | d |`, two `field-unspellable` reports, status 1 with
  `--strict-losses`. The branch writes `| ^ | < | ^ | d |` as the second row, without a report and with status 0. Solved by
  point 1.
- **carve#8864** does not reproduce. Main already writes `| a | r |`, `| w | < |`, `| x | y |` with the two reports that the
  ticket expects. The branch gives the same output. Nothing was changed for it.

## Points that did not match

- **CC-9678**: the spec gives column 11 for the second finding. The range of a cell is the text between its pipes, which
  starts at column 10, and main reports an equal cell that way. The copy here says 10. The spec case needs the correction.
- **CC-9710** leaves open which value `<code>one</code> + <code>two</code>` gets. The branch reads "with the whitespace
  between them" literally and keeps both spaces: `one  two`. No test fixes this value.
- "A table without such a mark costs the same": its output is identical, but it runs slightly more statements, see below.

## Pinned cases that state the old rule

| Case | Where it is listed | Reason |
|---|---|---|
| CC-1456 | `KNOWN_FAIL` in `ImportClauseCasesTest` | old C2-B-172, the new case is in `AheadClauseCasesTest` |
| CC-9491 | `KNOWN_FAIL` in `WriterClauseCasesTest` | old C2-W-145, the new case is in `AheadClauseCasesTest` |
| test-html-8495b8fdcf, test-html-a08e375c45, test-html-daf1ab6a11 | `CORRECTED` in `ImportFixturesTest` | C2-W-145, values equal to the new spec fixtures |

Expectations changed in tests of this repository:

- C2-B-172 or C2-W-145: `SpanMarksAndPairsTest`, `WriterClausesTest`, `ColspanLimit8944Test`, `TableRowSpanEscapes7912Test`
  (the old shape stays as a case of its own), `ColspanLimit7987Test`, `StockTiptapTest`, two entries of
  `tests/fixtures/prosemirror/editor-edits.json`, and `TableColumnCountTest`, where one test is renamed to
  `testWideRowSpanKeepsColumns`.
- C2-M-030: one row of `CodeLineBreak9018Test` has the new report.
- Two baselines went down: `type-ratchet-baseline.json`, and four entries of `phpstan-max-baseline.neon` are gone.

## Tests

PHP 8.3.6, the only version in the container.

| Check | Result |
|---|---|
| New clause cases, `AheadClauseCasesTest` | 51 tests pass |
| Full suite in four shards | 58,383 tests, 109 failures, all of them also fail on main (110 there) |
| Again after the last type fixes: Block, Render, Resolve, Html, Writer, ProseMirror, Json | all pass |
| Again after the last type fixes: Conformance | 15,324 tests, the same 89 failures as on main |
| phpcs, complexity, internal types, tables, API reference, type ratchet, import fixture ratchet | pass |
| PHPStan, normal and max level | only errors about `Dom\*` classes and `Width::clusters()`, which this PHP version causes |
| Writer gates, reduced: tokens 2, lines 2 (shard 0/4), random 5,000 (shard 0/4) | 0 failures |
| Fuzz smoke | 1 find, `soup 38`, the same on main |

The 109 failures come from the older PHP and library versions here (control characters in imported links, missing newer DOM).

Not run: PHP 8.2, 8.4 and 8.5, the HTML5 parser path, the writer gates at CI size, coverage, the consumer smoke script, the
lowest-dependency job, and `check-ledger-refs`.

## Comparisons

- **10,000 generated tables** without a `^` below a wider cell, 6,321 of them with some `^`: tree, source, writer reports, HTML
  and lint are identical to main.
- **5,000 generated tables** with a cell that spans both ways: parse, write, parse again gives the same tree in all. Rendered,
  imported and rendered again, all have the same spans and text. No report in either direction.
- **Spec repository**: 1,322 `.crv` and `.md` files and every source or HTML string in its JSON files, 54,372 distinct inputs.
  No `.crv` or `.md` file changes. The strings that change are listed at the end.

Executed statements, 2,000 rows of three columns, main and branch:

| Table | parse | write | render | lint |
|---|---|---|---|---|
| no marks | 927,942 / 931,929 | 5,864,841 / 5,872,815 | 38,087 / 38,087 | 4,674,773 / 4,678,760 |
| narrow `^` rows | 1,066,351 / 1,071,338 | 6,260,712 / 6,270,680 | 1,060,235 / 1,076,227 | 4,801,106 / 4,806,093 |
| `<` in each row | 1,043,310 / 1,047,296 | 5,818,696 / 5,836,662 | 1,027,232 / 1,043,223 | 4,404,878 / 4,408,864 |

That is at most 0.5 % more for parse, write and lint, and up to 1.6 % more for render.

Rows `| ^ | < | c |` on the branch, statements:

| Rows | parse | write | render | lint |
|---|---|---|---|---|
| 500 | 283,221 | 1,252,208 | 272,682 | 1,012,967 |
| 1,000 | 565,241 | 2,498,228 | 544,182 | 2,021,487 |
| 2,000 | 1,129,266 | 4,990,253 | 1,087,182 | 4,038,512 |
| 4,000 | 2,257,311 | 9,974,300 | 2,173,182 | 8,072,561 |

Time for inputs of about 128 KB, best of three to five runs, main / branch in ms:

| Input | parse | write | render | lint | import |
|---|---|---|---|---|---|
| ordinary document | 203 / 184 | 1434 / 1365 | 237 / 240 | 1101 / 1086 | |
| table of carve#8906 repeated | 229 / 238 | 1832 / 1663 | 287 / 271 | 1522 / 1397 | |
| ordinary HTML | | | | | 248 / 251 |
| `pre` with one `code` per line | | | | | 37 / 39 |
| `pre` of carve#8933 repeated | | | | | 107 / 114 |
| ordinary document for includes | 160 / 169 | | | 784 / 810 | |
| `{{ a.crv #Overview }}` repeated | 55 / 55 | | | 141 / 158 | |
| `{{ a.crv #Übersicht }}` repeated | 95 / 63 | | | 507 / 164 | |

Differences of a few percent are within the noise of this machine.

## Spec documents whose output changes

Paths without `tests/` start at `spec/0.2/conformance/`. `html` is the rendered HTML, `fmt` the formatted source, `import` the
source or the reports of an HTML import. Where `html` and `fmt` change, the lint report of the blocked mark goes as well, except for
CC-9677, which had none, and CC-9687, which is an include. These cases were run without files, so CC-9684 to CC-9686 and
CC-9690 show only a new `include-no-resolver` report here; with their files they also change in HTML.

Reasons: C2-B-203 and C2-N-089 for the include cases and CC-9690, C2-M-030 for its own file, and the joined marks of
C2-B-172 for all others. The import of CC-2161 changes without the list table option only, and CC-2601 is a cell of three rows
and three columns that now keeps its row span. An `expected` entry is the expected text of a case, read as a document of its own.

| Document | Changes |
|---|---|
| `clause-cases/C2-B-172.json#CC-9660.input` | html,fmt |
| `clause-cases/C2-B-172.json#CC-9660/expected.html` | import |
| `clause-cases/C2-B-172.json#CC-9665.input` | html,fmt |
| `clause-cases/C2-B-172.json#CC-9669.input` | html,fmt |
| `clause-cases/C2-B-172.json#CC-9669/expected.html` | import |
| `clause-cases/C2-B-172.json#CC-9670.input` | html,fmt |
| `clause-cases/C2-B-172.json#CC-9670/expected.html` | import |
| `clause-cases/C2-B-172.json#CC-9673.input` | html,fmt |
| `clause-cases/C2-B-172.json#CC-9673/expected.html` | import |
| `clause-cases/C2-B-174.json#CC-9671.input` | html,fmt |
| `clause-cases/C2-B-174.json#CC-9671/expected.html` | import |
| `clause-cases/C2-B-174.json#CC-9672.input` | html,fmt |
| `clause-cases/C2-B-174.json#CC-9672/expected.html` | import |
| `clause-cases/C2-B-174.json#CC-9678.input` | html,fmt |
| `clause-cases/C2-B-184.json#CC-9677.input` | html,fmt |
| `clause-cases/C2-B-184.json#CC-9677/expected.html` | import |
| `clause-cases/C2-B-203.json#CC-9684.input` | lint |
| `clause-cases/C2-B-203.json#CC-9685.input` | lint |
| `clause-cases/C2-B-203.json#CC-9686.input` | lint |
| `clause-cases/C2-B-203.json#CC-9687.input` | html,fmt |
| `clause-cases/C2-M-030.json#CC-9695.html` | import |
| `clause-cases/C2-M-030.json#CC-9696.html` | import |
| `clause-cases/C2-M-030.json#CC-9698.html` | import |
| `clause-cases/C2-M-030.json#CC-9699.html` | import |
| `clause-cases/C2-M-030.json#CC-9703.html` | import |
| `clause-cases/C2-M-030.json#CC-9708.html` | import |
| `clause-cases/C2-M-030.json#CC-9709.html` | import |
| `clause-cases/C2-M-030.json#CC-9710.html` | import |
| `clause-cases/C2-M-030.json#CC-9711.html` | import |
| `clause-cases/C2-M-030.json#CC-9712.html` | import |
| `clause-cases/C2-M-112.json#CC-2161.html` | import |
| `clause-cases/C2-M-114.json#CC-2601.html` | import |
| `clause-cases/C2-N-030.json#CC-9690.input` | lint |
| `clause-cases/C2-N-030.json#CC-9690/expected.html` | import |
| `clause-cases/C2-N-089.json#CC-9691.input` | lint |
| `clause-cases/C2-N-089.json#CC-9692.input` | lint |
| `clause-cases/C2-W-063.json#CC-9679.input` | html,fmt |
| `clause-cases/C2-W-063.json#CC-9679/expected.carve` | html,fmt |
| `clause-cases/C2-W-145.json#CC-1456.html` | import |
| `clause-cases/C2-W-145.json#CC-1456/expected.carve` | html,fmt |
| `clause-cases/C2-W-145.json#CC-9491/expected.carve` | html,fmt |
| `clause-cases/C2-W-145.json#CC-9680/expected.carve` | html,fmt |
| `clause-cases/C2-W-145.json#CC-9681/expected.carve` | html,fmt |
| `import/html/tests.json#test-html-8495b8fdcf/expected.carve` | html,fmt |
| `import/html/tests.json#test-html-a08e375c45/expected.carve` | html,fmt |
| `import/html/tests.json#test-html-daf1ab6a11/expected.carve` | html,fmt |
| `tests/bug-replay/inputs.json#efc41c3fcd94.text` | html,fmt |
| `tests/upgrade-replay/pack/plus-01.json#plus-449614ab5736.source` | html,fmt |
| `tests/upgrade-replay/pack/plus-01.json#plus-a5948bf0283d.source` | html,fmt |

The HTML inputs of the three import fixtures in the table of pinned cases change in their written source and their reports.

## Still open

- The spec has to correct the column in CC-9678 and may want to fix the value of CC-9710.
- `Tables::CHARS_INCLUDE_SECTION` is generated from the pinned `line-shapes.json` and states the old characters. Nothing reads
  it. The generator does not know the new key `non_ascii`, so look at it when the pin moves.
- With the pin move, remove the three files in `tests/fixtures/clause-cases`, the two rules in `spec/ahead/lint-model.json`,
  the two `KNOWN_FAIL` entries and the three `CORRECTED` entries.
- The release builds and CI on the other PHP versions have to confirm the parts listed under "Not run".

DONE
