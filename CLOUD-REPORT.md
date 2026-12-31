# Cloud report: CLI batch

Base: `fix/cli-held-024-batch`, rebased onto `origin/main` at `f9cad27` (24 commits kept). On top are three fix commits, one per issue. `CHANGELOG.md` is not touched.

## Conflicts in the rebase

All come from the main commit "Refuse a report path that leads to an input or the output" (`ReportPaths`), against the branch commits that move path handling into `FilePath`.

1. `src/Cli/CommandOutput.php`, `validateOutputCombination()`, in "read every input before the output is opened": both kept. `ReportPaths::check()` runs first, so the messages of main stay. The `FilePath` loop of the branch runs after it.
2. `src/Cli/ImportCommand.php`, `main()`, in the same commit: the branch's `ErrorOutput` with `try/finally`, and main's checks of the inputs and the folder inside it.
3. `src/Cli/ImportCommand.php`, `main()` and `validatePaths()`, in "settle file identity in one place": main's own comparison of the parent folders gives way to `FilePath::collidesWith()`, which does the same. `ReportPaths` stays.
4. The same two places in "keep every waiting diagnostic on a full disk": `validatePaths()` takes the folder and the files. The order is: refuse stream wrappers, then `ReportPaths::check()` and `checkFolder()`, then `collidesWith()`.

`ReportPaths` and `FilePath` now both follow links. They could be merged later; that is not done here.

## What changed

- **8046**: `ReportJson` writes U+FFFD (`JSON_INVALID_UTF8_SUBSTITUTE`). It covers `--report-losses`, `--report-includes`, `lint --json` and `migration-report.json`. The directory import also refused two different names that are not UTF-8 as one output; it now tells them apart.
- **8049**: `FilePath::writable()` turns a path that names an open stream of the process (`/dev/stdout`, `/dev/fd/N`, `/proc/self/fd/N`, or a link to one) into `php://fd/N`. `--output` and both report flags use it. Cause: PHP resolves the links before it opens a path, and the link of a pipe leads to no path.
- **8053**: the branch already read `file://` paths. `fmt` still resolved an include root, so `fmt none/../in.crv` ended with "include root is unavailable". `fmt` now resolves none.

Changelog lines:

- `--report-losses`, `--report-includes`, `lint --json` and folder import accept a file name that is not UTF-8. The report has U+FFFD for the invalid bytes.
- `--output /dev/stdout` and report paths such as `/dev/stderr` work when the stream is a pipe, and append where the shell appends.
- `fmt` reads a `file://` path and no longer fails with "include root is unavailable".

## carve-js 0.2.5 (npm `@markup-carve/carve`)

- 8049: `-o /dev/stdout` and `-o /dev/fd/1` work with a pipe. With `>> log`, carve-js empties the log first. carve-php did that too and now appends, because the issue asks for the same result as without `-o`.
- 8053: carve-js accepts no `file://` path. `fmt` and `render` both end with `carve[input-unreadable]: file:///...: Error: ENOENT` and status 2, a message about the path itself. carve-php accepts the path in both.
- 8046: carve-js cannot open such a file at all (`input-unreadable`, status 2).

## Tests

- `vendor/bin/phpunit --filter Cli`: 1432 tests, 23511 assertions, 1 skipped, no failure. This holds the tests that the branch adds under `tests/Cli`.
- New or changed: `ReportFileNameTest` 10, `OpenStreamPathTest` 14, `FormatIncludeRootTest` 7, all pass. Before the fixes, all 10 failed on main, 13 of 14 failed on the rebased branch, and 4 of 7 failed on main (2 of 7 on the rebased branch).
- `tests/PublicApi`, `tests/Include`, `tests/Diagnostics`, `tests/Html`: 2277 tests, pass.
- `tests/Import`: 4509 tests, 20 failures. The same 20 fail on `origin/main` here (`DjotAttributeKeys6557Test`, `GfmControlUrl7212Test`, `GfmImportBatch6PortTest`, `SharedImportCauses7831Test`). The cause was not looked into.
- `phpcs`: clean. `check-complexity`, `check-internal-types`, `generate-tables --check`: pass.
- `phpstan`: 43 errors, the same 43 as on `origin/main`, none in `src/Cli`. This machine has PHP 8.3; CI runs phpstan on 8.5. Many of the errors are about `Dom\` classes that 8.3 lacks.

Not run: the rest of the test suite, the fuzzer, the phpstan runs at level max, PHP 8.2 and 8.5, Windows and macOS.

## Time on 128 KB

"Before" is the rebased branch without the three fixes. Wall time in ms, median of 5:

| Command | Before | After |
|---|---|---|
| `fmt in.crv -o out` | 1105 | 1070 |
| `render in.crv -o out --report-losses r.json` | 237 | 233 |
| `import --from html in.html -o out --report-losses r.json` | 842 | 851 |
| `import --from gfm --directory docs -o od` | 2164 | 2029 |

`fmt in.crv` was 1068 before and 1238 after in that run. A second run with 15 rounds of CPU time gave 1018 on main, 1030 before and 1034 after (minimum 976, 1000, 985), so the first gap was noise.

## Repro

```sh
cd "$(mktemp -d)"; C="php $1/bin/carve"
f=$(printf 'caf\351.html'); printf '<p>A</p>' > "$f"; printf 'hi\n' > in.crv; mkdir docs; printf 'x\n' > "docs/$(printf 'caf\351').md"
echo '# 8046'; $C import --from html "$f" --report-losses report.json 2>&1 | head -2; echo "status ${PIPESTATUS[0]}"; cat report.json
$C import --from gfm --directory docs -o out >/dev/null 2>&1; echo "folder status $?"
echo '# 8049'; $C render in.crv -o /dev/stdout 2>&1 | cat; echo "status ${PIPESTATUS[0]}"
echo '# 8053'; $C fmt "file://$PWD/in.crv"; echo "status $?"; $C fmt none/../in.crv; echo "status $?"
```

Run as `bash repro.sh CHECKOUT`. On `origin/main`:

```text
# 8046
A
PHP Fatal error:  Uncaught JsonException: Malformed UTF-8 characters, possibly incorrectly encoded in src/Cli/ImportLossReport.php:44
status 255
cat: report.json: No such file or directory
folder status 255
# 8049
carve[output-unwritable]: /dev/stdout: cannot be written
status 2
# 8053
carve[usage]: include root is unavailable
status 2
carve[usage]: include root is unavailable
status 2
```

On this branch:

```text
# 8046
A
status 0
{"files":[{"file":"caf�.html","diagnostics":[],"suppressed":0}]}
folder status 0
# 8049
<p>hi</p>
status 0
# 8053
hi
status 0
hi
status 0
```

## Points that did not match the task

- 8046: the branch had settled this differently. A name that is not UTF-8 was `output-unwritable` with status 2, and `ReportFileNameTest` asserted that. "Expected" in the issue asks for status 0 and U+FFFD, so the expectations of that test are rewritten.
- 8046: "each invalid byte is U+FFFD" is not exact for the flag that the issue names. PHP writes one U+FFFD for a cut-off sequence of several bytes. The flag was followed.
- 8053: the example `file:///x.crv` gives the include root message only where the file exists. Without the file, main already said `cannot be read`. On main `render` refused an existing `file://` path in the same way as `fmt`.
- The spec repository's tag is `0.2.4`, not `v0.2.4`.

## Still open

- Reading an input through a pipe path fails as well: `printf 'x\n' | carve render /dev/stdin` ends with `input-unreadable`. carve-js reads it. No issue in this task covers it, so it is unchanged.
- `render` and `lint` still say "include root is unavailable" for `none/../in.crv`, where the folder `none` is missing.
- carve-rs was not checked.

DONE
