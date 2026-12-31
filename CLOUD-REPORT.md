# Copied heading titles and denied destinations of included files: two fixes in carve-php

Base: `8e840081a`. Spec: 0.2.4, read from a clone of `markup-carve/carve`.

## What changed

**A. A copied title is read in the file of its heading** (C2-N-053, C2-N-054, C2-N-055, C2-N-092). When a view is resolved again after the transforms, each reference in an entry of `carve.toc` or `carve.tocPlacement`, or in a numbered cross-reference, gets the scope of the reference in the heading it was copied from. The heading stands in the same view, so the include resolver is not asked again and nothing is parsed again. New classes: `Html/Typed/TypedTitleCopies` for the readonly path and `Resolve/TitleCopies` for the engine path. A view without includes skips the step.

**A, snippets.** A snippet copy names its include by object id. `carve.headingNumbers` and `carve.headingPermalinks` rebuild an include whose headings they edit, and that lost the file: the heading itself showed `/outer`, not only the copy. `Snippet/CopyScopes` carries the name over.

**B. The range of a denied destination is that of the definition used** (C2-N-063, C2-W-138). In an included file the definition was looked up by file and key, so with one file included twice the first include decided. The entry now takes the definition the reference resolved to. The walk over all included definitions in `DeniedRanges` is gone.

## Changelog lines

- Extensions: a heading title that `carve.toc`, `carve.tocPlacement` or a numbered cross-reference copies out of an included file resolves its references, abbreviations and snippets in that file (C2-N-054).
- Extensions: a snippet in an included heading keeps the file of its definition with `carve.headingNumbers` and `carve.headingPermalinks` (C2-N-092).
- Render: a denied reference in a file that is included twice is reported at the definition it used (C2-N-063).

## Tests

Two new classes. All but the resolver count compare `Carve` (readonly path) with `Engine` (engine path).

| Class | Tests | Failed on the base |
|---|---|---|
| `IncludedTitleScopeTest` | 23 | 22 |
| `IncludedDeniedPlaceTest` | 6 | 5 |

The two that passed on the base guard behavior that was right: the resolver is asked once, and a definition of the including file keeps the range of the reference. No existing test, fixture or expectation was changed.

- `vendor/bin/phpunit --filter 'Include|DeniedRange|TypedRenderLoss|SnippetFinding|HeadingNumbers|TableOfContents'`: 1555 tests, 7988 assertions, 2 skipped, OK.
- By directory, all OK: `Extension` 2100, `Html` 1416, `Cli` 1194, `Render` 1128, `Json` 2423, `Include` 340, `Snippet` 153, `Diagnostics` 105, `Parity` 53, `Resolve` 29.
- `CorpusTest`, `ViewClauseCasesTest`, `EngineReplay`: 1220 tests, 70 skipped, OK. `ClauseCasesTest` 2 and `ClauseCaseFilesTest` 3, OK.

Gates:

- `phpcs` on the changed files: no finding. The coding standard had to be registered in `vendor` first (`phpcs --config-set installed_paths`).
- `check-type-ratchet.php`: exit 0, all counts equal to the base. `check-complexity.php`: 0 functions over 15. `check-internal-types.php`: ran without a finding.
- `phpstan` does not pass here, on the base either: 60 lines of raw output on the base and the same 60 on this branch.

Not run: the whole suite, and the `Writer`, `Import`, `Lint`, `Block` and other directories not listed above.

## Time for 2,000 headings

Each heading holds an image reference and an abbreviation. Milliseconds, best of 3 per run, two runs in turn. The machine is noisy.

| Case | Base, readonly | Branch, readonly | Base, engine | Branch, engine |
|---|---|---|---|---|
| toc, included | 998 / 1452 | 1108 / 1150 | 1141 / 1340 | 1289 / 1131 |
| headingNumbers, included | 868 / 746 | 766 / 807 | 1209 / 1060 | 1077 / 1193 |
| toc, no include | 1446 / 1169 | 1004 / 1197 | 1661 / 1567 | 1510 / 1566 |

The new step alone, best of 3: readonly 104 ms for 2,000 headings and 261 ms for 4,000; engine 40 ms and 88 ms. So an include with many copied titles costs up to about a tenth more on the readonly path. The step is linear in the number of nodes; the readonly figure grew 2.5 times for twice the input. With one include the resolver was called once per render before and after.

## Repro

`part.crv` and `main.crv` are those of the task; `bare.crv` is `main.crv` without the outer definition; `p.crv` is `= Hi ![A](file:pic)` and `b.crv` includes it. `twice.crv` is `{{ two.crv @lines:1-3 }}`, a blank line and `{{ two.crv @lines:5-7 }}`, with this `two.crv`:

```crv
= One ![A][x]

[x]: /ok

= Two ![B][x]

[x]: javascript:second
```

The shell quotes around the JSON are left out.

```text
### base
$ carve render --include-root . --extensions ["carve.toc"] main.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#Hi-A">Hi <img src="/outer" alt="A"></a></li>
  </ul>
</nav>
<section id="Hi-A">
  <h1>Hi <img src="/local" alt="A"></h1>
</section>
$ carve render --include-root . --extensions ["carve.toc"] bare.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#Hi-A">Hi ![A][r]</a></li>
  </ul>
</nav>
<section id="Hi-A">
  <h1>Hi <img src="/local" alt="A"></h1>
</section>
$ carve render --include-root . --extensions ["carve.toc"] --url-policy {"allow":["https"]} b.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#Hi-A">Hi <img src="" alt="A"></a></li>
  </ul>
</nav>
<section id="Hi-A">
  <h1>Hi <img src="" alt="A"></h1>
</section>
p.crv:1:11: error destination-denied Blanked a denied image source (included from b.crv:1:1)
p.crv:1:11: error destination-denied Blanked a denied image source (included from b.crv:1:1)
$ carve render --include-root . --extensions ["carve.toc"] twice.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#One-A">One ![A][x]</a></li>
    <li><a href="#Two-B">Two ![B][x]</a></li>
  </ul>
</nav>
<section id="One-A">
  <h1>One <img src="/ok" alt="A"></h1>
</section>
<section id="Two-B">
  <h1>Two <img src="" alt="B"></h1>
</section>
two.crv:3:6: error destination-denied Blanked a denied image source (included from twice.crv:3:1)
### new
$ carve render --include-root . --extensions ["carve.toc"] main.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#Hi-A">Hi <img src="/local" alt="A"></a></li>
  </ul>
</nav>
<section id="Hi-A">
  <h1>Hi <img src="/local" alt="A"></h1>
</section>
$ carve render --include-root . --extensions ["carve.toc"] bare.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#Hi-A">Hi <img src="/local" alt="A"></a></li>
  </ul>
</nav>
<section id="Hi-A">
  <h1>Hi <img src="/local" alt="A"></h1>
</section>
$ carve render --include-root . --extensions ["carve.toc"] --url-policy {"allow":["https"]} b.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#Hi-A">Hi <img src="" alt="A"></a></li>
  </ul>
</nav>
<section id="Hi-A">
  <h1>Hi <img src="" alt="A"></h1>
</section>
p.crv:1:11: error destination-denied Blanked a denied image source (included from b.crv:1:1)
p.crv:1:11: error destination-denied Blanked a denied image source (included from b.crv:1:1)
$ carve render --include-root . --extensions ["carve.toc"] twice.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#One-A">One <img src="/ok" alt="A"></a></li>
    <li><a href="#Two-B">Two <img src="" alt="B"></a></li>
  </ul>
</nav>
<section id="One-A">
  <h1>One <img src="/ok" alt="A"></h1>
</section>
<section id="Two-B">
  <h1>Two <img src="" alt="B"></h1>
</section>
two.crv:7:6: error destination-denied Blanked a denied image source (included from twice.crv:3:1)
two.crv:7:6: error destination-denied Blanked a denied image source (included from twice.crv:3:1)
```

## Points that did not match the task

1. **B, the entry that names no file, does not occur in this engine.** On the base the entry of the copy already names `p`, with range 10-18, on both paths and in the CLI. Tests now pin it. The part with two `@lines` selections did occur and is fixed; it also hit headings without a table of contents.
2. **"Titles of the including document stay as they are today" has one exception.** Where a `toc` directive stands in an included file that defines the key too, the entry of a heading of the main document showed the image of that included file. It now shows what the heading shows (C2-N-053, C2-N-054). Compare this with the other engine: test `testAListInAnIncludedFileReadsEachHeadingInItsOwnFile`.
3. **With two selections there is one entry more than on the base.** The copy was an unresolved reference and had no destination to deny. It now has one, as the same text without an include has.
4. **The snippet fault in the heading itself** is not named in the task. It is fixed because the copy has to show what the heading shows.

## Still open

- A denied reference whose definition stands in the including file keeps the range of the reference, in the file of the reference, as before.
- A copy that a host transform makes, or one of the index, glossary or citation extensions, still resolves where it stands. Only the three extensions of the task were changed.
- Points 1, 3, 5, 6 and 8 of the report of the previous session are unchanged.

DONE
