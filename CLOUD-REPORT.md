# Report: b9-php-br

Base: `origin/cloud/base-php9` (`6eee7eee3`). Spec text and fixtures: `cloud/b8-spec` of `markup-carve/carve` (`18b3306`). The vendored `spec/` is unchanged.

## What changed

- `src/Import/Elements.php`: `codeValue()` takes the text a `<br>` reads as. It walks an explicit stack instead of calling itself, and reports in the same document order as before.
- `src/Import/BlockReaderFigures.php`: in `<pre>`, with or without `<code>`, a `<br>` at any depth is one line feed (C2-M-030). A `<br>` at the very end adds no empty line. Nothing is reported.
- `src/Import/InlineReader.php`: in a code span a `<br>` is one space (C2-M-022, C2-M-045).
- A `<br>` inside a raw element that `rawHtml` keeps as text in code follows the same rule ("at any depth").

## Changelog line

- HTML import: a `<br>` in `<pre>` is a line feed and a `<br>` in a code span is a space (C2-M-030, C2-M-022); the lines were joined without a report.

## Tests

New: `tests/Import/CodeLineBreak9018Test.php` (22 tests) with `tests/fixtures/import/html-code-line-break.json`, a copy of all twelve cases of the cause `html-code-line-break`: the eleven that failed and the control `ticket-carve-9018-last`. All twelve match in tree, source and losses. Before the fix, 18 of the 22 tests failed and one stopped on a wrong call in the test itself, since corrected.

Expectations that changed, both decided by C2-M-022. They are set in `CORRECTED` of `tests/Conformance/ImportFixturesTest.php`, because the pinned spec still has the old result:

| Fixture | Comes from | Old | New |
|---|---|---|---|
| `test-html-8484e8b355` | `html_br_attributes_7250` | code value `cd` | `c d` |
| `test-html-a3482dcc8f` | `html_import_5335` | the code span with only a `<br>` gave no line | a line with a code span of one space |

No other test changed. `HtmlBreakAttributes7250Test` did not pin the joined text and passes as it was.

PHP 8.3.6, with `-d pcov.enabled=0 -d memory_limit=3G`:

| Command | Base | Branch |
|---|---|---|
| `phpunit tests/Import` | 4572 tests, 20 failures, 788 skipped | 4594 tests, the same 20 failures, 788 skipped |
| `phpunit tests/PublicApi` | 431 tests, ok | 431 tests, ok |
| `phpunit` on `ImportFixturesTest` and `ImportClauseCasesTest` | 89 failures | 8600 tests, the same 89 failures, 506 skipped |
| `phpcs`, whole repository | not run | ok |
| `phpstan analyze` (`src/`) | 43 lines of errors | the same, none in a changed file |
| `phpstan analyze -c tests/PublicApi/phpstan-max.neon` | 75 lines of errors | the same, none in a changed file |
| `check-complexity.php` | not run | ok, 0 functions over 15 |
| `check-internal-types.php` | not run | ok |
| `check-type-ratchet.php` | not run | ok |
| `import-fixture-ratchet.py` | not run | ok, none added |

On the branch, `tests/Import` ran as three processes over all its files. "The same failures" compares the names of the failing tests.

After those runs only the array layout of the two corrected fixtures and the limit of one time check changed. The new test, the two fixtures and `phpcs` were run again after that and pass.

Not run: the rest of the test suite, other PHP versions, and the HTML5 parser of PHP 8.4 (this container has the libxml fallback).

## Time

Best of 9 imports, two runs of each:

| Input | Base | Branch |
|---|---|---|
| Ordinary HTML (300 sections) | 159.9 / 167.2 ms | 158.0 / 158.5 ms |
| 8192 lines in `<pre>`, each with `<br>` (about 128 KB) | 39.5 / 39.2 ms | 45.1 / 44.4 ms |
| The same text with line feeds | 6.5 / 6.4 ms | 6.5 / 6.4 ms |

The `<br>` form takes about 7 times as long as line feeds. Of the 38 ms between them, 33 ms were there on the base, where the lines were still joined; I did not profile them. The change adds about 5 ms. Growth is linear: a test compares 1000 and 8000 lines. A second test holds the `<br>` form below 20 times the line feed form; that limit is wide so that a loaded machine does not fail it. 20,000 nested `<b>` around a `<br>` in `<pre>` import correctly.

## Repro

````console
$ printf '<pre>a<br>b</pre>\n' | php bin/carve import --from html -
```
a
b
```
$ echo $?
0
$ printf '<p>x <code>a<br>b</code> y</p>' | php bin/carve import --from html -
x `a b` y
````

The first command printed `ab` on one line on the base, also with status 0.

## Points of the task that did not match

- The cause lists twelve entries, not eleven. Eleven failed; the twelfth is a control that already passed.
- The task expects about 109 failing import tests on the base. Here it is 20 in `tests/Import` and 89 in the two conformance classes, 109 together.
- "Not longer by more than a small constant" holds as a constant factor of about 7, not as equal time.
- `spec/` is a plain directory in this repository, not a submodule.

## Still open

- When the spec pin moves to the new text, remove the two entries from `CORRECTED`.
- Left as they are, since no clause decides them: a `<br>` in a math node, two `<code>` children in one `<pre>` (the first is kept), and a loss hint for a `<br>` in a code span (nothing is reported).

DONE
