# Report: two Markdown export fixes in carve-php

Base: `f9cad27` (main, spec pin 0.2.4). Both bugs were reproduced on it before the fix.

## What changed

**carve 8927, commit 1.** A link, image or titled autolink with a title and an empty destination writes `<>`.
The three places that joined destination and title now share `TypedMarkdownLeaves::target()`.

**carve 8930, commit 2.** `table-header-row-demoted` is reported only for a row that has a header cell or stands in
the table head. The change is in `TypedMarkdownTables::rows()`. The Markdown output does not change, only the report.

## Changelog lines

- Markdown export writes an empty destination as `<>` when a link or image has a title: `[x](<> "tip")`. Before, CommonMark read the title as the destination.
- Markdown export reports `table-header-row-demoted` only for a row that has a header cell, not for a body row of span marks.

## Repro

```text
$ printf '[x]( "tip")\n' | bin/carve render --to markdown -
[x](<> "tip")
$ printf '![x]( "tip")\n' | bin/carve render --to markdown -
![x](<> "tip")
$ printf '| a |\n| ^ |\n' > c.crv
$ bin/carve render --to markdown --strict-losses --allow-loss table-span-flattened c.crv; echo "status $?"
|  |
| --- |
| a |
|  |
status 0
$ bin/carve render --to markdown c.crv >/dev/null
c.crv:1:2: warning table-span-flattened Flattened a spanned table cell while rendering markdown
```

Before: `[x]( "tip")`, `![x]( "tip")`, and status 1 with `2:1: warning table-header-row-demoted`.

## Tests

New, each run first and seen to fail:

- `MarkdownEmptyDestination8927Test`: 12 cases, 8 failed before the fix (4 guard forms that must not change).
- `MarkdownDemotedHeaderRow8930Test`: 7 cases. The rows of span marks failed before the fix. The case "span mark in the
  head" was added later and passes on the base too: it guards against going too far.

Changed expectations, all named by the Expected section of 8930:

- `ListTableMarkdownSpan7178Test`: a list table without header rows no longer reports `table-header-row-demoted`
  (3 losses become 2; with `maxLosses` 1, 1 is suppressed instead of 2).
- `tests/fixtures/engine-oracle`: the stored SHA-256 digests of CC-833 (`| a |` over `|= ^ |`) and CC-834 (`| a |` over
  `| ^ |`), 6 lines in two files. All 2,922 exportable corpus inputs were compared between base and branch: only these
  two differ, only by that one loss, with the same output bytes.

Final runs on the finished code (PHP 8.3.6), all green:

| Run | Result |
| --- | --- |
| `phpunit tests/Export` | 665 tests, 71,888 assertions |
| `phpunit --filter` for `Export` or `Markdown` outside `tests/Export` | 190 tests, 681 assertions |
| `phpunit tests/Conformance/CorpusTest.php` | 1,071 tests, 2,125 assertions |
| `phpunit tests/PublicApi` | 431 tests, 12,517 assertions |
| `phpunit tests/Preservation` | 63 tests, 215 assertions |
| `phpunit tests/Cli` | 1,194 tests, 9,559 assertions |
| `tests/Diagnostics/DiagnosticRecordShapeTest.php` | green |
| `phpcs`, whole repository | exit 0 |
| `scripts/check-complexity.php`, `scripts/check-internal-types.php` | exit 0 |
| `phpstan analyze` | 43 errors, the same 43 as on the base, none in a changed file |

The PHPStan errors are in `Import/HtmlImageTableTokens.php`, `Import/HtmlParser.php`, `Import/WideTags.php` and
`Writer/Width.php`. Those seen name `Dom\HTMLDocument`, which PHP 8.3 does not have, and a return type in `Width.php`.

Not run: the whole test suite in one go, and any other PHP version (only 8.3 is installed).

## Time on 128 KB

`MarkdownExporter::export()` on a parsed 128 KB document, user CPU, best of 12 in each of 5 alternating processes:

| Input | Base (ms) | Branch (ms) |
| --- | --- | --- |
| links and images, title, no destination | 57.4 to 73.7 | 57.9 to 74.3 |
| table with row spans | 149.6 to 175.4 | 167.9 to 211.9 |
| table of header rows | 175.7 to 192.5 | 167.9 to 278.2 |

The machine is noisy: the same code varies by 20 % and more between runs. Links are equal. For the row-span table this
run is higher on the branch, while a separate wall-clock comparison had its best run at 144.2 ms on the branch and
161.7 ms on the base. No slowdown is shown, but one below the noise cannot be ruled out by these runs. The added work is
one pair per row; on its own that measured well under 1 ms for the 10,922 rows of this input.

## Cases the issues leave open, and what was chosen

8927:

- A destination blanked by the URL policy (`[x](javascript:a "tip")`, also images): `<>` too, `[x](<> "tip")`.
- An autolink with a title and a blanked destination: `[javascript:a](<> "tip")`.
- A title from a `title` attribute or a link definition: same as a written title.
- An empty title (`[x](){title=""}`): `[x](<> "")`, since `""` would be read as the destination.
- No title: unchanged, `[x]()`, also for a blanked destination.

8930:

- `| a |` over `|= ^ |`: not reported. C2-B-174 says this header mark does not make its row a head row.
- `|= H |` over `|= ^ |`: still reported. By C2-B-174 such a mark counts as a header cell in the head, so a head row was
  demoted. The span cell has no header flag in the tree, so an engine that checks only that flag would drop this report.
  **carve-js should be checked here** (corpus examples `syntax-blocks-251` and `syntax-blocks-253`).
- Severity: stays `warning`. The issue asks for one severity but does not name it; `docs/graceful-degradation.md` in
  carve shows `warning`. carve-js and carve-rs used `error`.
- Order and position of the remaining losses: unchanged.

## Points of the task that did not match

- The issue says a table with a `|=` header row above "such a span" gets no message. That holds because
  `|= a |` over `| ^ |` is no span: the `^` cannot join across the head and is written as text (C2-B-173).
- Commit 2 was amended once and force-pushed to this branch, to keep one commit per issue. The first version also dropped
  the report for a span mark in the head; the stored digests caught it.
- Codex review, release PR, CI and API edits were skipped as instructed.

## Still open

- Agreement with carve-js and carve-rs on the severity and on the head case above.

DONE
