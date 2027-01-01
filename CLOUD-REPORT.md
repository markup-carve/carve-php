# Report: four rulings for carve-php

Base: `origin/main` at 1f47b70fe. Branch: `cloud/b37-php-rul`. The spec pin is unchanged.

## What changed

| Commit | Point | Clause |
|---|---|---|
| Refuse a report over a file that an include reads | carve#9003 | C2-T-015 |
| Open a straight quote behind an equals sign before punctuation | carve#8989 | C2-I-104 |
| Limit nested extension renderer calls to 256 | carve-rs#6478 | C2-X-092 |
| Resolve GitHub anchors across files in a folder import | carve#8832 | outside the spec (C2-T-003), last comment of the ticket |
| no commit | carve-php#8051 | does not reproduce |

1. **Report over an included file.** `src/Cli/IncludedFiles.php` collects the files the includes of an input read, and `ReportPaths` compares them as it compares inputs. The run stops at that input, before its product, and writes no report. This runs only with a report flag and `{{` in the source.
2. **Quote behind `=`.** One condition in `QuoteRule::opens()`. The parser, `smartTypographyTree`, the writer, `fmt`, the importers and the upgrade check all use that class, so nothing else changed. Behind `:` nothing changes.
3. **Renderer limit.** `RenderLog` counts the open renderer calls for both render paths. The call that would be number 257 is not made: its node writes the fallback and `extension-renderer-failed` is reported.
4. **GitHub anchors.** `FragmentTargets` holds the order of the last comment, and both the single-file and the folder import use it. The folder import reads the targets of a file only when a link with a fragment names it. Also fixed here: two headings whose anchors become equal after Unicode normalization. The first one keeps its anchor.

## Changelog lines

- A report path that leads to a file an include reads is refused with the category `usage`, and the file stays.
- A straight quote behind `=` opens before punctuation: `path="./data"`.
- At most 256 extension renderer calls nest; the next one writes its fallback and reports `extension-renderer-failed`.
- `carve import --from gfm` resolves the GitHub anchor of a repeated heading across the files of a folder, and the anchor wins over an equal id that no author wrote.

## Repro

Input files as in the tickets, run through `bin/carve`.

Before:

```text
$ carve render main.crv --report-includes child.crv
<p>Main</p>
<p>Child text</p>
status 0
$ head -c 60 child.crv
{"files":[{"file":"main.crv","dependencies":[{"path":"child.
$ carve render q.crv
<p>The default is path=”./data”, ext=”.crv” and sep=”,”.</p>
$ carve import --from gfm --directory src --output dst; cat dst/a.crv dst/b.crv
[a](#X) [b](#X-2)
[c](a.crv#X) [d](a.md#x-1)
```

After:

```text
$ carve render main.crv --report-includes child.crv
carve[usage]: --report-includes names an included file: child.crv
status 2
$ head -c 60 child.crv
Child text
$ carve render q.crv
<p>The default is path=“./data”, ext=“.crv” and sep=“,”.</p>
$ carve import --from gfm --directory src --output dst; cat dst/a.crv dst/b.crv
[a](#X) [b](#X-2)
[c](a.crv#X) [d](a.crv#X-2)
```

(The heading lines of `dst/a.crv` are left out above.)

A renderer that returns its own node, process with `memory_limit=128M`:

| Content | Before | After |
|---|---|---|
| the bare node | about 17,000 calls, then a fatal "Allowed memory size exhausted" | 256 calls, 1 loss, 12 MB, 0.01 s |
| in a block quote | about 10,000 calls, same fatal error | 256 calls, 1 loss, 14 MB, 0.02 s |
| inline, in strong | about 10,000 calls, same fatal error | 256 calls, 1 loss, 14 MB, 0.02 s |

The process ran out of memory, not of stack, and the host could not catch it. Without a memory limit it had not returned after 30 s and used about 12 GB.

## Tests

New or extended, all green on the branch:

| File | Tests | Assertions |
|---|---:|---:|
| `tests/Cli/ReportOverIncludeTest.php` (CC-9653, CC-9654, CC-9658) | 22 | 522 |
| `tests/Inline/QuoteBehindEqualsTest.php` (CC-9655, CC-9656, 1,000 generated documents) | 25 | 2,122 |
| `tests/Extension/NestedRendererCallsTest.php` | 6 | 129 |
| `tests/Cli/DirectoryImportTest.php` | 31 | 259 |
| `tests/Import/GfmHeadingAnchors8811Test.php` | 35 | 36 |
| `tests/Import/ReferenceFragmentsTest.php` | 9 | 16 |

Each point has tests that fail on the base. For point 3 the test process itself dies there from memory exhaustion.

### Expectations that changed

- C2-I-104: `QuoteBehindColon8728Test`, the quote of `b="` before `,` now opens.
- Order of carve#8832 (the anchor wins over an id no author wrote, and comes before a match by case):
  - `GfmHeadingAnchors8811Test`: "an id of the document" and "ids that differ in case only".
  - `Port01HeadingFragmentsTest`: `#fn1` now names the heading `# Fn1`, not the note; the test is renamed. The ambiguous case is now tested with `#fOO`, since `#foo` is an anchor.
  - `ReferenceFragmentsTest`: the same two causes. One test is renamed, and the old ambiguous row uses `#fOO`.
  - Four shared fixtures of the pin: `test-gfm-581639aa77`, `test-gfm-b965d7c558`, `test-gfm-87b18e89ef`, `ticket-carve-8811-own-id`. The pinned files are unchanged; the new results stand in the existing `CORRECTED` table of `ImportFixturesTest` and are still compared in full. The spec repository needs the same change.
- `tests/PublicApi/type-ratchet-baseline.json`: static methods 2554 to 2553. The ratchet requires a lower value to be recorded.

### Checks that ran (PHP 8.3.6)

- `tests/Import`, `tests/Cli`, `tests/Inline`, `tests/Extension`, `tests/Conformance`, `tests/Include`, `tests/Lint` and `tests/PublicApi` on the final code: 109 failures, every one also on the base: 89 `ImportFixturesTest`, 8 `DjotAttributeKeys6557Test`, 5 `GfmControlUrl7212Test`, 4 `SharedImportCauses7831Test`, 3 `GfmImportBatch6PortTest`.
- The full suite (four shards) ran once, before the last three small edits: the fixture and test expectations above, a typed attribute access and an import order. It showed those 109 and six more; the six are the expectations listed above and pass now. The full suite did not run again after those edits.
- phpcs on all changed files, complexity, internal types, generated tables, API reference, type ratchet: clean.
- PHPStan: 43 errors, the same as on the base. PHPStan max: 75 errors, the same as on the base. None is in a changed file.
- Fuzz `options-check` and `smoke`: exit 0. Smoke lists one `fmt-refused` find (seed 20261121, soup 38), the same as on the base.
- Writer gates (tokens, lines, random; all four shards): 0 failures.
- Consumer smoke and `TablesDriftTest` against the pinned commit: green.

Not run: PHP 8.2, 8.4 and 8.5 (the container has 8.3 only), the lowest dependency set, the separate libxml HTML4 job.

### Generated quotes

5,000 documents with quotes behind `=` and `:`. `fmt` and `write` of the parsed tree kept the HTML in every one, before and after. In a second set of 5,000, `smartTypographyTree` was compared with the parser: one difference, in the hyphen run `'----><=:`, not in a quote. Documents with an escaped quote were left out of that set, because my helper dropped the escape.

### Spec repository, before and after

1,322 `.crv` and `.md` files: HTML, formatted source and lint report, plus the GFM import with its diagnostics for the 1,310 `.md` files. `lint --upgrade` over all `.crv` files, and one folder import of all `.md` files with its migration report. **No difference.**

## Time (best of several runs, ms)

128 KB each. Runs vary by 5 to 10 percent, and some single runs by more.

| Case | Before | After |
|---|---:|---:|
| render, ordinary text | 57 | 58 |
| `fmt`, ordinary text | 378 | 375 |
| GFM import, ordinary text | 683 | 691 |
| render, quotes behind `=` and `:` repeated | 113 | 112 |
| `fmt`, the same | 872 | 813 |
| GFM import, repeated headings and anchors | 1,082 | 1,027 |
| CLI render | 115 | 113 |
| CLI render with `--report-losses` | 115 | 112 |
| CLI render with an include, no report flag | 109 | 110 |
| CLI render with an include and `--report-includes` | 155 | 190 |
| folder import, no link with a fragment | 919 | 926 |
| folder import, link to an anchor in the 128 KB file | 1,036 | 1,049 |
| render, 2,500 extension siblings | 20 | 20 |

An include together with a report flag costs one more parse. A folder import also takes longer where a large file holds links that now resolve, because that file is written again. Two such cases went from 1,991 to 2,475 ms and from 2,515 to 3,242 ms. Where the base rewrites the file too (a link to `#part-one`), both take the same time: 2,749 ms before, 2,606 ms after.

## Points that did not match

- **carve-php#8051 does not reproduce.** On the base, `carve render good.crv inc.crv -o out` already gives `<p><strong>good</strong></p>` and `<p>SEC</p>`. `OutputFile` holds all products back until the end of the run. Nothing changed.
- `carve import --directory` takes `--from gfm` only, so there is no `--from markdown --directory` here whose result could be kept.
- The measured renderer crash is memory exhaustion, not the stack overflow the ticket describes for carve-rs.
- A parallel spec branch held a case (CC-9660) that expects no output for an input before the refused one. I followed the diff of the task: CC-9654 expects that product.
- I found no quote rule of its own in the upgrade tool; `lint --upgrade` printed nothing for the four quote samples I tried.

## Still open

- A renderer that returns its own node twice still grows exponentially below the limit. C2-X-092 does not count siblings.
- A heading hidden by raw HTML, such as an open `<template>`: the single-file import rewrites a link to it, as the pinned import behavior for an open comment requires, while the folder import reports it as unresolved. The ticket does not decide this.
- The report of a folder import names a link inside its own file with the fragment the import wrote, not the one of the Markdown source. That was so before.
- A tree given with `--from-ast` opens no include files, so the report check does not apply there.

DONE
