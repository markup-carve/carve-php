# Report: metadata blocks in the Markdown export, and strict import losses

Base: `origin/cloud/base-php` (1b65bbdbf). Spec: C2-T-086 with CC-9615 to CC-9621 on `main` of markup-carve/carve.

## What changed

1. **Keep the source line, fidelity and confidence of a strict import loss.** `HtmlImporter::strict()` now copies `sourceLine`, `fidelity` and `confidence`. It also copies `includedBy`, which it dropped too.
2. **Report the metadata blocks the Markdown export leaves out** (8932, C2-T-086).
   - Only the first child of the document is the frontmatter of the file. A later block never moves to the top.
   - Every other block, those of included files too, gives one `markdown-metadata-dropped` entry: `warning`, `render-loss`, with the range from its attribute lines on. `strictLosses` fails on it, and `allowLosses` and `--allow-loss` take the code.
   - The code is in `ExportLossCode`, `tests/PublicApi/public-surface.json` and `docs/README.md`, as in the commit for C2-T-084. That commit changed no generated table, and `generate-tables.php --check` is current.
   - CC-9618 expects the severity `error` on standard error. The exports printed `warning` under strict losses, unlike the HTML render. By C2-H-130 the losses of a refused export are errors now, in `CarveExportError` and on the command line. This holds for the plain-text and ANSI exports and for every loss code, since they share that code.
3. **Record the Markdown exports that report a later metadata block.** 69 recorded digests in `tests/fixtures/engine-oracle` changed (23 inputs in 3 forms). This is a commit of its own, since the full run found it after the first push. The metadata commit alone fails 3 tests that this one fixes.

### Why the recorded digests may change

C2-T-086 decides them. All 2923 corpus inputs were exported on the base and on the branch, parsed, decoded and stripped. 26 inputs differ in each form, 3 of them without a record. In each, the output is the base output, or that output without a block that had moved to the top. The other diagnostics are equal, and the new entries equal the number of later metadata blocks. No other digest was touched.

## Changelog lines

- The Markdown export reports each metadata block that is not the leading frontmatter as `markdown-metadata-dropped` and no longer moves a later block to the top.
- Under `strictLosses` the losses of a Markdown, plain-text or ANSI export have the severity `error`, as those of an HTML render.
- Import losses keep their source line, fidelity and confidence under `strictLosses`.

## Repro

`a.crv` is the first input of the issue, `b.crv` the same without the frontmatter on line 1.

```text
$ carve render --to markdown --strict-losses a.crv
carve[render-loss]: a.crv: 1 render losses under --strict-losses
a.crv:7:1: error markdown-metadata-dropped Dropped a metadata block that is not the leading frontmatter in Markdown
status 1
$ carve render --to markdown --strict-losses b.crv
carve[render-loss]: b.crv: 1 render losses under --strict-losses
b.crv:3:1: error markdown-metadata-dropped Dropped a metadata block that is not the leading frontmatter in Markdown
status 1
$ carve render --to markdown b.crv
Text.

More.
b.crv:3:1: warning markdown-metadata-dropped Dropped a metadata block that is not the leading frontmatter in Markdown
status 0
```

On the base both strict runs ended with status 0 and no report, and `b.crv` got `a: b` as frontmatter.

## Tests

- New: `tests/Export/MarkdownMetadataBlocks8932Test.php` (13 tests, 101 assertions) and `tests/Import/StrictLossFieldsTest.php` (4 tests, 8 assertions). The export cases and all 4 import cases failed before the fix. The case of frontmatter alone and the profile case hold on the base too.
- The seven spec cases CC-9615 to CC-9621, read from the spec clone: 7 of 7 pass; on the base only CC-9619 does.
- All test files of Export, Cli, Import, PublicApi, Conformance, Diagnostics and Preservation: 22693 tests, 112 failures. 109 are the failures of the base below. The other 3 were the recorded digests; they pass after the third commit.
- Html, Render, Extension, Include, Snippet, Parity, the test files directly in `tests`, and the export digest tests again: 273 files, 6526 tests, no failure.
- phpcs on the changed files: clean. `check-complexity.php`: 0 functions over 15. `check-internal-types.php`: clean.
- phpstan: 44 errors, the same list as on the base, in 5 files this branch does not touch.
- `check-type-ratchet.php` fails on the base and on the branch with the same counts: `files_over_800_lines` is 9, the baseline has 8. No count rose.

Not run: the test directories not named here (Writer, Block, Inline, Lint and others), and PHP versions other than 8.3.

### Failures of the untouched base (109, not worked on)

- `Conformance\ImportFixturesTest::testFixture`: 89
- `Import\DjotAttributeKeys6557Test::testKey`: 8
- `Import\GfmControlUrl7212Test::testAdjacentAndNestedForms`: 1
- `Import\GfmControlUrl7212Test::testControlSchemesTailsAndContexts`: 1
- `Import\GfmControlUrl7212Test::testLinkLabelTailAndHostRules`: 1
- `Import\GfmControlUrl7212Test::testRuledPointyAutolink`: 1
- `Import\GfmControlUrl7212Test::testTableColumnShiftAndSiblingBlocks`: 1
- `Import\GfmImportBatch6PortTest::testATaskBoxBeforeOnlyAFormFeedStaysATask`: 1
- `Import\GfmImportBatch6PortTest::testATrailingFormFeedIsKept`: 1
- `Import\GfmImportBatch6PortTest::testATrailingFormFeedIsKeptAfterEveryInline`: 1
- `Import\SharedImportCauses7831Test::testSource`: 4

## Time on 128 KB

Best of 12 exports or 2 imports, three alternating runs, base and branch:

| Input | Base | Branch |
|---|---|---|
| Markdown export, frontmatter, text and lists | 114.5 to 115.7 ms | 114.3 to 114.7 ms |
| Markdown export, about 4,400 later metadata blocks | 22.6 to 23.2 ms | 30.0 to 30.6 ms |
| GFM import under strict losses | 2820 to 3030 ms | 2801 to 3423 ms |

The second input is slower by about 7 ms. The base recorded no loss there; the branch records one for each block and builds the pointers of the record. An export without such a block pays nothing.

## What did not match the task

- There is only one Markdown export path left, the typed one. The array class `Export\Exporter` still has a `finish()`, but nothing in `src` or `tests` calls it, so it was not changed.
- The pinned spec of this repository (0.2.4) does not hold C2-T-086 yet, so the tests carry the cases themselves.
- The environment asked for other commit trailers; the messages have none, as the task says.

## Open

- **Profiles.** A metadata block outside the profile (`comment`, `minimal`) is still reported once as `profile-construct-degraded`, by C2-H-129 and C2-H-165. C2-T-086 asks for `markdown-metadata-dropped` on each block left out and does not name profiles. The spec should say which code wins.
- **First child not on line 1.** The clause names the first child of the document. A `---yaml` block behind blank lines only is that first child, so it becomes the frontmatter of the file. The ruling says "line 1". The clause was followed.

DONE
