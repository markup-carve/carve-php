# Cloud report: carve-php writer (7973, 8031, 7925, 8935)

Base: `origin/cloud/b2-php-writer~2` (`2947586b1`). Branch: `cloud/b7-php-writer`.

## Result per issue

| Issue | On the base | Now |
|---|---|---|
| 7973 | already fixed | tests added, no source change |
| 8031 | bug confirmed | fixed |
| 7925 | cases 1, 2 and 3 already fixed; case 4 open | test added for case 1; case 4 left open, see below |
| 8935 | bug confirmed | fixed with a narrower rule than the issue text, see below |

### 7973

Both inputs of the issue already give the expected source on the base. New: `tests/Writer/PairHoldsItsMark7973Test.php`.

All 42 allow entries of `carve-php#7973` in `tests/sweep-corpus/allow.json` of the spec are unnecessary (list at the end).

### 8031

`src/Writer/LiveTree.php`: once a marker that holds only a CR is reported as lost, a code span that comes from the texts of
two items counts as text, so its first backtick is escaped. New: `tests/Writer/EmptyMarkerPair8031Test.php`.

### 7925

- Case 1 (comment as the first child of a table): reported on the base, at the table when alone (pinned by CC-9371) and at the
  comment when the table loses something else (pinned by CC-9422 and CC-9423). "At its own path" is not met when alone,
  because CC-9371 pins the path of the table. New test in `tests/Writer/TableLossPaths7925Test.php`.
- Case 2 (blank at the end of a comment) and case 3 (line feed in `alt`): fixed on the base, tests exist there.
- Case 4 (second write differs): **open**. The clause cases of 0.2.4 pin first writes that a second write changes: CC-9422
  pins `{class="a b"}`, CC-9423 the leading blank, CC-9362 the shortest spelling of a text. Of 94 pinned table writes with a
  loss, 27 change on the second write. The spec has to change first.

### 8935

New `src/Writer/DeclaredExtensions.php`, called by `Carve::write()` and `Carve::writeWithDiagnostics()`. The list gives one
`field-unspellable` at `/extensions` when it holds an extension that nothing in the tree uses. `Carve::write()` now throws
`CarveWriteError` for such a tree, as for any other loss. No report comes for a declaration

- that a block or inline extension of the tree uses (a parse declares only those, so a parsed tree never reports its list),
- that `data` of the root or of a node uses (that `data` has its own report),
- of a standard name (`carve.source`, `carve.style`, `carve.annotation`, `carve.identity`).

**This differs from the issue text.** The issue wants the entry for every list that is not empty. About 30 clause cases of 0.2.4
have such a list, `diagnosticsComplete: true` and no entry for it. CC-8780 is the second example of the issue (list plus
`data`) and pins only `/data/x.y`. The rule above is the widest one I found that keeps all of them. If the maintainer wants
the literal rule, those cases must change in the spec first.

## Existing tests with a changed expectation

11 test classes declare `x.y`, `a.b` or `carve.wiki` in every tree, also where the tree does not use it. Those rows now expect the
additional `/extensions` entry (C2-W-117 and the Expected of 8935). No row, input or other expected entry was removed. The
condition stands in `tests/Support/UnusedExtensionList.php`.

BlankLead8831, CopiedCitation7996, ExtensionFieldLosses7904, HeadingLeadBreaks7997, HeadingSplitLineEnd8958, LiveText8861,
LossBesideComparison, MarksAroundNothing7899, NestedSmallCaps8006, SmallCapsContent8612, SourcedExtensionReports7994.

In HeadingSplitLineEnd8958 the helper that shortens paths also changed, since it cut `/extensions` to an empty string. In
MarksAroundNothing7899 the check that each entry is `structure-unspellable` allows `field-unspellable` at `/extensions` only.

## Reproduction

7973, `Carve::format()`, same output on the base and now:

```
"/*a // b*/\n" -> "{/*a // b*/}\n"
"{/#taga/b/} and{/italic*bold*/}\n" -> "/#taga\\/b/ and{/italic*bold*/}\n"
```

8031, `Carve::formatWithDiagnostics()` of the issue input and of a neighbor that must not change, base:

```
"- \r\n- `a\n- b`\n" ["structure-unspellable /children/0/children/0/children/0/children/0"] code spans on reading back: 1
"- a\n- \r\n- `a\n- b`\n" ["structure-unspellable /children/0/children/1/children/0/children/0"] code spans on reading back: 0
```

Now:

```
"- \r\n- \\`a\n- b`\n" ["structure-unspellable /children/0/children/0/children/0/children/0"] code spans on reading back: 0
"- a\n- \r\n- `a\n- b`\n" ["structure-unspellable /children/0/children/1/children/0/children/0"] code spans on reading back: 0
```

8935, `Carve::writeWithDiagnostics()` of the tree with a list, an empty list, a list and `data`, and no list, base:

```
list "hi\n" 
empty "hi\n" 
data "hi\n" field-unspellable /data/org.example.notes Carve source cannot spell the data/org.example.notes field of a document node here
none "hi\n"
```

Now:

```
list "hi\n" field-unspellable /extensions Carve source cannot spell the extensions field of a document node here
empty "hi\n" 
data "hi\n" field-unspellable /data/org.example.notes Carve source cannot spell the data/org.example.notes field of a document node here
none "hi\n"
```

## Tests and checks

| Check | Result |
|---|---|
| New tests | 7973: 2 tests; 8031: 12 inputs; 7925: 1 test; 8935: 11 tests; all pass |
| `phpunit` on each file of `tests/Writer`, `ProseMirror`, `Json`, `Extension` (692 files, 14,689 tests) | 11 files failed on the first run, only for the `/extensions` entry; all 11 pass after the change above. The other files were not run again after it |
| `phpunit` on each other test file but `tests/Performance` (960 files, 42,591 tests) | 109 failures in 5 import files, the same ones on the base |
| `tests/Performance` | 1 test, skipped by itself |
| Sweep replay, 71,447 `format` and `import` rows | 64 rows differ, byte for byte the same outputs as on the base; none is an entry of 7973 |
| Parsed trees with extensions on (2,999 sources of the clause cases) | 140 have a list, 0 would be reported |
| `phpstan` (whole project) | 43 errors, the same count on the base, none in a changed file |
| `phpcs` on the changed files | no errors |
| `php scripts/check-complexity.php` | 0 functions over 15 |
| `php scripts/check-type-ratchet.php` | passes, no count above the baseline |
| `php scripts/check-internal-types.php` | passes |

The phpstan errors are in `HtmlParser.php`, `HtmlImageTableTokens.php`, `WideTags.php` (this PHP 8.3 has no `Dom\HTMLDocument`) and
`Width.php`.

Import tests that fail here and on the untouched base: `ImportFixturesTest` (89), `DjotAttributeKeys6557Test` (8),
`GfmControlUrl7212Test` (5), `SharedImportCauses7831Test` (4), `GfmImportBatch6PortTest` (3).

Of the 64 sweep rows, one is allowed (`import/generated/6201/djot-966f5bdb9b25`, carve#8922). The other 63 are not on the allow
list and differ on the untouched base too. I did not look into them.

## Time on a 128 KB input

Median of 5 runs in milliseconds, two rounds each.

| Call | Base | Now |
|---|---|---|
| `formatWithDiagnostics` | 1358, 1626 | 1325, 1325 |
| `formatWithDiagnostics` with a lost CR marker | 7434, 7532 | 6828, 7669 |
| `writeWithDiagnostics` | 1427, 1086 | 1084, 1134 |
| `writeWithDiagnostics` with an unused list | 1215, 1063 | 1144, 1190 |

The rounds of one version differ by up to 30 percent, so this shows no slowdown beyond the noise, but it cannot exclude a small one.

## What did not match the task

- 7973 needed no fix.
- Three cases of 7925 are fixed on the base, not two.
- 8935: the Expected contradicts pinned clause cases of 0.2.4 (above).
- 8031: carve-js main reports each item behind the marker as well. I followed the Expected (one loss).

## Open

- 7925 case 4 needs a decision in the spec.
- 7925: with two `table_foot` groups given as an array to the internal writer, a comment in front of the rows is still reported
  only at the table. The public decoder refuses such a tree (`table-group-order`).
- 8031: in a fuzz run, 5 inputs still pair marks of two items without a report (140 before). They mix backtick runs of different
  lengths or inline footnotes, for example ```` - \r\r\n- /*`\n- ``**\n- b``\n- `\n ````.
- Outside carve-php: the spec example, carve-js and carve-rs parts of 8935.
- 8935: the internal `Writer` class and the ProseMirror and HTML paths that call it do not report the list; only the two public
  write calls do.

## Changelog lines

- 8031: The writer escapes a backtick in an item behind a marker of only a CR, so that it no longer pairs with one in the next item.
- 8935: `Carve::writeWithDiagnostics()` reports the extension list of a supplied document that nothing in the tree uses, and
  `Carve::write()` throws on it.
- 7973, 7925: tests only, no line needed.

## Allow entries of 7973 that become unnecessary

- `format/pack/combined-01.json/combined-019f835434c1`
- `format/pack/combined-01.json/combined-1e3f35dc5ebd`
- `format/pack/combined-01.json/combined-299d39fcebf9`
- `format/pack/combined-01.json/combined-354766bd29ad`
- `format/pack/combined-01.json/combined-3deea907fc57`
- `format/pack/combined-01.json/combined-3fc15d206cc9`
- `format/pack/combined-01.json/combined-3ff2b214e167`
- `format/pack/combined-01.json/combined-43678a0264bc`
- `format/pack/combined-01.json/combined-598326128be0`
- `format/pack/combined-01.json/combined-5bf356891d5b`
- `format/pack/combined-01.json/combined-6c5748594f32`
- `format/pack/combined-01.json/combined-7d0d251dd7e8`
- `format/pack/combined-01.json/combined-ac1cc76002a8`
- `format/pack/combined-01.json/combined-b069d8331ebf`
- `format/pack/combined-01.json/combined-bbdf44fe5acb`
- `format/pack/combined-01.json/combined-c11250cd363d`
- `format/pack/combined-01.json/combined-cfdbd6625008`
- `format/pack/combined-01.json/combined-dd1e05bb696c`
- `format/pack/combined-01.json/combined-ebcfcbcb60a9`
- `format/pack/combined-01.json/combined-f934bb3862d9`
- `format/pack/guards-01.json/guards-dbc14918b265`
- `import/pack/combined-01.json/combined-019f835434c1/rendered-html`
- `import/pack/combined-01.json/combined-1e3f35dc5ebd/rendered-html`
- `import/pack/combined-01.json/combined-299d39fcebf9/rendered-html`
- `import/pack/combined-01.json/combined-354766bd29ad/rendered-html`
- `import/pack/combined-01.json/combined-3deea907fc57/rendered-html`
- `import/pack/combined-01.json/combined-3fc15d206cc9/rendered-html`
- `import/pack/combined-01.json/combined-3ff2b214e167/rendered-html`
- `import/pack/combined-01.json/combined-43678a0264bc/rendered-html`
- `import/pack/combined-01.json/combined-598326128be0/rendered-html`
- `import/pack/combined-01.json/combined-5bf356891d5b/rendered-html`
- `import/pack/combined-01.json/combined-6c5748594f32/rendered-html`
- `import/pack/combined-01.json/combined-7d0d251dd7e8/rendered-html`
- `import/pack/combined-01.json/combined-ac1cc76002a8/rendered-html`
- `import/pack/combined-01.json/combined-b069d8331ebf/rendered-html`
- `import/pack/combined-01.json/combined-bbdf44fe5acb/rendered-html`
- `import/pack/combined-01.json/combined-c11250cd363d/rendered-html`
- `import/pack/combined-01.json/combined-cfdbd6625008/rendered-html`
- `import/pack/combined-01.json/combined-dd1e05bb696c/rendered-html`
- `import/pack/combined-01.json/combined-ebcfcbcb60a9/rendered-html`
- `import/pack/combined-01.json/combined-f934bb3862d9/rendered-html`
- `import/pack/guards-01.json/guards-dbc14918b265/rendered-html`

DONE
