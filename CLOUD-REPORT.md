# Report: five CLI, import and JSON fixes

Base: `main` at `dd6b020`. `main` moved to `32b0eca` during the work; the branch merges into it without conflicts (see "Merge with the new main").

## What changed

| Point | Commit | Result |
|---|---|---|
| 1. Note on escaped raw HTML | `a4bcad4` | One line on standard error per run, status 0, same standard output |
| 2. Full standard output | `3d1fd56` | Status 2 and one line on standard error |
| 3. `/dev/stdin` | `5714089` | Reads like `-` |
| 4. `serialize_precision=17` | `2e82f2d` | All 999 tested widths decode; 715 were refused |
| 5. Notices in `JsonPark.php` | `062ac36` | Input found; no notice any more |

1. The renderer records that it escaped raw HTML while it writes, so nothing is parsed twice. New: `src/Html/RenderFacts.php` and `src/Html/Typed/DiagnosedRender.php` (its body moved from `Carve`).
2. New: `src/Cli/StandardOutput.php`. Used by every command except `git`.
3. PHP cannot open the pipe behind `/dev/stdin`, so the CLI now reads the open stream. `/dev/fd/0`, `/proc/self/fd/0`, `file:///dev/stdin` and symbolic links to them work too.
4. `TreeNumbers::shortest()` shortens only the floats that the reader would refuse, after `json_encode()`. It does not use `ini_set()`, which hosts may disable, and does nothing at the PHP default of -1.
5. Input: a tree text of 1 MB or more while the temporary folder is full or missing. No text was lost before; PHP only printed a notice or warning.

## Repro

`raw.crv` is the example of issue 8872, `w.crv` is `{widths=0.3}` above `| a |`, `128.md` and `big.md` are generated Markdown. PHP notices are shortened.

Before (base):

```text
$ carve render raw.crv >/dev/null                     (nothing on standard error)
$ carve render raw.crv >/dev/full; echo $?            PHP Notice: fwrite(): Write of 94 bytes failed with errno=28 ...   0
$ carve ast raw.crv >/dev/full; echo $?               PHP Notice: fwrite(): Write of 823 bytes failed with errno=28 ...  0
$ carve import --from markdown 128.md >/dev/full; echo $?   PHP Notice: fwrite(): Write of 125989 bytes failed ...      0
$ printf 'x' | php bin/carve render /dev/stdin        carve[input-unreadable]: /dev/stdin: cannot be read                2
$ php -d serialize_precision=17 bin/carve ast w.crv > w.json; carve render --from-ast w.json
carve[ast-json-invalid]: number at /children/0/columns/0/width
$ php -d sys_temp_dir=/nonexistent bin/carve import --from markdown big.md >/dev/null
Warning: SplFileObject::fwrite(): Unable to create temporary file ... src/Import/JsonPark.php on line 37
```

After:

```text
$ carve render raw.crv >/dev/null
carve: raw HTML escaped; pass --raw-html to allow it
$ carve render --raw-html raw.crv >/dev/null          (nothing on standard error)
$ carve render raw.crv >/dev/full; echo $?
carve[output-unwritable]: standard output: cannot be written
2
$ carve ast raw.crv >/dev/full; echo $?               the same line and 2
$ carve import --from markdown 128.md >/dev/full; echo $?   the same line and 2
$ printf 'x' | php bin/carve render /dev/stdin; echo $?
<p>x</p>
0
$ php -d serialize_precision=17 bin/carve ast w.crv > w.json; carve render --from-ast w.json
<table>
  <colgroup>
    <col style="width: 0.3%;">
...
$ php -d sys_temp_dir=/nonexistent bin/carve import --from markdown big.md >/dev/null
(nothing on standard error)
```

## Tests

PHP 8.3.6. Each new test failed on the base first.

| New test | Tests / assertions | On the base |
|---|---|---|
| `tests/Cli/RawHtmlNote8872Test.php` | 28 / 65 | 18 failures |
| `tests/Cli/FullStandardOutputTest.php` | 25 / 50 | 23 failures |
| `tests/Cli/StandardInputPathTest.php` | 14 / 77 | 13 failures |
| `tests/Json/LongFloatPrecisionTest.php` | 5 / 1010 | 3 errors, 1 failure |
| `tests/Import/JsonParkTempFolderTest.php` | 1 / 2 | 1 failure |

No existing test, fixture, snapshot or baseline was changed.

Suite without `tests/Performance`: 57,299 tests, 109 failures. All 109 also fail on the untouched base in this container:

| Class | Failures |
|---|---|
| `Conformance\ImportFixturesTest` | 89 |
| `DjotAttributeKeys6557Test` | 8 |
| `GfmControlUrl7212Test` | 5 |
| `SharedImportCauses7831Test` | 4 |
| `GfmImportBatch6PortTest` | 3 |

Gates:

- phpcs on the changed files: no violations.
- phpstan: 43 findings, the same 43 as on the base. 42 are unknown `Dom\...` classes, which PHP 8.3 does not have.
- `check-complexity.php`: 0 functions over 15. `check-type-ratchet.php`: passes, no count above the baseline. `check-internal-types.php` and `generate-tables.php --check`: pass.

### Merge with the new main

Merged locally with `32b0eca`, not pushed. No conflicts. On the merged code:

- `tests/Cli` 1488 tests (1 skipped, 2 warnings), `tests/Json` 2429, `tests/ReversiblePatch` 59, `tests/Export` 680, `tests/PublicApi` 431, `tests/Html` 1428, `tests/Render` 1135 and the JsonPark test: no failures.
- phpcs, complexity and type ratchet pass. phpstan and the other import tests were not run on the merged code.

## Time on 128 KB

CPU time per process, base and branch run in turn. Median, with the minimum in brackets, in ms.

| Command | Runs | Base | Branch |
|---|---|---|---|
| `render` | 11 | 184.4 (172.4) | 188.4 (173.4) |
| `carve FILE` (cold path) | 25 | 177.9 (172.0) | 182.9 (170.8) |
| `render --source-lines` | 25 | 212.9 (203.6) | 215.5 (204.4) |
| `render`, tables with widths | 11 | 250.3 (237.8) | 255.4 (240.9) |
| `ast` | 31 | 518.9 (443.7) | 494.2 (418.7) |
| `fmt` | 25 | 1098.1 (993.1) | 1104.7 (975.4) |
| `import --from markdown` | 7 | 2217.3 (2041.6) | 2266.4 (2047.7) |

The minimums differ by at most 1.3 percent, apart from `ast`, where the branch was lower. The medians of the branch are up to 3 percent higher in six of seven rows. The machine is noisy: shorter or earlier runs of `ast` (11 runs) and `fmt` (15 runs) showed the branch 11 and 17 percent slower at the median, which the longer runs did not repeat. So no slowdown is shown, but one of a few percent cannot be ruled out. Encoding under a precision of 17, where the new step does real work, was not timed.

## What did not match the task

- Point 2: `carve fmt` did not handle a full device either. It ended with 0 and a PHP notice, as did `flatten`, `merge`, `--help` and `--version`. All of them are fixed.
- Point 2: the spec row for `output-unwritable` names files and reports, not standard output. The code and wording follow the existing `standard error: cannot be written`.
- Point 4: the branch `fix/render-export-after-024` did not fix it. It had a fix and reverted it. The new `main`, which holds that work, still refuses the width 0.3. So it is fixed here.
- Issue 8872 covers carve-rs too; only carve-php was done.

## Behavior to know in review

- `carve render big.crv | head -1` can now end with 2 and one line on standard error. Before it ended with 0 and a PHP notice.
- The note also counts raw HTML in included files. From reading its code, carve-js looks only at the main source; this was not run.
- The profiles `minimal`, `article` and `comment` turn raw HTML into text with a warning of their own, so the note does not appear there. It also does not appear when `--strict-losses` refuses the output.
- If a later file of the run fails, the failure line comes first and the note after it.
- `carve fmt --write /dev/stdin` is refused, as for `-` (C2-T-016).

## Still open

- `carve git diff` on a full device is unchanged. A failing status there would make Git report a dead driver when a pager closes early; the spec does not decide this.
- `carve render <(echo hi)` still fails with `/dev/fd/63: cannot be read`, as on the base. The task did not ask for it.
- Not run: `tests/Performance`, CI, any PHP version other than 8.3.6.

## Changelog lines

- CLI: `carve render` prints one line on standard error when it escaped raw HTML; the line names `--raw-html`.
- CLI: a command whose standard output cannot be written, such as on a full device, ends with status 2 and one `output-unwritable` line.
- CLI: `/dev/stdin` and other paths that lead to standard input read like `-`.
- JSON: tree JSON written under `serialize_precision=17` can be read back for every column width.
- Import: no PHP notice when a large document is imported while the temporary folder is full or missing.

DONE
