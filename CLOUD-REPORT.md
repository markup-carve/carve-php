# Table rows beside a cell that a pipe table cannot hold

Base: `origin/main` at 17fe65860. PHP 8.3.6, Xdebug off. Spec repository at 136252a.

## In short

- Point 1 reproduces. The spec leaves it open, so nothing was changed.
- Point 2 is improved, not finished. With one such cell, import and `write` take about 14 to 30 % less CPU time than `main`. **The aim, about the cost of 0.2.3, is not reached**: at 200 varied rows the cell adds 645 ms to an import, against 280 ms in 0.2.3 and 967 ms on `main`.
- Written source, reports and `format` results were equal to `main` in every comparison below.
- **Please decide on the size**: the change is about 290 lines in `src`, more than the limit of about 150 lines in the task. It is one cause and one new class, so I pushed it and did not split it.

## Point 1: a refused render with `maxLosses` 0

No change, no commit. `render('[x](javascript:x) [y](javascript:y)')` under `strictLosses`:

| `maxLosses` | Losses in the PHP error | Losses in the carve-js error | Record of `renderWithDiagnostics` (both) |
|---|---|---|---|
| 0 | 0 | 2 | 0, suppressed 2 |
| 1 | 0 | 2 | 1, suppressed 1 |
| 100 | 0 | 2 | 2, suppressed 0 |

- C2-H-205 speaks of the record and says that the render still fails. CC-1266 fixes the record for cap 0 (empty HTML, no diagnostics, suppressed 1). Neither says what the thrown error holds.
- The case is wider than described: without extensions the PHP error holds no loss at any cap, because that path throws an empty `CarveRenderError`.
- With extensions, both versions cut the list in the error to `maxLosses`. I read this in the code and did not run it in carve-js.
- `StrictRenderRefusalTest` pins the error to the capped record today. Holding losses at cap 0 would need a spec decision and a changed expectation.

## Point 2: one cell makes the whole table slow

### Cause

Profile on `main`, 200 varied rows with the cell, about 1,388 ms per import:

| Step | Time |
|---|---|
| `TableRepair::withEveryEscape`: a second write of every row | 411 ms |
| `lintRound`: another write of the table when a lint request exists | 194 ms |
| First write, without the lint round | 614 ms |
| `LiveText::read` | 40 ms |
| `withTakenNodes` | 13 ms |
| `KeptNodes` | 6 ms |

### What changed

Commit: "Writer: write no table row again that stands in its own form".

- `src/Writer/SettledRows.php` (new): finds the rows that need no second write. Such a row reads back, and stands in its bare form apart from backslashes that its marks always take. It also has no pair or lint request.
- `src/Writer/TableRepair.php`: writes only the other rows again, and reuses the last read of the same source.
- `src/Writer/WriteStructuralRecovery.php`: passes the bare writer. Two equal closures became one, which keeps the file below the 800 line ratchet.
- `tests/Writer/TableSettledRowsTest.php` (new): 9 tests, 26 assertions. It counts the rows written again, not time. An earlier version with 8 tests failed 6 of them on `main`: 21 rows written again where 0 are needed, 42 where 1 is.

### Measurements

CPU time in ms, lowest of 4 runs (2 processes with 2 runs each, `main` and branch in turn, 3 measurements side by side on 4 cores). "Same" repeats the last row of the ticket; "varied" has punctuation, links, code and quotes.

| Mode | Rows | Count | main, no cell | branch, no cell | main, cell | branch, cell |
|---|---|---|---|---|---|---|
| import | same | 200 | 50 | 50 | 190 | 145 |
| import | same | 400 | 101 | 98 | 381 | 290 |
| import | same | 800 | 216 | 218 | 794 | 612 |
| import | same | 1600 | 470 | 471 | 1683 | 1368 |
| import | varied | 200 | 405 | 394 | 1372 | 1039 |
| import | varied | 400 | 796 | 781 | 2843 | 2038 |
| import | varied | 800 | 1694 | 1697 | 6067 | 4542 |
| import | varied | 1600 | 3791 | 3617 | 12978 | 10115 |
| write | same | 200 | 34 | 33 | 186 | 135 |
| write | same | 400 | 66 | 65 | 362 | 269 |
| write | same | 800 | 134 | 134 | 746 | 555 |
| write | same | 1600 | 258 | 257 | 1588 | 1150 |
| write | varied | 200 | 374 | 370 | 1418 | 1013 |
| write | varied | 400 | 741 | 739 | 2775 | 2392 |
| write | varied | 800 | 1557 | 1556 | 6355 | 4431 |
| write | varied | 1600 | 3289 | 3210 | 12531 | 9725 |
| format | same | 200 | 33 | 33 | 33 | 33 |
| format | same | 400 | 64 | 63 | 65 | 65 |
| format | same | 800 | 129 | 131 | 133 | 131 |
| format | same | 1600 | 250 | 251 | 266 | 260 |
| format | varied | 200 | 403 | 402 | 405 | 410 |
| format | varied | 400 | 787 | 785 | 817 | 876 |
| format | varied | 800 | 1673 | 1652 | 1837 | 1687 |
| format | varied | 1600 | 3905 | 3433 | 3875 | 3618 |

Differences without the cell, and in `format`, are noise: up to about 12 % between runs in both directions. `format` does not take the slow path, because its source is already a pipe table.

0.2.3 for reference, lowest of 3 runs in one process, not in turn with the others:

| Rows | Count | import, no cell | import, cell | write, no cell | write, cell |
|---|---|---|---|---|---|
| same | 200 | 45 | 70 | 32 | 65 |
| same | 400 | 95 | 144 | 65 | 215 |
| varied | 200 | 331 | 611 | 296 | 582 |
| varied | 400 | 768 | 1337 | 698 | 1280 |

128 KB inputs, lowest of 4 runs:

| Input | Mode | main | branch |
|---|---|---|---|
| ordinary text | import | 1883 | 1871 |
| ordinary text | write | 1940 | 1738 |
| ordinary text | format | 1616 | 1607 |
| the ticket's input repeated | import | 2814 | 2311 |
| the ticket's input repeated | write | 2749 | 2121 |
| the ticket's input repeated | format | 183 | 183 |

The `write` gain on ordinary text is noise: that text has no table.

### Comparison with `main`

| Input | Compared | Differences |
|---|---|---|
| 20,400 generated tables | source, reports, `format` of the source; `write` for every 4th, aligned for every 20th | 0 |
| 1,322 `.crv` and `.md` files of the spec repository | HTML, render reports, `format`, import of their own HTML, `write`, `format` of the import | 0 |
| 84 spec files with a table, each table body given a row with a two-paragraph cell | source, reports, `format` | 0 |

- `format` changes the imported source of 155 generated tables, the same ones on both sides.
- A late edit only merged two closures. After it I repeated both spec comparisons in full and 2,000 of the 20,400 tables.

### Repro

```php
$html = '<ul><li>x</li></ul><table><tr><td><p>a</p><p>b</p></td><td>x</td></tr><tr><td><code>employee_0</code></td><td>Name 0: <b>bold</b> text</td></tr></table>';
$r = MarkupCarve\Carve\Carve::importDocument($html);
echo $r->source, json_encode($r->diagnostics), "\n";
```

Output, the same on `main` and the branch:

```
- x

| a b | x |
| `employee_0` | Name 0: *bold* text |
[{"code":"structure-unspellable","severity":"warning","channel":"render-loss","message":"The blocks in the cells of this table were flattened; the import option listTable (--list-table) keeps them","path":"\/children\/1\/children\/0\/children\/0\/children\/0"}]
```

The time is the bug: with the last row repeated to 200 rows, 190 ms on `main` and 145 ms on the branch.

## Checks

| Check | Result |
|---|---|
| `bash scripts/ci-run-shards.sh tests` | 58,257 tests, 109 failures; the same 109 fail on `main` |
| `TableSettledRowsTest` | 9 tests, 26 assertions, pass |
| PHPStan | 43 errors, and 75 with the public API config; same counts on `main`, mostly missing `Dom` classes on PHP 8.3 |
| phpcs, complexity, type ratchet | pass |
| Internal types, tables check, API reference, consumer smoke, fuzz options, writer gates | pass (run before the closure edit) |
| Import fixture ratchet | 6 failures, none added (run before the closure edit) |
| Fuzz smoke | 1 find (`fmt-refused`, soup 38), also on `main` (run before the closure edit) |

The 109 failures: `ImportFixturesTest` 89, `DjotAttributeKeys6557` 8, `GfmControlUrl7212` 5, `SharedImportCauses7831` 4, `GfmImportBatch6Port` 3. The PHP version of the container may be the reason; I did not confirm it.

Not run: the PHP 8.2 and 8.5 jobs, the lowest dependencies job, and `TablesDriftTest` against the pinned spec commit on its own.

## What did not match the task

- The ticket says that the extra time splits about evenly between `TableRepair`, `StrayCode` and `LiveText`. Here most of it is the second write in `TableRepair` and the lint round. `LiveText` is small, and the time of `StrayCode` contains the whole write.
- A check that skips all three steps was not built. Only the second write is skipped.
- The change is larger than about 150 lines (see above).
- The work took longer than 45 minutes.
- Three comparison commands passed the time limit of the tool and went on in the background. They ended normally.
- The branch was force-pushed once, to replace its own single commit.

## Still open

- **The lint round** writes the whole table again when one row has a lint request, about 200 ms at 200 varied rows. Doing this per row needs a redesign of `lintRound`.
- Some steps that 0.2.3 did not have, such as `LiveText`, still run over the whole table.
- These rows are still written twice: rows with a pair or lint request, rows with another backslash than the known ones, and rows with a further dot or hyphen beside an escaped run in the same cell. Generated tables showed that the last kind is needed: without it, 3 tables differed from `main`.
- Aligned tables (`alignTables`) take the same path as before.
- Point 1 needs a decision in the spec on what the thrown error holds.

## Changelog line

- HTML import and `write`: a table with a cell that a pipe table cannot hold is written faster, because rows that already stand in their own form are not written a second time.

DONE
