# Small writer and Djot import fixes

Base: `origin/main` at `dc1549270`. Spec: `markup-carve/carve` main at `e627c85`. carve-js main at `e05c01c`, built locally for comparison. PHP 8.3.6.

All five cases were still open on the base.

## What changed

| Case | Commit subject | Cause |
| --- | --- | --- |
| carve 8935 | Writer: report the extension list beside the data that its declaration names | `data` counted as a use of a declaration, so the list was not lost. Only an extension node counts now, also for `data` on a node. |
| carve 8922 | Djot import: keep a footnote definition in place behind an empty math | The delimiters `\(\)` and `\[\]` of an empty math span counted as text, so the dropped paragraph moved the definition. |
| carve 8995 | Writer: keep merged attribute lines where a block takes its authored source | The authored-source fallback (C2-W-088) was the reason. It took the whole block, with its attribute lines. Now only the content is taken and the merged line stays (C2-W-047). |
| carve 9006 | Writer: leave a brace behind a code span bare where no attribute block forms | In a span whose later sibling has more than one line, a brace behind a host was escaped without a check. The read-back decides now. |
| carve 9008 | Writer: report the glyph of a quote or sign beside its changed kind | Only the first changed field was reported. |

One more commit, "Tests: expect the extension list beside the data of a node", belongs to the first row. It was found by the full test run.

## Changelog lines

- Writer: a declared extension whose `data` is lost is reported at `/extensions` too.
- Djot import: a footnote definition stays in place behind a paragraph that holds only an empty math.
- `carve fmt`: several attribute lines are merged into one also where the block keeps its authored text.
- `carve fmt`: no needless backslash before a brace behind a code span or link when a later code span covers more than one line.
- Writer: a quote, dash or arrow that reads back as another kind is reported with every changed field (`kind`, `source`, `glyph`).

## Repro

The seven cases of `C2-W-167.json`, as case, source and reported paths:

```
base                                          branch
CC-9622 "hi\n" /extensions                    same
CC-9623 "hi\n" /extensions                    same
CC-9624 "hi\n" /data/org.example.notes        "hi\n" /extensions, /data/org.example.notes
CC-9625 ":spoiler[a]\n" -                     same
CC-9626 ":spoiler[a]\n" -                     same
CC-9627 ":spoiler[a]\n" /extensions           same
CC-9628 "hi\n" -                              same
```

`php -d pcov.enabled=0 vendor/bin/phpunit tests/Writer/ExtensionListLoss8935Test.php` runs them from `tests/fixtures/c2-w-167-cases.json`.

`bin/carve import --from djot` on the input of 8922 (base: `[^1]: one` behind `last`):

```
x

a[^1]

p

[^1]: one

last
```

`bin/carve fmt` on the input of 8995 (base: `{x1}` and `{data-x=1}` on two lines):

```
{x1 data-x=1}
+ ^[a\][\]\]`]`[^][]\][b](u)[^][]\
```

`bin/carve fmt` on the input of 9006 (base: ``/`a`\{` ``):

```
/`a`{`
> > > > > > > > > > > > > > > > > > > > > > > > > > > > > > > > > > > >`-}/
```

`Carve::formatWithDiagnostics()` on the input of 9008 (base: without `/glyph`):

```
field-unspellable /children/0/children/22/kind
field-unspellable /children/0/children/22/glyph
field-unspellable /children/0/children/23/value
```

## Tests

- New or extended: `ExtensionListLoss8935Test`, `DjotNotePlacement7576Test`, `AuthoredAttributeLinesTest` (6), `BraceBehindHostTest` (8), `QuoteGlyphLoss9008Test` (4). The new cases of all five fixes fail on the old source, checked after the fix for 8935 and 9008.
- Full suite in four shards (`scripts/ci-test-shard.php`, pcov off, memory limit 1G): 57,751 tests, 109 failures, 1,387 skipped. The same 109 tests fail on the base in this container: `ImportFixturesTest` 89, `DjotAttributeKeys6557Test` 8, `GfmControlUrl7212Test` 5, `SharedImportCauses7831Test` 4, `GfmImportBatch6PortTest` 3. All are import tests; PHP 8.3 has no `Dom\HTMLDocument`. No other test fails.
- phpcs on the changed files: clean. phpstan (repository config, level 9) on the nine changed files in `src/`: no errors. The config does not cover `tests/`.
- `check-complexity.php` 0 over the limit, `check-internal-types.php`, `check-type-ratchet.php`, `generate-tables.php --check` and `check-ledger-refs.mjs`: pass.
- `writer-gates.php lines 2` (all four shards) and `random 3000 1` (four shards): exit 0. `tokens 3` and the full `random 20000` were not run.
- 24,000 random inputs, base against branch: the source differs for 29, the reports alone for 10. All 29 parse to the tree of their input, none loses idempotence, and no report is new other than a `glyph` or `source` beside a `kind`.
- Spec repository, every `.crv` and `.md` file (1,322): HTML, formatted source with its reports, and lint output are identical before and after. No difference to explain. The `.md` files were read as Carve source, not through the Markdown import.

### Changed expectations

- C2-W-167 (named by the task through CC-9624): two rows of `ExtensionListLoss8935Test`, one of `HiddenLosses7689Test`, and the pinned cases CC-8780 and CC-8782. The pin is spec 0.2.4, which does not hold C2-W-167 yet, and CI compares the vendored data with the pin. So the fixtures are untouched, and `WriterClauseCasesTest` adds the `/extensions` entry for these two ids. Spec main states the same entry. The pin move fails these two cases until the list `LOST_EXTENSION_LIST` is emptied.
- C2-W-117 with C2-A-098 (the kind gives the glyph and the source): `SmartNeighborNodesTest`, `AttributeQuotes8757Test`, `WriterReadbackTest` and `EscapesBesideLosses8916Test` listed only `kind`. They now list each changed field. carve-js reports the same fields.

## Time

128 KB inputs, best of three, base and branch run side by side, so small differences are noise.

| Input | Base | Branch |
| --- | --- | --- |
| fmt, spec docs | 377 ms | 379 ms |
| fmt, mixed ordinary text | 514 ms | 509 ms |
| fmt, 8995 repeated | 3059 ms | 3369 ms |
| fmt, 9006 repeated | 171 ms | 169 ms |
| fmt, 9008 repeated | 2029 ms | 1970 ms |
| Djot import, mixed ordinary text | 2507 ms | 1879 ms |
| Djot import, 8922 repeated | 2210 ms | 2062 ms |
| write, supplied tree with list and data | 438 ms | 439 ms |

## Points that did not match the task

- 8922: an empty math is only possible at the end of a paragraph. In ``*$``* `` Djot reads a code run that holds the `*`, so that paragraph stays, as before.
- 9008: dashes and arrows had the same gap, so they are fixed with the quotes. An apostrophe and a right single quote have the same glyph, so there only `kind` is reported.
- 9008: carve-js lists `kind`, `glyph`, `source` for a dash; carve-php lists `kind`, `source`, `glyph`, the order of its node. C2-W-158 does not order the fields of one node. For quotes the order is the same in both.
- The issue text of 9008 shows `glyph` before `kind`; carve-js main now gives `kind` first.

## Still open

- C2-W-167 also makes the list a loss where a node of the extension is written as its fallback. carve-php does not report that yet. 33 cases of spec main wait for it: CC-8368, 8376, 8419, 8561, 8562, 8563, 8566, 8568, 8604, 8638, 8639, 8656, 8659, 8700, 8701, 8725, 8726, 8727, 8854, 8856, 9275, 9292, 9320, 9321, 9322, 9323, 9324, 9325, 9326, 9331, 9339, 9342 and 9437. The pinned 0.2.4 versions of these cases expect no such entry, so this belongs with the pin move.
- The 12 cases in `KNOWN_FAIL` of `WriterClauseCasesTest` are unchanged.
- The carve-rs half of 8922 and carve-rs in general were not checked.

DONE
