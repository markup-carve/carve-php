# GFM import: table cells without a column (issue 9004, C2-T-085)

## What changed

The bug existed on the base (`dd6b02009`): the cells were dropped, `diagnostics` was empty and `--strict-losses` exited with 0.

A body row of a GFM table with more cells than its header now gives one `import-structure-repaired` loss (channel `render-loss`, `foreignType` `tableRow`). Its range is the whole row without container prefixes and outer spaces or tabs. The message is that of the clause. The written table is unchanged.

- `src/Import/Hub/GfmExcessCells.php` (new): finds the rows and builds the losses from the original input, because the parser may see rewritten lines.
- `BudgetTableParser`, `TableBudgetStartParser`, `BudgetTableExtension`, `Sink`, `MarkdownHtml`, `HubImporter`: pass the column count and the rows through.
- `src/Import/Hub/InputLines.php` (new): the line offsets that `FenceMetaLosses` computed inline, now shared.

Changelog line:

- GFM import reports each table row with more cells than its header as `import-structure-repaired`, with the dropped text, and `--strict-losses` fails on it. The usual cause is a bare `|` in a code span; write it as `\|` (markup-carve/carve#9004).

## Repro

`printf '| a | b |\n|---|---|\n| 1 | `x | y` |\n' > r.md`

`php bin/carve import --from gfm r.md` (exit 0)

```
|= a |= b |
| 1 | `x |
r.md:3:1: warning import-structure-repaired Table row 2 has more cells than its header; dropped: y`
```

`php bin/carve import --from gfm --strict-losses r.md` (exit 1, no source)

```
carve[render-loss]: r.md: import reported a loss
r.md: error import-structure-repaired Table row 2 has more cells than its header; dropped: y`
```

The runs used an absolute path, shortened here to `r.md`.

## Tests

PHP 8.3.6. "Same on main" means that the same tests fail on the unchanged base in this container.

| Run | Result |
| --- | --- |
| New `GfmExcessCells9004Test` before the fix | 15 tests, 14 failed (the escaped case passed, as it must) |
| New `GfmExcessCells9004Test` after the fix | 15 tests passed |
| `GfmExcessCells9004Test`, `ImportCommandTest` (one new test), `FenceMeta7851Test` | 54 tests, 281 assertions, passed |
| `tests/Import`, classes starting with G | 1,245 tests, 8 failed, same on main |
| `tests/Import`, classes starting with H | 1,191 tests, 3 failed (among the 8 above, the filter overlapped) |
| `tests/Import`, all other classes, in four parts | 3,280 tests, 12 failed, same on main |
| `tests/Conformance/ImportFixturesTest.php` | 7,627 tests, 89 failed, same on main with identical details |
| `tests/Cli` | 1,421 tests passed (2 warnings, 1 skipped) |
| `tests/PublicApi` | 431 tests passed |
| Spec cases `ticket-carve-9004*`, fixture file swapped in for the run only | 5 of 6 passed, `-strict` failed (see below) |
| phpcs on the changed files | clean |
| `scripts/check-complexity.php`, `scripts/check-internal-types.php` | clean |
| `scripts/check-type-ratchet.php` | passed, no count above the baseline |
| phpstan, whole project | 43 errors, the same 43 on main, none in a changed file; 42 name `Dom` classes PHP 8.3 lacks, 1 is in `Writer/Width.php` |

The failing tests are about HTML recovery, Djot attribute keys, control characters and form feeds. Their cause was not looked into.

## Time on 128 KB

CPU time of `Carve::importDocument`, best of three alternating runs:

| Input | Before | After |
| --- | --- | --- |
| Table without excess cells | 3,214 ms | 3,162 ms |
| Prose | 2,091 ms | 2,136 ms |
| Table with 8,192 excess rows | 2,856 ms | 3,136 ms |

Single runs of the same code differ by up to 30 %, so these numbers cannot show a small change. The added code timed alone takes 1.0 ms for the plain table (8,738 rows) and 15.3 ms for 8,192 losses, about 0.5 % of that import.

## What did not match the task

- The fixtures are not in the pinned `spec/` of this repository (`spec/PINNED`), so no `expectedFails` entry could be removed here. The cases are copied into the new test. The pin was not moved.
- The branch `cloud/b1-spec` does not exist any more; the clause and the cases were read from `main` of the specification (`4000e342`).
- `ticket-carve-9004-strict` expects the refusal `render-loss`. The command line refuses. The library call returns a result with an error entry, as it does for every GFM loss, and `ImportFixturesTest` runs the library call. `ticket-carve-7851-strict` pins exactly that behavior for the same kind of call, so both cases cannot pass through one call.

## Open

- Decide how the GFM library call acts under `strictLosses`: `ticket-carve-9004-strict` and `ticket-carve-7851-strict` disagree. Until then the first one fails here once the pin moves.
- A form feed after the last `|` of a row counts as one more cell in league/commonmark, so such a row reports a loss with empty text. The clause names only spaces and tabs, so this was left as it is.
- `maxLosses` caps the entries at 100 by default, as for all losses.
- Not run: the rest of the test suite, and any run on PHP 8.4 or later.

DONE
