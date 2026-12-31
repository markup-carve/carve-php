# Included files: four fixes in carve-php

Base: `f9cad27` (main). Spec: 0.2.4, read from a clone of `markup-carve/carve`.

**Two issue texts could not be read.** GitHub refused `markup-carve/carve` issues 8925 and 8931 for this session (HTTP 403, API and web page). The clone of the repository worked. The fixes for these two follow their titles in the task and the spec clauses named below. Their "Expected" sections and comments were never seen, so compare them byte for byte before the merge. Issues 7974 and 7978 were read in full; neither has a comment.

## What changed

| Issue | Rule | Change |
|---|---|---|
| 7978 | C2-B-165 | The parser skips no byte-order mark in the text of an included file, since the include resolver has already removed the one at its start. |
| 7974 | C2-W-058, C2-N-080 | The writer's link check no longer reads the children of an include. It compared their links with the definitions of the including file. |
| 8925 | C2-X-077, C2-N-075, C2-H-026 | `carve.headingNumbers`, `carve.toc` and `carve.tocPlacement` read the blocks of an expanded include in its place. |
| 8931 | C2-W-138, C2-N-019, C2-N-063 | A denied destination in an included file is reported at the destination, counted in that file. It was reported at the start of the link or image. |

One commit per issue, each with its test. Both the readonly path and the engine path are changed for 7978 and 8931.

## Changelog lines

- Include: only one byte-order mark at the start of an included file is skipped; a second one is text (C2-B-165).
- Writer: a tree whose included file defines a link label that the including file defines too is written, not refused (C2-W-058).
- Extensions: `carve.headingNumbers`, `carve.toc` and `carve.tocPlacement` count the headings of an included file (C2-X-077, C2-N-075).
- Render: a denied destination in an included file is reported at the destination, not at the start of its link or image (C2-W-138).

## Expectations changed in existing tests

All four pinned the range of the whole link in an included file. C2-W-138 decides them: where the construct is a part of a node, such as a destination, the range is that part. Case CC-1362 of the spec has the same rule for a document: `[a](javascript:x)` is reported at column 5.

- `tests/Html/LossIncludeChain7871Test.php`, case `destination`: start 3 is now 7.
- `tests/Snippet/SnippetFindingPathsTest.php`: 25-42 is now 29-41, and 6-23 is now 10-22.
- `tests/fixtures/engine-oracle/TypedRenderLossesTest/outputs.json`, two entries: 0-17 is now 4-16.

## Tests

New classes. On the base the tests marked "failed" failed before the fix:

| Class | Tests | Failed on the base |
|---|---|---|
| `IncludedByteOrderMark7978Test` | 5 | 4 |
| `IncludedLinkLabels7974Test` | 5 | 3 |
| `IncludedHeadings8925Test` | 11 | 7 |
| `IncludedDeniedRange8931Test` | 11 | 10 |

The other tests of these classes guard behavior that was right before. One case of the last class was replaced after the count on the base was taken: it used an attribute that is no URL attribute.

`vendor/bin/phpunit --filter`, or a path, in parts:

- On the final code: the four new classes with the range, loss and position classes: 657 tests, OK. `CorpusTest`, `WriterClauseCasesTest`, `ViewClauseCasesTest`: 2296 tests, OK.
- Before one last change, which only shortens the walk that looks for definitions in `DeniedRanges`: namespaces `Cli` and `Snippet` 1347, `Extension` 2077, `Html` 1410, `Include` and `Engine` classes 2931 (2 skipped), `Candidate16`, `BatchPort`, `StrictLossRefusal`, `SpecRulings` 130, `ClauseCasesTest` 2, `ClauseCaseFilesTest` 3: all OK.
- `Reference`, `Frontmatter`, `LinkDefin` classes: 1161 tests, 5 skipped, 1 failure, `DjotAttributeKeys6557Test`. That class fails on the base too: run alone, 8 of its 14 tests fail on both. The cause was not looked into.

Gates on the final code:

- `phpcs`: no finding in `src` and the changed test directories.
- `check-type-ratchet.php`: exit 0, no count rose.
- `check-complexity.php`: 0 functions over the limit. `check-internal-types.php`: OK.
- `phpstan`: does not pass here, on the base either. Its raw output has 60 lines on the base and the same 60 on this branch, so this branch adds none.

Not run: the whole suite (as the task says), and one filter for every class that names a clause case, which ran past its time limit and was replaced by the parts above.

## Time on 128 KB

Milliseconds, best of several runs, base then branch. The machine is noisy: the same code varied by up to 50 percent between runs, so small differences say nothing.

| Command | Base | Branch |
|---|---|---|
| render an include | 120.1 | 124.9 |
| parse a source | 155.0 | 115.3 |
| write a tree of a source | 499.2 | 505.2 |
| write a tree with an include | refused | 70.7 |
| headingNumbers / toc / tocPlacement, source | 1093 / 1064 / 1384 | 1077 / 1058 / 1569 |
| headingNumbers / toc / tocPlacement, include | 1177 / 1031 / 1393 | 1348 / 1587 / 1467 |
| denied destinations, source | 227.1 | 225.8 |
| denied destinations, include | 172 / 234 / 190 | 268 / 214 / 264 |
| denied references to a key of the including file | 428 / 452 / 452 | 420 / 427 / 423 |

**Two rows are slower, for includes only.** They now do work the base left out: the headings of the file get numbers and entries, and each denied destination is searched in the file. Both then cost about what the same text costs as a document. The include with denied destinations was also timed at 256 KB, before the last change to that walk: 479 ms, so it grows in step with the input.

## Repro

`m.crv` is `# One`, `{{ part.crv }}`, `# Three`; `p.crv` has a `toc` directive, `# One` and the include; their `part.crv` is `# Two`, `## Sub` and a denied link. `part2.crv`:

```crv
padding here
more [ref][r] and ![i](javascript:a) and <javascript:q> text

[r]: javascript:zz

> q [z](javascript:b)

![im][r]

{href="javascript:x"}
[a]{cite="javascript:y"}
```

The last two commands are those of issues 7978 and 7974, and their output matches the Expected sections.

```text
### base
$ carve render --include-root . --extensions '["carve.headingNumbers"]' m.crv
<section id="One">
  <h1><span class="section-number">1</span> One</h1>
</section>
<section id="Two">
  <h1>Two</h1>
  <section id="Sub">
    <h2>Sub</h2>
    <p><a href="">l</a></p>
  </section>
</section>
<section id="Three">
  <h1><span class="section-number">2</span> Three</h1>
</section>
$ carve render --include-root . --extensions '["carve.toc"]' m.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#One">One</a></li>
    <li><a href="#Three">Three</a></li>
  </ul>
</nav>
$ carve render --include-root . --extensions '["carve.tocPlacement"]' p.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#One">One</a></li>
  </ul>
</nav>
$ carve render --include-root . d2.crv  (stderr)
part2.crv:2:6: error destination-denied Blanked a denied destination scheme (included from d2.crv:3:1)
part2.crv:2:19: error destination-denied Blanked a denied image source (included from d2.crv:3:1)
part2.crv:2:42: error destination-denied Blanked a denied destination scheme (included from d2.crv:3:1)
part2.crv:6:5: error destination-denied Blanked a denied destination scheme (included from d2.crv:3:1)
part2.crv:8:1: error destination-denied Blanked a denied image source (included from d2.crv:3:1)
$ carve render --no-sections --include-root . main.crv  (second mark shown as &#xFEFF;)
<h1 id="Title">Title</h1>
$ carve fmt --from-ast tree.json
carve[writer-refused]: field-unspellable: Carve source cannot spell the field href of a link node here at /children/2/children/0/children/0/href
### new
$ carve render --include-root . --extensions '["carve.headingNumbers"]' m.crv
<section id="One">
  <h1><span class="section-number">1</span> One</h1>
</section>
<section id="Two">
  <h1><span class="section-number">2</span> Two</h1>
  <section id="Sub">
    <h2><span class="section-number">2.1</span> Sub</h2>
    <p><a href="">l</a></p>
  </section>
</section>
<section id="Three">
  <h1><span class="section-number">3</span> Three</h1>
</section>
$ carve render --include-root . --extensions '["carve.toc"]' m.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#One">One</a></li>
    <li><a href="#Two">Two</a>
      <ul>
        <li><a href="#Sub">Sub</a></li>
      </ul>
    </li>
    <li><a href="#Three">Three</a></li>
  </ul>
</nav>
$ carve render --include-root . --extensions '["carve.tocPlacement"]' p.crv
<nav class="toc" aria-label="Table of contents">
  <ul>
    <li><a href="#One">One</a></li>
    <li><a href="#Two">Two</a>
      <ul>
        <li><a href="#Sub">Sub</a></li>
      </ul>
    </li>
  </ul>
</nav>
$ carve render --include-root . d2.crv  (stderr)
part2.crv:4:6: error destination-denied Blanked a denied destination scheme (included from d2.crv:3:1)
part2.crv:2:24: error destination-denied Blanked a denied image source (included from d2.crv:3:1)
part2.crv:2:43: error destination-denied Blanked a denied destination scheme (included from d2.crv:3:1)
part2.crv:6:9: error destination-denied Blanked a denied destination scheme (included from d2.crv:3:1)
part2.crv:4:6: error destination-denied Blanked a denied image source (included from d2.crv:3:1)
$ carve render --no-sections --include-root . main.crv  (second mark shown as &#xFEFF;)
<p>&#xFEFF;= Title</p>
$ carve fmt --from-ast tree.json
[a][x]

[x]: https://one.example

{{ part.crv }}
```

The positions for `part2.crv` are now those of `carve render part2.crv` on its own.

## Points that did not match the task

- Issues 8925 and 8931 could not be read, see above.
- Issue 7974 says that `Carve::write` on the parsed tree works on main. It does not on this base: it refuses the parsed tree as it refuses the decoded one. Both are fixed.
- "It must not get slower" does not hold for the two include rows above.

## Cases left open

Compare these with the other engine:

1. **A mark at the start of a later selected line** (`@lines:2-2`). The base dropped it too. It is text now, as it is not at the start of the source (C2-B-165). Issue 7978 does not name this case.
2. **A denied reference whose definition stands in the including file.** The entry names the included file, where the destination does not stand (C2-N-063). It keeps the range of the reference, as before.
3. **`carrier-attribute-dropped` in an included file** still has the range of the whole node, though C2-W-138 names the attribute. The task names denied destinations only. Not changed.
4. **A copied heading that uses keys of its own file.** An image reference or an abbreviation in an included heading resolves again in the main document when it is copied into a contents list or a numbered cross-reference. With `[k]` defined in both files, the list shows the image of the main file. No clause was found for the scope of such a copy. Not changed.
5. **Profiles `comment` and `minimal`** write an include as its directive (C2-N-077), so its headings are not in the output, but numbers and lists count them. No clause was found for this. Not changed.
6. **A link in the main file to a heading of an included file**, such as `[Intro][]`, still makes the writer refuse the tree. Issue 7974 covers link labels only. Not changed.
7. **One file included twice with different selections, and one label defined twice in it.** The range of a denied reference is that of the first definition found, which may not be the one the second selection uses. Not tested.
8. **A `toc` directive inside an included file** lists the headings of the whole document, and its place counts as a place in the document (C2-N-075).

BLOCKED - issues 8925 and 8931 could not be read, so their fixes follow the spec and are not checked against the Expected sections
