# Report: cloud/b3-php-lint

Base: `origin/cloud/b1-php-lint~2`. Its last two commits were the ones for 8873 and 8926. The commit about right-aligned ordered markers is not in this branch.

## What changed

1. **8926** (folded into the existing commit). The fix of `markdown-strong-double-star` writes `{*car*}` where the bare star stands next to a word character, or where the parsed result has no strong at that place, as behind an open star in `*x y-**(b)**`. `djot-emphasis-underscore`, the only other rule that writes a bare mark, does the same with `{/a/}`. Where neither form makes the span, as before a combining mark, the source stays and the finding is kept. The other rules that replace marks already write the braced form.
2. **8986**. The layout reads the quote marks behind the markers of an item (with attributes or a task box), a description or a footnote on the same line. `markerColumn` and `contentColumn` then count from behind the innermost quote mark (C2-B-003). The rule data is unchanged.
3. **8873**. No change needed: the output is the Expected line, position `bad.csv:3:3`.

### What else reads these columns

- `continuationStyle` compares a line with `contentColumn`. The inner item of `- > - a` above `  >   b` was `lazy` and is now `indent`.
- `markerColumn` of a heading or definition on such a line had the same error and is right now.
- `quote-fence-ends-the-quote-above` compared the fence with the item inside the quote. It now compares with the item around the quote. **This adds a finding**: `- > - a` above `  ::: >` was not reported, although `- > a` above `  ::: >` was. In both, the fence ends the quote (checked in the HTML).
- The writer does not read either column.

## Changelog lines

- 8873: Lint reports an unclosed quote in a CSV or TSV file of a table include at the quote, not at the start of the file.
- 8926: `lint --fix` writes `{*car*}s` for `**car**s`, where a single star would be plain text. A pair that makes no strong in either form stays as written and is still reported.
- 8986: Lint no longer reports aligned markers as uneven when the list starts behind a quote mark on the marker line of a list item. The source layout counts the columns of such a list from the quote mark.

## Tests

PHP 8.3.6.

| Command | Result |
| --- | --- |
| `phpunit --filter 8873` | 15 tests, 73 assertions, OK |
| `phpunit --filter 8926` | 27 tests, 83 assertions, OK, 1 skipped (an unrelated import case, `CC-8926`) |
| `phpunit --filter 8986` | 24 tests, 42 assertions, OK; 18 of them failed before the fix |
| `tests/Cli` | 1217 tests, OK |
| `tests/Lint` | 11994 tests, OK, 9 skipped (9 on the base too) |
| `tests/Layout`, `tests/Include`, `tests/PublicApi` | 671, 348 and 431 tests, OK |
| `tests/Block`, `Inline`, `Render`, `Snippet`, `Resolve`, `Ast`, `Build`, `Diagnostics`, `Merge`, `Parity`, `PHPStan`, `Preservation`, `ReversiblePatch`, `Schema`, `Support` | OK |
| `tests/Conformance` | 15273 tests, 89 failures, all in `ImportFixturesTest`; the same 89 fail on the base |
| `tests/ProseMirror`, `Extension`, `Html`, `Json`, `Generated` | OK |
| `tests/Export`, `Writer`, `Import`, `Performance` and the test files directly in `tests` | 15703 tests, 861 skipped, 20 failures in 4 import test files (`DjotAttributeKeys6557Test`, `GfmControlUrl7212Test`, `GfmImportBatch6PortTest`, `SharedImportCauses7831Test`); the same 20 fail on `f9cad27c0` |
| `phpcs` on the changed files, `check-complexity.php`, `check-internal-types.php` | clean |
| `check-type-ratchet.php` | equal to the baseline |
| `phpstan` | 43 errors, the same 43 as on the base, none in a changed file |

Expectations changed only in `StrongInsideWord8926Test.php`, the test of the first version, as the task names it.

## Repro

```text
$ carve lint --include-root . --includes main.crv
bad.csv:3:3: error delimited-table-malformed This marked CSV/TSV fence has malformed quoting. It stays a table, and the cell with the unclosed quote holds the rest of the fence body. (included from main.crv:1:1)

$ carve lint --fix s.crv
{*car*}s and *bus*
s.crv: fixed markdown-strong-double-star 2
$ carve lint --fix s.crv 2>/dev/null | carve render
<p><strong>car</strong>s and <strong>bus</strong></p>

$ printf -- '- > - ok\n  > - ok2\n' | carve lint
(no finding)
$ printf -- '- >  - a\n  > - b\n' | carve lint
<stdin>:2:5: warning uneven-list-indent This marker stands left of every open list and continues the list above it. Align it with the markers of that list.
```

## Time on 128 KB

Least CPU time in ms of 16 runs in 4 processes, `f9cad27c0` (before all three fixes) against this branch.

| Input | Before | After |
| --- | ---: | ---: |
| `Fixer::fix`, pairs between spaces | 634 | 632 |
| `Fixer::fix`, half of the pairs inside words | 705 | 937 |
| `Carve::lint`, lists in quotes in items | 1179 | 1034 |
| `Carve::lint`, lists in quotes | 918 | 910 |
| `Carve::parseWithLayout`, lists in quotes in items | 336 | 359 |

- **Pairs inside words are slower.** The fixer lints its own output, and the unchanged linter of the base needs 599 ms for `x{*a*}y` against 363 ms for the wrong `x*a*y`. Without the two lint runs, no added time is left.
- The runs of `parseWithLayout` spread from 336 to 603 ms, so its difference is within the noise.
- 8873: `carve lint` of a table include with a 126 KB file with a bad quote takes 1.88 s before and 1.94 s after at best of 4 runs, 2.07 s and 2.08 s on average.

## Did not match the task

- The second row of the time table: that fix is slower on such input, for the reason given there.

## Open

- A comment on the marker line, as in `- > %% c`, still has no `markerColumn`. C2-L-045 gives it the column of the quote mark. Nothing reads it and the issue does not name it, so it is unchanged.
- `quote-fence-ends-the-quote-above` does not report `> - > - a` above `>   ::: >`. The base does not either.
- Not run: PHP 8.4 or later.

DONE
