# renderDiff: changes inside expanded includes

Base: `php-diff-notes` at 2dadc48. Branch: `cloud/b31-php-9023`.

## What changed

1. **Mark changes inside expanded includes.** The equal-tree test, the alignment and the pairing read the blocks of an
   expanded include in its place, at every depth (C2-N-075). Readonly path: `IncludedBlocks`, used by `DiffNodeKeys`
   (opt-in, so the claim passes that share the class are unchanged) and by `TypedDiffRenderer`. Array path:
   `IncludedChildren` for comparing and `DiffDefinitions::inPlace()` for aligning. The latter replaces `blocks()`. An
   included block now keeps the definitions of its file in a quote, item or description too, not only at the top.
2. **Compare an included block that the profile degrades as its text.** On the array path an included raw block under
   `article` was replaced as a whole instead of being compared as the text that the profile writes.
3. **Lay out an unexpanded include as the lead of an item.** When the first block of an item is an unexpanded include, the
   diff wrote a `<p>` where `render` writes bare text (C2-H-133, C2-H-220). Needed for point 4 of the ruling.
4. **Read included children of the array path in one class.** Refactoring, so the type ratchet stays at its baseline.
5. **Give a file without definitions no scope of its own.** Speed on the array path for nested includes. No output changes.

Tree equality, `diffTree`, fingerprints, the writer, the spec files and the pin are unchanged.

## Changelog lines

- `renderDiff` marks a change inside an included file, also when the including document did not change.
- `renderDiff` compares an included block that the profile writes as text by its words.
- `renderDiff` keeps an unexpanded include on the opening line of its list item.
- `renderDiff` is faster for nested includes when an extension has a document transform.

## Repro

Saved outside the repository as `repro.php` and run from the root with `php repro.php`:

```php
require 'vendor/autoload.php';
use MarkupCarve\Carve\{Carve, Options};
use MarkupCarve\Carve\Include\{IncludeRequest, IncludeResponse};
use MarkupCarve\Carve\Option\Includes;
$doc = fn (string $text) => Carve::parse("top\n\n{{ f.crv }}", new Options(includes: new Includes(
    fn (IncludeRequest $r) => new IncludeResponse($text, $r->path),
)));
echo Carve::renderDiff($doc("old text\n"), $doc("new text\n")), "\n";
```

Output on the branch:

```html
<p>top</p>
<p><del class="carve-diff">old</del><ins class="carve-diff">new</ins> text</p>
```

Output on the base: `<p>top</p>` and `<p>new text</p>`, without a mark.

## Points of the ruling, reproduced on the base first

| Point | Base | Branch |
| --- | --- | --- |
| 1, 2 top, item, quote, description, footnote, nested include | no mark | marked |
| 3 `comment`, `minimal` | already without a mark | same |
| 3 snippet definition in the file, use elsewhere | already marked at the use | same |
| 4 only one side expands | no mark | old block deleted, new block inserted |
| 4 empty expansion against no block | already no mark | same |
| 4 file emptied | no mark | deletion |
| 5 other path, same blocks | already no mark | same |
| 6 `file` of an include | already not compared | same |

With a change in the including document the base already marked the included paragraph, as the ticket says.

## Tests

- `tests/Html/DiffIncludedBlocksTest.php`: 32 tests, 186 assertions, pass. Most cases run on the parsed tree, the decoded
  tree and with a document transform, under `full` and `article`. On the base, 20 of the first 28 failed; the other 8 guard
  behavior that was right. The test of commit 2 was written after its fix; with the fix taken out again it fails. The
  3 lead cases failed before their fix.
- `tests/Html/DiffDefinitionsTest.php`: 1 new test, failed before its fix.
- Whole suite on PHP 8.3.6, `ci-test-shard.php` in 12 shards: 58,134 tests, 109 failures, 1,388 skipped, 2 warnings
  (in a shard with import failures, not examined). All failures are in
  five import test files. Those files give the same 109 failures on the base. The likely cause is this container (libxml
  2.9.14 and the installed versions of the import libraries); that was not examined.
- phpcs, complexity cap, internal types, API reference, type ratchet, generated tables: pass.
- PHPStan: 43 errors, all in `src/Import` and `src/Writer/Width.php`, none in a changed file. Those in the import files that
  were read are `Dom\*` classes of PHP 8.4. PHPStan max: the same 75 errors as on the base.
- Fuzz `options-check` and `smoke`: one find (`fmt-refused`, soup 38), the same on the base.
- Writer gates (tokens, lines, random) and the consumer smoke test: exit 0.
- Not run: PHP 8.2 and 8.5, lowest dependencies, the PHPStan max run on the API check scripts, and the conformance and
  ledger gates of the spec repository.

## Generated pairs

3,200 pairs with includes and 3,200 without, over three tree forms (parsed, decoded, transform), four profiles, and
roundtrip, sections and source lines on and off.

- Without includes: 0 outputs differ from the base.
- Equal documents give exactly `render(after)` in all 6,400 pairs.
- Include resolver calls: 6,366 on both.
- With includes, a changed render without any mark: 591 pairs on the base, 16 on the branch. The ones read were a changed
  `aria-label` of a task checkbox under `comment` or `minimal`. Without includes there are 14 on both.
- After side with includes: right in 3,130 pairs on the base and 3,114 on the branch: 10 better, 26 worse.

**The requirement "never worse than on the base" is not met for those 26.** On the base they had no mark at all, so their
after side was trivially `render(after)`. Now they take the ordinary diff path and show what it does for any edit:

- the `<li>` of a deleted item stays, as C2-H-220 asks;
- the `<tbody>` of a changed table loses `data-source-line`;
- a fragment on the array path loses `data-carve-snippet` under `roundtrip`.

With these three kinds taken out on both sides, 1 failing pair is left on the branch (12 on the base), and it fails on the
base too. Documents without includes fail in 157 pairs on both.

## Spec repository

All 1,322 `.crv` and `.md` files at c60e042, each read as Carve: HTML, formatted source and lint reports are the same as on
the base. The diff against an edited copy is also the same; it was left out for files above 12,000 bytes.

## Time

| Case | Base | Branch |
| --- | --- | --- |
| 128 KB, one edit, readonly path, best of 4 runs | 1,109 ms | 1,038 ms |
| 128 KB, one edit, document transform, best of 4 runs | 5,420 ms | 5,519 ms |
| Ticket example repeated to 128 KB, edit in the file, readonly | 359 ms, no mark | 2,241 ms |
| The same with an edit in the document too | 2,194 ms | 1,708 ms |
| 200 includes, edit above them, readonly / transform | 60 / 449 ms | 68 / 538 ms |
| 200 includes, edit in one file, readonly / transform | 20 / 111 ms, no mark | 67 / 522 ms |
| 50 directly nested includes, edit at the top, readonly / transform | 4.0 / 238 ms | 4.4 / 65 ms |
| 50 includes nested in quotes, innermost edit, readonly / transform | 2 / 37 ms, no mark | 24 / 695 ms |

A run that finds no change is cheap, so an edit that only the branch sees costs more than on the base. It costs what the
base needs once the document changes too.

The machine is noisy: single runs of one version differ by up to 60 %, and the base and branch times of the include rows
come from different runs. One sequential run had the branch 9 % (readonly) and 15 % (transform) slower at 128 KB; four
alternating runs did not confirm that, and the instruction counts below do not either. An earlier run side by side gave 60 and 57 ms, and 449 and 472 ms, for 200 includes with the edit
above them. Instruction counts for an 8 KB document without includes: +0.6 % (readonly), +2.4 % (transform).

128 KB documents and up to 200 includes grow about linearly.

## Points that did not match

- **50 nested includes are not linear in every form.** Directly nested they are on the readonly path. Nested in quotes the
  time grows faster than the depth, on both paths. Plain nested quotes do the same on the readonly path of the base
  (17 ms at 50). The transform path is clearly slower with includes than with plain quotes (695 against 116 ms).
  The resolver refused a depth of 100, so the trees with 50 levels were built by hand and decoded.
- After side: see the 26 pairs above.

## Still open

- C2-H-219 and C2-H-220 and their DR cases do not state the ruling yet.
- A change that renders nothing, such as frontmatter of an included file, replaces a whole admonition around it. A comment
  in an admonition does the same on the base. 4 of the 3,200 pairs showed a mark with an unchanged render; 3 were read and
  all were a replaced admonition.
- The lost `data-source-line` and `data-carve-snippet` are older than this work and were left alone.

DONE
