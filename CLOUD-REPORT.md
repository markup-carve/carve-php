# Lint fixes for carve-php: 8926, 8986, 8873

Base: `main` at f9cad27c0. Spec: 0.2.4 as pinned (carve b95d5dd1d).

## Read this first: the issue texts could not be read

The network proxy of the session refuses the three issues of the `carve` repository, both on api.github.com and on the
public github.com pages (HTTP 403). Only `git clone` of that repository works. So:

- No "Expected" section and no comment was read. Nothing here was compared with it byte for byte.
- The trigger of each bug was rebuilt from the issue title in the task, and the clauses of the spec decided the result.
- **8986 is the least certain one**: its title fits the bug fixed here, but the issue may show another input.
- The cases an issue leaves open could not be listed from the issue. The list below holds the ones found while working.

Compare the three outputs under "Repro" with the issues before this is merged.

## What changed

### 8873: a bad quote in a CSV table include (commit 1)

- Before: `delimited-table-malformed` had the range of the whole table, so it was reported at 1:1 of the included file.
- Now: the range is the unclosed quote character in the included file. The catalog row of the rule says so
  ("the range is the unclosed quote character"), with C2-N-045 and C2-B-181.
- Files: `src/Include/TableInclude.php`, `TypedTableInclude.php`, `TypedExpander.php`, `Expander.php`. No test reaches the
  table branch of `Expander.php`; it got the same change so that the two do not differ.
- One expectation changed: two numbers in `tests/fixtures/engine-oracle/TypedIncludeExpansionTest/engine.json`
  (range 0-15 became 5-6). The fixture had recorded the bug; the catalog row above decides it.

### 8926: `lint --fix` and a double mark inside a word (commit 2)

- Before: `foo**bar**baz` became `foo*bar*baz`, which is still literal text, and the finding was gone.
- Now: it stays as written, its finding is still reported (exit 1), and every other fix is made. C2-T-049: a fix is
  kept only where the fixed source, parsed again, has the construct of its replacement. C2-I-047, C2-I-048: a star next to
  a word character is text.
- The same check covers the other fix that writes a bare mark, `djot-emphasis-underscore` (off by default).
- `foo~~bar~~baz` still becomes `foo{~bar~}baz`, because a braced mark works inside a word.
- Files: new `src/Cli/FixBareMarks.php`; `Fixer.php`, `FixFindings.php`, `FixKeptText.php`.

### 8986: `uneven-list-indent` on aligned markers (commit 3)

- Before: ` 9.  a` above `10. b` gave `uneven-list-indent`, although both markers end at the same column. The rule data
  compares content columns, so a second space behind a marker was enough.
- Now: it gives `ordered-marker-right-aligned`. C2-B-030 asks where the markers end. C2-W-139 says that the clause and
  the catalog row win over the data row.
- The reverse case follows the same clause: `  9. a` above `10.  b` (contents aligned, markers not) is now uneven.
- The change is data only: two rows in `spec/ahead/lint-model.json`, the overlay for rows newer than the pin, and four
  regenerated files. **The same two rows need the fix in `data/lint-model.json` of the spec.** Once the pin has
  identical rows, reading the overlay fails on purpose and it has to be emptied.

## Repro

```
printf 'foo**bar**baz and **x**\n' | php bin/carve lint --fix -
printf ' 9.  a\n10. b\n' | php bin/carve lint -
printf '{table}\n{{ t.csv @code:csv }}\n' > doc.crv; printf 'a,b\nc,"d\ne,f\n' > t.csv; php bin/carve lint doc.crv
```

Before (messages shortened):

```
foo*bar*baz and *x*
<stdin>: fixed markdown-strong-double-star 2          (exit 0)
<stdin>:2:1: warning uneven-list-indent ...
t.csv:1:1: error delimited-table-malformed ... (included from doc.crv:1:1)
```

After:

```
foo**bar**baz and *x*
<stdin>: fixed markdown-strong-double-star 1
<stdin>:1:4: warning markdown-strong-double-star ...  (exit 1)
<stdin>:2:1: warning ordered-marker-right-aligned ...
t.csv:2:3: error delimited-table-malformed ... (included from doc.crv:1:1)
```

## Tests

New tests, each seen failing before its fix:

| Class | Tests | Failing before |
| --- | --- | --- |
| `UnclosedQuote8873Test` | 13 | 12 |
| `StrongInsideWord8926Test` | 19 | 14 of the first 18; one was added with the fix |
| `RightAlignedMarkers8986Test` | 14 | 8 of the first 13; two cases were replaced and one added |

The replaced cases took ` 9.<tab>a` and a bare `10.` for list items; both are text (C2-B-033 for the bare marker).

Runs with `vendor/bin/phpunit --filter`, no failure. The skips come from the existing tests:

| Filter | Tests | Skipped | State of the code |
| --- | --- | --- | --- |
| `Test\Lint\` in two parts | 11,988 | 9 | final |
| `Test\(Generated, PublicApi, Include, Diagnostics)\` | 911 | 1 | final |
| `UnevenPlusBullet, StrongInsideWord, SpecRulings, ClauseCaseFiles` | 106 | 0 | final |
| `Test\Cli\(Fix, L, P, S, U, B)` | 224 | 0 | commit 2 |
| `Test\Cli\` and `ClauseCase` in two parts | 1,218 | 0 | commit 2, before one method lost its `static` |
| `Test\(Include, Diagnostics)\`, `DelimitedFinalRecord`, `ClauseCase` | 3,173 | 489 | commit 1 |

- `vendor/bin/phpcs`, whole repository: clean.
- `vendor/bin/phpstan`, whole repository: 43 errors, all in four files this branch does not touch (`src/Import`,
  `src/Writer/Width.php`). The base gives the same 43 here. Those looked at are about `Dom\HTMLDocument`, which
  PHP 8.3 of this container lacks. No error in a changed file.
- `php scripts/check-type-ratchet.php`: passes, no count rose.
- `check-complexity.php`, `check-internal-types.php`, `generate-tables.php --check`: pass.

Two comparisons with the base on random input:

- 2,500 sources through the fixer: 90 results differ. The 40 shortest were read, and each differs only in a
  fix that is now left out. Every result is stable under a second fix.
- 9,000 lists through lint: no finding of another rule changed.

Not run: the whole test suite (as asked), any other engine, CI.

## Time on 128 KB, median in ms

| Input | Before | After |
| --- | --- | --- |
| parse, CSV include with an open quote | 64-70 | 68 |
| fix, double stars inside words | 493-498 | 249 |
| fix, double stars that are all fixed | 582 | 583 |
| fix, both mixed | 633 | 626 |
| fix, nothing to do | 185 | 180 |
| lint, bullets | 397-407 | 390-394 |
| lint, one ordered list | 388-403 | 393-401 |
| lint, right-aligned lists, one space | 556-566 | 561-577 |
| lint, right-aligned lists, one and two spaces | 531 | 543-553 |

The last row is 2 to 4 percent slower because it reports more: 99 findings for a list of 100 items instead of 51. With the
same number of findings, the row above it, the difference is within the noise.

## What did not match the task

- The issues could not be read (see the top).
- The task says to follow "Expected" byte for byte; the clauses were followed instead.
- `phpcs` failed at first because composer does not run its plugins as root; `COMPOSER_ALLOW_SUPERUSER=1` fixed it.
- Commit 3 was amended once for two doc blocks and pushed with `--force-with-lease`, to this branch only.

## Open cases

1. **8926, the braced form.** `foo{*bar*}baz` would keep the meaning. C2-T-049 allows only the one replacement the message
   names, a single `*`, so it is not written. If the issue expects the braced form, the message or the clause has to change.
2. **8926, many attempts.** An open star in front of several pairs, as in `*x -**(b)** -**(c)**`, can spoil one fix after
   the other. After 10 attempts in one pass all bare-mark fixes of that pass are left out, also good ones.
3. **8986, which marker counts.** "Where the list's markers end" is read as the end of the first marker, as before. In
   `  1. a`, `1. b`, `100. c` the third marker is reported as right-aligned because it ends where the first one does.
   The clause does not say which marker counts once they differ. Not changed.
4. **8986, later markers.** In ` 9.`, `10.`, `11.` the third marker is reported too, although it stands at the column of
   the second. C2-B-030 moves the list's column to the second marker, so one report could be meant. Not changed. With more
   than one space behind a marker these later markers are now reported as well, as they already were with one space.
5. **8873, a quote outside the selection.** With `@rows`, `@lines` or `@cols` an open quote outside the selected part is
   still reported, now at its own place. The spec reads the whole file (C2-N-046) and says nothing on the report.
6. **8873, the message** still says "fence" for an include. The catalog has only this text.

## Changelog lines

- Lint: `lint --fix` leaves a double star inside a word as written and still reports it, instead of writing a single star that is text there.
- Lint: an ordered marker that ends where the list's markers end is reported as `ordered-marker-right-aligned`, not as `uneven-list-indent`, also with more than one space behind a marker.
- Includes: an unclosed quote in an included CSV or TSV table is reported at the quote in the included file, not at its first character.

BLOCKED - the three issue texts were refused by the network (403), so the Expected sections were not compared; the fixes follow the spec clauses and are complete
