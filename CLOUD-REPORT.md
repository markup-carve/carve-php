# GFM import: strict refusal, byte-order mark, form feed (C2-T-085)

Base: `cloud/b5-php-import~1` (`f266e8006`). Spec read from `main` at `4000e34`, carve-js from `fix/gfm-import-after-024` at `e97e011d`. All three bugs existed on the base.

## What changed

Commit 1, "Report GFM table cells beyond the columns of the header" (the existing commit, amended):

- `importDocument()` with `from` GFM and `strictLosses` throws `CarveRenderError` when a table row has more cells than its header. It also does so when `maxLosses` hides the entry; the error then holds only the entries the cap keeps, as in carve-js. `allowLosses` with `import-structure-repaired` lifts it. Every other GFM loss still returns a result with `error` entries.
- A form feed behind the last `|` of a row is space and no cell.
- `docs/README.md` says which GFM loss refuses.

Commit 2, "Read a Markdown file with a byte-order mark as the file without it":

- `HubImporter::import()` takes one U+FEFF off a Markdown or GFM input and adds three bytes to the ranges of its entries (`src/Import/Hub/ByteOrderMark.php`). The special case in the frontmatter reader is gone. Djot import is unchanged.
- A second U+FEFF is text. league/commonmark drops a leading mark itself, so the text is handed to it with one more mark in front. This also keeps a U+FEFF directly behind the frontmatter, which was lost before.

Changelog lines:

- GFM import reports each table row with more cells than its header as `import-structure-repaired`, with the dropped text. `--strict-losses` and `importDocument()` with `strictLosses` fail on it. The usual cause is a bare `|` in a code span; write it as `\|` (markup-carve/carve#9004).
- Markdown and GFM import read a file with a byte-order mark as the file without it; an alert on the first line became a quote.

## Choice for empty cells

The clause says each row with more cells gives an entry, "also where the dropped cells are empty". So `| 1 | |` under a one-column header is reported with empty dropped text (fixture `ticket-carve-9004-empty`), and `| 1 | 2 | | |` under two columns with two empty texts. A form feed between two pipes (`| 1 | 2 |<FF>|`) stands in a real cell and is reported, with the form feed as its text, because the clause trims only spaces and tabs. Only a form feed behind the last pipe is no cell. The range still ends behind that form feed, since the clause ends it at the last character that is no space or tab.

## Repro

`r.md` is the input of issue 9004, `bom.md` is `<U+FEFF>> [!NOTE]\n> b\n`, `ff.md` has the row `| 1 | 2 |<FF>` under a two-column header.

```
$ php bin/carve import --from gfm r.md            (exit 0, same as on the base)
|= a |= b |
| 1 | `x |
r.md:3:1: warning import-structure-repaired Table row 2 has more cells than its header; dropped: y`

$ php bin/carve import --from gfm --strict-losses r.md            (exit 1, same as on the base)
carve[render-loss]: r.md: import reported a loss
r.md: error import-structure-repaired Table row 2 has more cells than its header; dropped: y`

$ php bin/carve import --from gfm bom.md            (exit 0; the base wrote "> [!NOTE]" and "> b")
::: note
b
:::

$ php bin/carve import --from gfm ff.md            (exit 0; the base reported a row with empty dropped text)
|= a |= b |
| 1 | 2 |
```

`Carve::importDocument()` on `r.md` with `strictLosses`: the base returned a result, now `CarveRenderError` with "Table row 2 has more cells than its header; dropped: y`".

## Tests

PHP 8.3.6, league/commonmark 2.13.2.

| Run | Result |
| --- | --- |
| `GfmExcessCells9004Test` | 22 tests, 104 assertions, passed; 4 fail on the base |
| `ByteOrderMarkTest` (new) | 24 tests, 124 assertions, passed; 4 fail on the base |
| `ImportCommandTest` (one new test) | 15 tests, 162 assertions, passed; the new one passes on the base too and guards the reported column |
| `FenceMeta7851Test` | 25 tests, 49 assertions, passed |
| `HubImporterTest` | 109 tests, 216 assertions, passed |
| Fixtures `ticket-carve-9004*` and `ticket-carve-7851*` of the spec's `main`, swapped in for a run in a copy | 10 of 10 passed, both `-strict` cases included |
| All of `tests/Import` | 4,557 tests, 20 failed, the same 20 with the same details on the base |
| `tests/Conformance/ImportFixturesTest.php` (pinned spec) | 7,627 tests, 89 failed, the same 89 with the same details on the base |
| `tests/Cli` | 1,421 tests, no failure (2 warnings, 1 skipped) |
| `tests/PublicApi` | 431 tests passed |
| phpcs on the changed files | clean |
| `scripts/check-complexity.php`, `scripts/check-internal-types.php` | clean |
| `scripts/check-type-ratchet.php` | passed, no count above the baseline |
| phpstan, whole project | 43 errors, none in a changed file: `HtmlParser.php` 37, `HtmlImageTableTokens.php` 4, `WideTags.php` 1, `Writer/Width.php` 1. It was not run on the base again; the earlier report lists 43 there too |

Failing on the untouched base as well, not worked on:

- `DjotAttributeKeys6557Test::testKey` (8 data sets)
- `GfmControlUrl7212Test` (5 tests)
- `GfmImportBatch6PortTest` (3 tests about trailing form feeds)
- `SharedImportCauses7831Test::testSource` (4 data sets: control characters and a form feed)
- 89 cases of `ImportFixturesTest`

Byte-order mark over the fixtures: every input of `conformance/import/gfm` and `conformance/import/commonmark` of the spec's `main` was imported with and without the mark, as GFM and as Markdown, with the options of its case (without `strictLosses`). Tree, source, entries with moved ranges and the suppressed count were compared: 5,684 comparisons, 0 differences. On the base, a run with default options that left out the 15 inputs with a mark of their own and any over 60,000 bytes had 93 differences in 5,654 comparisons.

One existing expectation changed: `testStrictLossesMakesItAnError` expected a result with an error entry for a row with excess cells. It is now `testStrictLossesRefuses`, as the task and `ticket-carve-9004-strict` say. That test came with the amended commit and is not on main.

## Time on 128 KB

User CPU time of `Carve::importDocument()` as GFM, base and new code alternating:

| Input | Runs each | Base, min / median | New, min / median |
| --- | --- | --- | --- |
| Table without excess cells | 12 | 97 / 109 ms | 97 / 111 ms |
| Table with 9,360 excess rows | 8 | 1,823 / 1,880 ms | 1,801 / 1,953 ms |
| Prose | 6 | 1,027 / 1,057 ms | 1,032 / 1,069 ms |
| Table behind a byte-order mark | 3 | 2,085 / 2,129 ms | 2,159 / 2,195 ms |

The minima of the first three are within 1.3 %, in both directions. The last row is 3 % higher over three runs only, so it does not show whether that is noise. A marked table takes much longer than a plain one, before and after, because the direct table reader takes only input that starts with `|`.

## What did not match the task

- The two `-strict` fixtures are not in the pinned `spec/` of this repository. The pin was not moved; the cases are in the tests, and the fixtures ran in a copy.
- carve-js leaves an input with two marks alone. Here one is taken off and the second is kept as text, as the task asks. The tree is the one the carve-js test expects, but ranges in such a file were not compared between the engines.
- carve-js was read, not run.
- phpcs did not find its standards after `composer install`; `installed_paths` was set in `vendor/` for the runs.

## Open

- Under `strictLosses` an entry loses `sourceLine`, `fidelity` and `confidence` (`HtmlImporter::strict()`), so the strict command line prints `r.md: error` without `:3:1`. The range is kept. carve-js keeps the fields. This is older than the change and affects every GFM loss, so it was left.
- Not run: the rest of the test suite, and any run on PHP 8.4 or later.

DONE
