# Generated edge cases: report

Base: `origin/main` at `044222dde`. Branch: `cloud/b11-php-gen`. Numbers are the comment numbers of the task text.
The reference engine is a local build of carve-js 0.2.5. carve-rs was not run.

Not every case is fixed: about half of the list is still open (see "Still open").

## What changed

| Comment | Change | Changelog line |
|---|---|---|
| 4 | `ReferenceAttrs` keeps the definition language beside a `lang` that is no tag, also with an own `lang` key | HTML import keeps the language of a link definition beside a `lang` that is no language tag. |
| 107.1 | The numeric key is read as text | HTML import keeps a collapsed reference beside a definition with a numeric key. |
| 41 | A denied autolink becomes its text | Markdown and GFM import drop an autolink with a denied scheme and keep its text. |
| 45 | An open comment in raw HTML no longer hides headings | GFM import finds headings behind an unclosed comment in raw HTML. |
| 70 | A tab ends the marker as a space does | Djot import reads `#` and a tab as a heading. |
| 27 | The end of the output is trimmed without U+000B | Markdown export keeps a vertical tab at the end of a block. |
| 17, 74 | References of unused snippets count for note keys and write no link definition | Markdown export leaves out link definitions that only an unused snippet uses, and skips note numbers used in one. |
| 94, one cause with 82 | New read-back check of whole blocks (`StandingHosts`) | The writer reports no paragraph or heading that reads back beside a lost one. |
| 35, 61, 63, 15, 23 | New read-back check of texts (`StandingTexts`) | The writer reports no text that reads back, and a lost node once. |
| 93 | The report names the metadata | The writer reports lost metadata of an empty text, not the heading around it. |
| 84 first part | Blocks that read as nothing are skipped in the comparison | The writer reports every lost break behind a block that reads back as nothing. |
| 37, 42, 77, 79, 84 second part, 95 | A text keeps its escapes when it only loses a CR or a blank | The writer keeps the escapes of a text that loses a carriage return, a line break or a blank. |
| 67 | `key` is read before `href` | The writer escapes a text that reads as a definition with the target of a lost one. |
| 12 | The format of a raw block is checked beside its value | The writer reports the format of a raw block beside its value. |
| 58 | No report for the document where all blocks read back | The writer reports no document whose blocks read back. |
| 48 | Includes are taken in document order | `--roundtrip` reports expanded includes in document order. |
| 49 | The report does not depend on a renderer | `--roundtrip` reports an expanded include inside a container with a renderer. |
| 50 | The shift is reported in front of the render | `heading-shift-above-6` stands in front of the losses of the render. |
| 31 | Snippet definitions are checked as the other definitions are | A snippet definition outside the profile is reported, in HTML and in the exports. |
| 53 | `sourceFormat` is the given format | The report of a folder import names the format given with `--from`. |
| 56 | Own reasons for these destinations, no entry for an empty one | The report of a folder import gives the reason for a destination outside the folder or with a broken encoding. |
| 57 | Letters stay letters | A folder import writes a respelled fragment without percent encoding. |
| 5 | Only the fragment of a snippet definition writes its template | A diff with `roundtrip` writes each snippet definition once. |
| 87 | `Name::Plantuml` writes `role="img"` and `aria-label` (C2-X-071) | The `plantuml` extension writes the role and the label of the diagram. |

There is one commit for each cause. Later commits correct four of them: a report of a blank that went missing (35), the
copy of all lines in the Djot fix (70), the type ratchet, and the place of the filter for the diff (5). They were not
squashed, because the branch was already pushed.

### Writer cases, source and reports before and after

Each cell is the source as a JSON string, then the reports.

| Comment | Base | Branch |
|---|---|---|
| 3 (one report only, still open) | `` "a^\\[\\[\\^[n\\](y)](/u)]\n" ; structure-unspellable /children/0/children/1, field-unspellable /children/0/children/1/children/0/children/0/value, structure-unspellable /children/0/children/1/children/0/children/1 `` | `` "a^\\[\\[\\^[n\\](y)](/u)]\n" ; structure-unspellable /children/0/children/1, structure-unspellable /children/0/children/1/children/0/children/1 `` |
| 23 | `` "> ::: \|\n> c \\\n%% y\n> :::\n" ; field-unspellable /children/0/children/0/children/0/children/0/lang, structure-unspellable /children/0/children/0/children/0/children/1, field-unspellable /children/0/children/0/children/0/children/2/value `` | `` "> ::: \|\n> c \\\n%% y\n> :::\n" ; field-unspellable /children/0/children/0/children/0/children/0/lang, structure-unspellable /children/0/children/0/children/0/children/1 `` |
| 12 | `` "```=a b\nx\n```\n" ; field-unspellable /children/0/value `` | `` "```=a b\nx\n```\n" ; field-unspellable /children/0/value, field-unspellable /children/0/format `` |
| 15 autolink | `` "p <https://a.b/\r\nc>\n" ; field-unspellable /children/0/value, structure-unspellable /children/0/children/1 `` | `` "p <https://a.b/\r\nc>\n" ; structure-unspellable /children/0/children/1 `` |
| 15 symbol | `` "p :a\r\nb:\n" ; field-unspellable /children/0/value, structure-unspellable /children/0/children/1 `` | `` "p :a\r\nb:\n" ; structure-unspellable /children/0/children/1 `` |
| 35 | `` "*x*\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/0/children/0/value `` | `` "*x*\n" ; structure-unspellable /children/0/children/0 `` |
| 37 | `` "\n\\> q\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/1/value `` | `` "\n\\> q\n" ; structure-unspellable /children/0/children/0 `` |
| 37 hard break | `` "a\\\n\n\\# h\n" ; structure-unspellable /children/0/children/2, field-unspellable /children/0/children/3/value `` | `` "a\\\n\n\\# h\n" ; structure-unspellable /children/0/children/2 `` |
| 42 | `` "a\n\n\\- i\n" ; structure-unspellable /children/0/children/2, field-unspellable /children/0/children/3/value `` | `` "a\n\n\\- i\n" ; structure-unspellable /children/0/children/2 `` |
| 58 | `` "\\\|`a \|x\|\nz`\n" ; structure-unspellable , field-unspellable /children/0/children/1/value `` | `` "\\\|`a \|x\|\nz`\n" ; field-unspellable /children/0/children/1/value `` |
| 61 | `` "> z\n>\n>\n>\n> y\n>\n>\n>\n> > z\n" ; structure-unspellable /children/0/children/1/children/0, structure-unspellable /children/0/children/2, structure-unspellable /children/0/children/3/children/0 `` | `` "> z\n>\n>\n>\n> y\n>\n>\n>\n> > z\n" ; structure-unspellable /children/0/children/1/children/0, structure-unspellable /children/0/children/3/children/0 `` |
| 63 | `` "::: \|\n{_$`c d``c  d`_}\n:::\n" ; field-unspellable /children/0/children/0/children/0/children/0/value, structure-unspellable /children/0/children/0/children/0/children/1, field-unspellable /children/0/children/0/children/0/children/1/value `` | `` "::: \|\n{_$`c d``c  d`_}\n:::\n" ; field-unspellable /children/0/children/0/children/0/children/0/value, structure-unspellable /children/0/children/0/children/0/children/1 `` |
| 67 | `` "[n]]: /n\n\na\n\n[b]: /n\n" ; structure-unspellable /children/0, field-unspellable /children/1/children/0/value `` | `` "[n]]: /n\n\na\n\n\\[b]: /n\n" ; structure-unspellable /children/0, field-unspellable /children/1/children/0/value `` |
| 77 | `` "\| a \|\n^  \\[a][k]\n\n[k]: /u\n" ; structure-unspellable /children/0/caption/children/0/children/0, field-unspellable /children/0/caption/children/0/children/1/value `` | `` "\| a \|\n^  \\[a]\\[k]\n\n[k]: /u\n" ; structure-unspellable /children/0/caption/children/0/children/0, field-unspellable /children/0/caption/children/0/children/1/value `` |
| 79 | `` "x\n\| a \|\r\n" ; field-unspellable /children/0/children/2/value `` | `` "x\n\\\| a \|\r\n" ; field-unspellable /children/0/children/2/value `` |
| 84 first | `` "\n\n\n\\[z](u)\r\n" ; field-unspellable /children/1/children/0/value `` | `` "\n\n\n\\[z](u)\r\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/1/children/0/value, structure-unspellable /children/1/children/1 `` |
| 84 second | `` "\n\| t \|\r\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/1/value `` | `` "\n\\\| t \|\r\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/1/value `` |
| 84 heading | `` "\r\n== h\r\n" ; field-unspellable /children/0/children/0/value, field-unspellable /children/0/children/2/value `` | `` "\r\n\\== h\r\n" ; field-unspellable /children/0/children/0/value, field-unspellable /children/0/children/2/value `` |
| 93 | `` "== a\n" ; structure-unspellable /children/0 `` | `` "== a\n" ; field-unspellable /children/0/children/0/metadata `` |
| 94 | `` "a %% x:kbd[ %% y]\n\na %% c`c`\n" ; field-unspellable /children/0/children/1/value, structure-unspellable /children/0/children/2, structure-unspellable /children/0/children/2/children/0, structure-unspellable /children/1, field-unspellable /children/1/children/1/value, structure-unspellable /children/1/children/2 `` | `` "a %% x:kbd[ %% y]\n\na %% c`c`\n" ; field-unspellable /children/0/children/1/value, structure-unspellable /children/0/children/2, structure-unspellable /children/0/children/2/children/0, field-unspellable /children/1/children/1/value, structure-unspellable /children/1/children/2 `` |
| 95 | `` " [text][nope][![i][ref]][ref]\n\n[ref]: u\n\n[two]: u\n" ; field-unspellable /children/0/children/0/value `` | `` "\\[text]\\[nope][![i][ref]][ref]\n\n[ref]: u\n\n[two]: u\n" ; field-unspellable /children/0/children/0/value `` |
| 95 without the link behind it | `` "\n\n\nb\n\n\\[z](u)\r\\\"\na\r\n" ; structure-unspellable /children/0, structure-unspellable /children/1/children/1, field-unspellable /children/2/children/3/value `` | `` "\n\n\nb\n\n\\[z](u)\r\\\"\na\r\n" ; structure-unspellable /children/0/children/0, structure-unspellable /children/1/children/1, field-unspellable /children/2/children/3/value `` |

In 95 both texts get their backslashes, but the reported blank at the start of the line is not written. carve-js writes it.
The output does not change with the next `fmt`.

## Changed expectations

| Test | Change | Rule |
|---|---|---|
| `HiddenLosses7689Test`, `LoneCrBodies8954Test` | the metadata is named, not the block | comment 93, C2-W-117, C2-W-124 |
| `VanishedBlockReportsTest`, "escaped text and a CR in one block behind two losses" | `/children/0` is now `/children/0/children/0` | comment 84, C2-W-124 |
| `ReadonlyRoundtripIncludeTest/engine.json` | order of one row turned around | comment 48, C2-H-205 |
| `TypedRenderLossesTest/outputs.json`, 10 digests | only the order of the reports | comment 50, C2-H-205, C2-H-208 |
| `TypedExportResolveTest/outputs.json`, 100 digests, and the test | one new `snippet_definition` entry each | comment 31, C2-H-163, C2-H-129 |
| `CopyLossOrder7855Test` (3 rows), `ReadonlyRenderReachTest`, `RefusedSnippetUseTest`, `TypedProfileRenderTest` | the same new entry | comment 31 |
| `PlantumlAttributesTest` (5 rows) | role and label | C2-X-071 |

For the recorded digests the full outputs of both versions were compared; they differ only as the table says.

## Tests

`php -d pcov.enabled=0 -d memory_limit=3G vendor/bin/phpunit`, PHP 8.3.6, by folder. Each failing test was run again on the base.

| Folders | Result |
|---|---|
| Writer, Conformance, Import, Cli and the files in `tests/` | 32,023 tests, 109 failures, all 109 also on the base (this PHP has no `Dom\HTMLDocument`) |
| Ast, Block, Build, Cli, Diagnostics, Export, Extension, Generated, Html, Include, Inline, Json, Layout, Lint, Merge, PHPStan, Parity, Preservation, ProseMirror, PublicApi, Render, Resolve, ReversiblePatch, Schema, Snippet | 1 failure (`FragmentDefinitionsTest`), caused by the first version of the fix for 5 and corrected |
| Html, Extension, PublicApi, Include after that correction | 4,358 tests, no failure |
| Performance | its one test is skipped |

After the last full run only the diff renderer, `Name::Plantuml` and their tests changed.

New and changed tests, with the same files on the base:

| File | Branch | Base |
|---|---|---|
| `tests/Writer/GeneratedLosses7806Test.php` | 19 pass | 19 of 19 fail |
| `tests/Html/GeneratedReports7806Test.php` | 8 pass | 7 of 8 fail |
| `tests/Export/GeneratedMarkdown7806Test.php` | 5 pass | 4 of 5 fail |
| `tests/Import/GeneratedImport7806Test.php` | 11 pass | 9 of 11 fail |
| `tests/Cli/DirectoryImportTest.php` | 20 pass | 3 of 20 fail |
| `tests/Extension/PlantumlAttributesTest.php` | 8 pass | 5 of 8 fail |

The rows that pass on the base guard the neighboring behavior.

Checks: `phpcs` on the whole repository is clean. `phpstan` on the changed files reports 129 entries, the same 129 as on the base.
`check-complexity`, `check-internal-types`, `check-type-ratchet`, `api-reference --check`, `generate-tables --check`,
`check-ledger-refs` and its test, and `check-spec-pin-is-tag` pass.

Not run: PHP 8.4 or later, `phpstan` on the whole repository, `scripts/fuzz.php`, `changelog-completeness.php` (the
changelog is not changed here), carve-rs.

## Repro

```
$ printf 'x `q`{=latex}\n\n====== h\n' | php bin/carve render --heading-shift 2 -
<p>x </p>
<section id="h">
  <div role="heading" aria-level="8">h</div>
</section>
<stdin>:3:1: warning heading-shift-above-6 The heading shift of 2 raises a heading above level 6.
<stdin>:1:3: warning raw-format-dropped Dropped inline raw format "latex" while rendering HTML
```

On the base the two warnings stand the other way around.

## Files of the spec repository

1,322 `.crv` and `.md` files, base against branch: HTML with reports, HTML with `roundtrip` and the profile `article`,
`format`, `writeWithDiagnostics` of the parsed tree, GFM import of the 1,310 `.md` files, and Markdown, plain text and ANSI
with and without the profile `comment`. Eight files are over the size limit of that profile in both versions.

One difference: the GFM import of `0514-a-fence-a-container-inside-a-quote-holds-open-stores-no-claim.md` has one report
less, `field-unspellable /children/52/children/6/value`. That text reads back unchanged; the code span in front of it lost a
blank and keeps its report. The source is the same.

The HTML comparison ran before the change to the diff and to `Name::Plantuml`, which these calls do not use.

## Time

Best of two or three runs, 128 KB unless named, in ms. Runs on this machine differ by about 20 percent.

| Input | Base | Branch |
|---|---|---|
| ordinary, `format` | 886 | 795 |
| ordinary, `writeWithDiagnostics` | 654 | 603 |
| ordinary, render with `roundtrip` | 240 | 224 |
| ordinary, Markdown export | 85 | 74 |
| ordinary, GFM import | 1,369 | 1,260 |
| ordinary, HTML import | 1,121 | 1,105 |
| ordinary, diff (16 KB) | 307 | 293 |
| rows in front of a lost CR, write | 8,972 | 8,824 |
| lost breaks, write | 6,107 | 5,999 |
| autolinks with CR LF, write | 8,601 | 5,699 |
| unused snippets, Markdown export (32 KB) | 37 | 31 |
| denied autolinks, GFM import | 1,135 | 1,066 |
| heading and link behind an open comment, GFM import | 2,597 | 2,662 |
| reference with a language, HTML import (32 KB) | 91 | 91 |
| shift and raw format, render | 327 | 330 |
| snippet definitions, profile `comment` (90 KB) | 112 | 139 |
| `#` and a tab, Djot import | 3,903 | 9,225 |
| `#` and a space, Djot import (to compare) | 8,390 | 8,101 |

- The snippet definitions are slower because each one is now reported.
- `#` and a tab is now a heading, and costs what `#` and a space costs. The base read it as text.
- The diff of repeated snippet definitions took 4,110 ms for 4 KB on the base; the branch takes 1,452 ms for 16 KB.

## Already fixed on the base

| Comment | Output on the base |
|---|---|
| 1 | `x{#c#}`, blank line, `y{{ $b }}`, no report |
| 2 | `x HTML'é` and the definition, no report |
| 11, both inputs | the input unchanged |
| 21 | ranges 10 to 12 and 26 to 28 |
| 19 | `\{k=""}{` for both calls |
| 20 | the diff with `Name::Citations` renders (7,878 bytes), no exception |
| 32 | `carrier-attribute-dropped` first, then `destination-denied` |
| 43, points 1 to 3, and 60 | ids, note numbers and the link are as in carve-js |
| 52 | `destination-denied /children/0` at 1:1 |
| 66 with the standard renderer | the title is written and its note is 1, as in carve-js |
| 76 | the address and the underscores are escaped (`https\://example.com`, `\_a b\_`) |
| 13 case 2 | `` "{table header-rows=0}\n```csv\n\"b\r\nc\"\n```\n" ; field-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/value `` |
| 26 | `` ":: %%\n:: x\n: y\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/1/attrs `` |
| 34 case 2 | `` ": = \\[a](u)\n: \\[a](u)\n" ; structure-unspellable /children/0 `` |
| 46 | `` "\| *s t* \|\n\| ^\\[n] \|\n" ; structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/children/1 `` |
| 62 first point | `` "\| ^[ \\%% z]^[x] \|\n" ; structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/children/0 `` |
| 68 | `` "\| \\`x\\` \| ` \|\n" ; field-unspellable /children/0/children/0/attrs, structure-unspellable /children/0/children/1 `` |
| 82 | `` ">\n>\n> == a\r\n" ; structure-unspellable /children/0/children/0/children/0, field-unspellable /children/0/children/1/children/0/value `` |
| 91 | `` "\\[ [@k, [OK](ka)]i\\[x][q]\n\n[OK](ka)[OK](ka)\\[y](kb)\n" ; structure-unspellable /children/0/children/1 `` |
| 92 | `` "[@k, [OK](ka)][@m, [OK](ka)]\\[][@k, [OK](ka)\n" ; structure-unspellable /children/0/children/0, structure-unspellable /children/0/children/1, structure-unspellable /children/0/children/3 `` |
| 96 row 2 | `` "a\n\nb [[@k, [OK](ka)][OK](ka)]{.c}\n" ; field-unspellable /children/0/children/0/value, structure-unspellable /children/0/children/1/children/0, structure-unspellable /children/0/children/1/children/1 `` |
| 97 | `` "a\n\nb \\[@k, [OK](ka)][OK](ka)\n" ; field-unspellable /children/0/children/0/value, structure-unspellable /children/0/children/1 `` |
| 100 third point | `` "l\n\nq\n\nx\n" ; field-unspellable /children/1/children/0/value `` |
| 103 | `` "{* \\{% %% n*}\\{%%}\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/0/children/1/value, field-unspellable /children/0/children/1/value `` |
| 104 | `` "> \| a \|\n> ^ b\n" ; structure-unspellable /children/0/children/0, field-unspellable /children/0/children/1/caption/children/0/attrs `` |

Comments 8, 80 and 83 say themselves that they are fixed; they were not run again. In 92 and 103 carve-js writes another form;
the base writes the expected one.

## Points that did not match the task text

- 49: the branch gives one report for each include, as C2-N-079 says ("once for each expanded include"). carve-js gives two.
- 45: carve-js 0.2.5 writes the expected link but gives no `link-fragment-case-rewritten` report. The branch gives the one
  that the comment expects.
- 82: both forms are already right on the base. The same cause is open there in 94.
- 87: a fence opened with `FencedRender::plantuml()` always had role and label; only `Name::Plantuml` did not.
- 66: with the standard renderer nothing is wrong. The form without renderers was not run.

## Still open

Each case below was seen on the branch, unless the group says otherwise. None is decided wrongly on purpose: they were left
because of their size or the time.

**Text or source that differs from the expected form**

- 3: `a^\[\[\^[n\](y)](/u)]` is written. The link does not read back; the note around it is reported, the link is not.
- 6.2: `{*p*}{*a*}(c)`, one pair of braces too many.
- 7 (CC-8692): still in the list of expected failures of `WriterClauseCasesTest`.
- 24: the line below an open attribute group stays in the Djot list item.
- 25: the note opener becomes text of the outer item.
- 30, 38, 39: the first write is not stable. In 38 a second `fmt` removes one backslash; no text is lost. The variant of 39
  was not measured.
- 40: `\</x>` instead of `</x>`, and the second report.
- 44: the copy of a snippet in a diff ignores the profile. carve-js does the same for a wholly new paragraph, so the fix needs
  one pass over both paths.
- 62, second point: text across unwrapped marks reads back as marks in the HTML import.
- 69: the columns do not line up with `alignTables`.
- 78: `#a|b` splits its row.
- 85: the caret line has no backslash, in both engines.
- 89: the quote marker has no backslash, in both engines.
- 90: reports and source differ from carve-js for a changed key.
- 96, rows 1 and 3: a backslash inside the copied citation.
- 98: two notes are formed where carve-js forms one (C2-I-089).
- 101: a backslash in front of a bare `*`.
- 102: `%% x` in a caption inside a section is written as a comment.
- 106: the second `{%` has no backslash.

**Reports**

- 6.1, 13 case 1, 72.1, 73, 75, 81, 88, 105: the entries the comments expect are missing or stand at another node.
- 34.1: the texts have their backslashes, but `structure-unspellable` stands at the description, where carve-js names the comment.
- 100, first point: the blank at the end has no report; carve-js gives none either. The second point was not reproduced.
- 18: no range for the stray `</br>`. 22: other reports and another source than carve-js.
- 33: `writer-refused` still stands beside the losses, and in the first input the value of the comment is not reported.
- 36: needs PHP 8.4 or a tag reader in front of libxml.
- 54, 55: the import of one file rewrites the fragment before the folder check. It needs a switch like `deferFragmentCase`, and
  the anchor part waits for a decision in the spec repository.
- 59: the path of a loss in a list table names the slot; the order under `article` differs.
- 71: `import-structure-repaired` instead of `structure-unspellable`.

**The spec does not decide it**

- 10 and 28: no clause names the indentation of the first line of an extension.

**Time**

- 107.2: `{%%}` in one line took 38, 129 and 476 ms for 800, 1,600 and 3,200 pairs on the base. The other rows were not
  measured again.
- 99: 16 of 60 and 30 of 34 images are written. All of them need a reading of the paragraph in parts, as carve-js has it, which is more than 150 lines.

**Not run, so nothing is known about the base**

- 14, 16, 29, 47, 51, 64, 65, 66 without renderers, 86, 107.3. The trees for 47 are not in the task text.

DONE
