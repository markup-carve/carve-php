# Cloud report: b3-php-export

Base: `origin/cloud/b1-php-export~1` (7fc9c5e91), its three commits kept. Both issues existed on the base and are fixed.

## What changed

**8934, `Leave abbreviation definitions out of the Markdown export`**

- The Markdown export writes no abbreviation definition (C2-T-084). A definition is used when a written `<abbr>` for its key
  carries its expansion. Any other definition is reported as `markdown-abbreviation-dropped`: a warning in the `render-loss`
  channel with the range of the definition, so `strictLosses` fails.
- The loss stands in the record where the definition stands (C2-H-205). It is recorded there, and the end of the export takes
  back those of the used definitions.
- New public enum case `ExportLossCode::MarkdownAbbreviationDropped`, so `allowLosses` and `--allow-loss` take the code.
- The export builds only the loss entries that `maxLosses` keeps and counts the others. The result is the same. This keeps
  a document with thousands of unused definitions fast.
- `docs/README.md` names the code, the rule and the cost for Markdown that is read back into Carve.

**8936, `Write a tab in a cell of an ANSI table as one space`**

- Each tab in a cell becomes one space, before the column widths are counted. This covers text, code spans, math, styled text
  and header cells. A run of two tabs in a code span becomes two spaces.
- Tabs outside a table and in the plain-text export stay.

## Changed expectations, all decided by C2-T-084

- `TypedExportResolveTest`: three expected outputs lose their definition lines.
- `DerivedTextBudgetExportTest`: for CC-590 and CC-1475, Markdown also reports the definitions whose uses all stand past the
  budget. Plain text and ANSI are unchanged.
- `engine-oracle/TypedMarkdownExportTest` (39 digests, one full output) and `engine-oracle/TypedExportResolveTest` (68
  digests). A script checked each digest first: the old one was that of the base output, the new output is the base output
  without its definition lines, and all other losses are equal. No other entry was touched.
- `public-surface.json`: the new enum case.

## Tests

New: `MarkdownAbbreviationDefinitions8934Test` (15 tests, 89 assertions) and `AnsiTableCellTab8936Test` (8 tests, 14
assertions). With the source of the base, 22 of the 23 fail. The other one
pins that a tab outside a table stays.

| Run | Result |
| --- | --- |
| `phpunit tests/Export`, in four parts | 678 tests, 72,000 assertions, green |
| `phpunit tests/PublicApi` | 431 tests, 12,518 assertions, green |
| `phpunit tests/Cli tests/Preservation` | 1,257 tests, 9,774 assertions, green |
| `phpunit tests/Conformance tests/ClauseCasesTest.php` | 15,275 tests, 516 skipped by the suite, 89 failures, all on the base too |
| 142 other test files that name an export or a loss option | 4,287 tests, 1 skipped by the suite, 7 failures, all on the base too |
| CC-9610 to CC-9614, read from `cloud/b1-spec` | 5 of 5 pass: output, code, position, severity, channel |
| `phpstan analyze` | exit 1, with the same errors as on the base |
| `phpcs`, whole repository | exit 0 |
| `check-type-ratchet.php`, `check-complexity.php`, `check-internal-types.php`, `api-reference.php --check` | exit 0 |

The 96 failures are in `ImportFixturesTest`, `SharedImportCauses7831Test` and `GfmImportBatch6PortTest`. The same 96 tests fail
on the base in this container. They are importer tests, and this change does not touch the importers.

Not run: the rest of the suite, other PHP versions than 8.3.6, the two extra phpstan runs of CI with their own configuration.

## Time

User CPU in ms, best of 40 exports of a parsed tree, base and branch in turn, best of 4 rounds (ANSI: 6).

| Input | Size | Base | Branch |
| --- | --- | --- | --- |
| Markdown, 9,000 uses of one definition | 131,045 bytes | 83.1 | 83.4 |
| Markdown, 4,300 unused definitions | 116,103 bytes | 2.2 | 2.7 |
| Markdown, no definition | 131,070 bytes | 47.5 | 44.6 |
| ANSI, table with tabs in text and code | 131,051 bytes | 24.8 | 26.8 |
| ANSI, table without tabs | 131,051 bytes | 27.0 | 27.4 |

The machine was noisy: single rows moved by several ms between rounds. The replacement of tabs itself takes 0.2 ms for 14,000
cells, so the ANSI difference is noise. The row with 4,300 unused definitions is 0.5 ms slower: the base reported nothing
there, and the branch now records 4,300 losses.

## Repro

```sh
printf '*[CPU]: central processing unit\n\nCPU\n' | bin/carve render --to markdown -
printf '*[CPU]: central processing unit\n\nx\n' | bin/carve render --to markdown --strict-losses -; echo "status $?"
printf '| a\tb | c |\n| abcdefgh | z |\n' | bin/carve render --to ansi --no-color - | sed 's/\t/→/g'
printf '| `a\tb` | c |\n| abcdefgh | z |\n' | bin/carve render --to ansi --no-color - | sed 's/\t/→/g'
```

Output on the branch (standard error included):

```text
<abbr title="central processing unit">CPU</abbr>
carve[render-loss]: rendering lost content
<stdin>:1:1: warning markdown-abbreviation-dropped Dropped an abbreviation definition that nothing uses in Markdown
status 1
┌──────────┬───┐
│ a b      │ c │
│ abcdefgh │ z │
└──────────┴───┘
┌──────────┬───┐
│ a b      │ c │
│ abcdefgh │ z │
└──────────┴───┘
```

On the base, the first two commands also write the line `*[CPU]: central processing unit`, the second ends with status 0, and
both tables hold the tab (`│ a→b      │ c │`).

## Changelog lines

- The Markdown export leaves out abbreviation definitions, since Markdown has none, and reports one that no use carries as `markdown-abbreviation-dropped` (markup-carve/carve#8934).
- The ANSI export writes a tab in a table cell as one space, so the borders line up (markup-carve/carve#8936).

## Points of the task that did not match

- The pinned spec of this repository (0.2.4) does not hold C2-T-084 yet, and neither does `main` of the spec. The clause and its
  cases were read from `cloud/b1-spec`. The pin was not moved, so `ClauseCasesTest` does not run CC-9610 to CC-9614 yet; the new
  test holds copies of them.
- carve-js had no branch with this change when it was checked, so the bytes follow the Expected sections and the cases only.
  The message text of the new loss is this engine's own and may differ from carve-js.
- The branch was pushed early, and the 8934 commit was then amended once to keep one commit per issue.

## Still open

- Under the profiles `comment` and `minimal`, an unused definition gives no loss. An existing test requires that
  (`ProfilePlainPortTest::testUnusedAbbreviationDefinitionIsSilentWithoutLoss`), and C2-T-084 does not mention profiles.
- A registered extension exporter that throws away its fallback text can drop the only `<abbr>` of a definition. The definition
  still counts as used, and no loss is reported.

DONE
