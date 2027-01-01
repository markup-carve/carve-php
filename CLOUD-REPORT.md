# Report: the rest of the generated edge cases

Branch `cloud/b35-php-rest`, base `origin/main` at `1f47b70fe`. "A" is the collection in this repository (7806), "B" the one in the spec repository (8736).

**Comment texts of B could not be read.** The API answered 403 for that repository ("GitHub access to this repository is not enabled for this session"). For B only the task text and the clause cases in the cloned spec (`c60e042c`) were used. The texts of A were read.

The work took longer than the 45 minutes that were asked for.

## What changed

| Point | Change | Before the fix |
|---|---|---|
| B 103 (CC-9340, CC-9341) | A blank text at the start of a heading or a term is taken out before the write, as in a paragraph. The text behind it keeps its escapes (C2-W-088). | Written `x[\^{t="^["}...`, expected `x[\^\{t\=...` |
| B 112 in a caption (CC-9392) | Nodes beside a braced comment that holds `%}` have no report if they read back. | The emphasis was reported beside the comment value |
| New point 1 | Same cause and fix as B 112: code span behind such a comment, in front of a break. | The code span was reported |
| A 78 | A tag or a mention in a cell ends in front of its pipe. A symbol, or a name that reads as text anyway, gets a backslash. The row stays whole. | `#a\|b` split the row |
| A 88, 89 | The attributes of a paragraph that move to another block beside a loss are reported. | No report |
| A 81 | The lost `columns` of a table without rows beside a comment are reported. | No report |
| A 105 | Each soft break of a lost block behind the content of a caption is reported. | Some were missing |
| A 72.1 | The blanks that a comment in front of the rows loses are reported. | No report |
| A 16 | `renderView` of a parsed tree names `includeExpansion` (C2-N-006, C2-A-135). | The stage was missing |
| A 18 | The loss for a stray `</br>` at the end of a block has the range of the block. `foreignType` stays `br`. | No range |
| Found in the comparison | A symbol, tag or mention that reads as text is reported itself, not its paragraph or heading (C2-W-124). | The block was reported, on main too |

Small follow-up commits belong to these points: the limit of the `columns` report, the order of imports, types for the ratchet, and the expectations of A 78. They are separate because the branch was pushed before.

### Changed expectations

- `WriterClauseCasesTest`: CC-9340, CC-9341 and CC-9392 left the list of known failures. They pass now.
- `tests/fixtures/writer/tree-copies.json`: 4 hashes (CC-9327, CC-9340, CC-9341, CC-9409). Heading and term are copied now. Rule: C2-W-088.
- `TypedRenderViewTest` and `UnparsedRenderViewTest`: one stage list, 101 hashes and 3 stored views. Rule: C2-A-135. A script removed the new stage from each of the 101 views and got the old hash every time.
- `ColumnSpans8942Test`: three rows that wrote `#a|b` and split the table, which is point A 78 itself. One of them also loses its `0/5/span` report, because the row no longer shifts. Other rows of this test also use a tag with a pipe to split a row. They still pass, but no longer split.

## Repro command

```sh
php -r 'require "vendor/autoload.php"; use MarkupCarve\Carve\Carve;
$t=fn($v)=>["type"=>"text","value"=>$v]; $p=fn(...$c)=>["type"=>"paragraph","children"=>$c]; $s=["type"=>"symbol","name"=>"a b"];
$cell=fn(...$c)=>["type"=>"table_cell","header"=>false,"children"=>[["type"=>"cell_paragraph","children"=>$c]]];
$row=fn(...$c)=>[["type"=>"table","columns"=>[["type"=>"table_column"],["type"=>"table_column"]],"children"=>[["type"=>"table_body","children"=>[["type"=>"table_row","children"=>$c]]]]]];
foreach (["pipe"=>$row($cell($t("x "),["type"=>"tag","name"=>"a|b"],$t(" y")),$cell($t("w"))),
 "symbol"=>[$p($t("x "),$s,$t("c")),$p($t("a"),$s)],
 "comment"=>[$p(["type"=>"comment","form"=>"braced","value"=>"%}"],["type"=>"code","value"=>"x"],["type"=>"soft_break"],$t("y"))]] as $n=>$b) {
 $r=Carve::writeWithDiagnostics(Carve::decodeTree(json_encode(["type"=>"document","astVersion"=>"3.0","children"=>$b])));
 echo "== $n\n",$r->source; foreach($r->diagnostics as $d) echo "  ",$d->code->value," ",$d->path,"\n"; }'
```

Branch:

```text
== pipe
| x #a y | w |
  field-unspellable /children/0/children/0/children/0/children/0/children/0/children/1/name
== symbol
x :a b:c

a:a b:
  structure-unspellable /children/0/children/1
  structure-unspellable /children/1/children/1
== comment
{% %} %}`x`
y
  field-unspellable /children/0/children/0/value
```

Main:

```text
== pipe
| x #a|b y | w |
  field-unspellable /children/0/columns
  field-unspellable /children/0/children/0/children/0/children/0/children/0/children/1/name
  field-unspellable /children/0/children/0/children/0/children/0/children/0/children/2/value
== symbol
x :a b:c

a:a b:
  structure-unspellable /children/0
  structure-unspellable /children/1/children/1
== comment
{% %} %}`x`
y
  field-unspellable /children/0/children/0/value
  structure-unspellable /children/0/children/1
```

## Tests

PHP 8.3.6, not the 8.5 of the CI.

- New rows fail on main: 15 of 39 in `GeneratedLosses7806Test`, 1 of 12 in `SharedCases8736Test`, 3 of 4 in `StrayBreakRange7806Test`. All pass on the branch.
- `tests/Writer`: 9,514 tests, 0 failures, 2 skipped.
- `tests/Import`: 4,771 tests, 20 failures. The same 20 fail on main.
- `tests/Conformance`: 15,273 tests, 89 failures, all in `ImportFixturesTest`. The same 89 fail on main.
- All other folders and the tests in the root of `tests`: 0 failures. `tests/Cli` has 2 warnings, not compared with main.
- Writer gates, 0 failures: `tokens 3` (110,592 inputs), `lines 2` (2,500), `random 3000`. The larger sizes of the CI were not run.
- Gates: phpcs, complexity, internal types, tables, API reference and type ratchet pass. No new suppression, no raised baseline.
- phpstan does **not** pass here: 43 errors, and 75 with the strict file. Main has the same numbers and there is no new error. They come from the `Dom\*` classes that PHP 8.3 does not have, and from `Width.php`.

## Comparison with main

| Input | Changed | Source changed |
|---|---|---|
| 5,000 generated documents | 0 | 0 |
| 1,319 `.crv` and `.md` files of the spec | 0 | 0 |
| 6,000 generated trees, 4,000 of them with pipes in names | 390 | 260 |

Two files of the spec over 200 KB (`0.2/STATUS.md`, `0.2/UPGRADING.md`) were left out. The `.md` files were read as Carve, not imported.

Reasons for the changed trees:

- A name with a pipe no longer splits its row. 222 of these sources were checked against a second tree, in which the name is already cut (or is a text). Main writes 174 of them exactly like the branch. In the other 48 the two trees differ: the name stays as text, or the two writes escape differently. 25 of those 48 were looked at.
- Escapes behind a lost blank, as in B 103.
- Added reports for A 72.1, 81, 88, 89 and 105, and more exact places for lost symbols, tags and mentions.

**One side effect.** 14 of the 6,000 trees have a second write that differs from the first, which was not so on main. 34 went the other way (3,062 unstable trees on main, 3,042 now). Every unstable tree of the branch has reported losses. In these 14 the row used to split, and the repair of the split table rewrote the whole document. Now that the row stays, blanks at a cell edge and bare escapes stay as main writes them without a pipe. 9 of the 14 are equal to what main writes for the cut name.

I found one regression in the comparison, a report that moved from a symbol to its heading. It is fixed (last row of the first table). I know of no other.

## Time

Best of several runs, in ms.

| 128 KB | Main | Branch |
|---|---|---|
| render, ordinary text | 145 | 148 |
| format | 892 | 899 |
| write | 681 | 704 |
| GFM import (3 alternating runs) | 1,603 | 1,567 |
| HTML with `</br>` in each paragraph | 865 | 983 |
| tree, heading with a lost blank | 2,216 | 1,292 |
| tree, lost symbols | 6,630 | 6,498 |
| tree, comments with `%}` | 5,421 | 6,155 |
| tree, attributes beside a loss | 5,766 | 5,654 |
| tree, tags with a pipe, 32 KB | 27,280 | 2,962 |

- The new steps run only for a write that has a loss, so ordinary text takes no extra step.
- The comment case is about 14 % slower, because each such block is compared once more. It grows with the input, not faster.
- The HTML case was 10 to 19 % slower in two runs. That was not looked into.

## Points that did not match or are right already

- New point 2 (two empty texts): `a` is written and nothing is reported, also beside a loss.
- A 25, A 107.1, A 62 first point: fixed on main.
- A 62 second point: written `[{_[_}{-](u)-}](v)`, stable, no loss reported.
- A 34.1: the source is `:: \*b*` as expected, with extra reports.
- A 72.2: names the node and the value as expected.
- A 90: `\[a]\[]` on its own. The path through the importer was not tested.
- A 100, first part: a blank at the end of a line has no report by C2-W-151.
- A 103: `{* \{% %% n*}\{%%}` as expected. A bare `{%%}` is still written `\{%%}`.
- B 145: every lost `role` below a section has a report in the 10 shapes tried.
- B 152: a heading, quote or paragraph with only a CR in a list item or on top level has a report in the forms tried. 26,018 parsed documents with CR gave no silent loss.

For B 145 and B 152 the shape of the comment may be another one.

## Still open

Seen on the branch:

- A 6.1, 6.2: the link is reported but not its `/key`; `{*p*}{*a*}(c)` is shortened by a second write.
- A 13 case 1: the title value is not reported.
- A 24: fixed for `{.a`; for `- {% a` / `b %}` the second line still stays in the item.
- A 22: other ranges than in carve-js. No clause was found that names the range for `a`.
- A 33: both inputs still report `writer-refused` beside the real losses. To drop it, the writer must prove that the named losses explain the whole difference. Otherwise a loss could be silent.
- A 40: still `\</x>` with two reports.
- A 66: the footnote still gets number 2.
- A 69: the columns do not line up.
- A 71: still `import-structure-repaired`. `DjotEmptyHeading8879Test` and `SilentLosses6958Test` pin this, so the spec or those tests have to change first.
- A 86: `toTree()` still throws.
- A 98: still two equal notes. A change of the parser.
- A 101 (CC-9545): still `\*a`. The task says that the bare form is not stable.
- New point 3: still `\</\#sec>`. C2-W-166 allows it.
- B 113 (CC-9390), CC-9389 and CC-9530 are unchanged. 113 was left out as asked.

Not run or not worked on, so without a statement: A 7, 14, 29, 39, 44, 47, 51, 59, 64, 65, 96, 100 (second and third part), 107.2, 107.3, and the caption with an empty ruby. B 127, 133, 135, 140, 141, 149, 151, 157 D. For B the texts are needed.

Left out as asked: A 10, 28, 36, 54, 55, 99 and comment 5. B 90, 136, 138, comment 82, and the points for a ruling, a clause or another engine. `renderDiff` was not touched.

## Changelog lines

- The writer keeps the escapes of the text behind a blank that is lost at the start of a heading or a term.
- A tag, mention or symbol with a pipe no longer splits its table row.
- The writer reports attributes of a paragraph that move to another block beside a loss.
- The writer reports the lost `columns` of a table without rows beside a comment.
- The writer reports each soft break of a lost block behind the content of a caption.
- The writer reports the blanks that a comment in front of the rows of a table loses.
- The writer no longer reports nodes that read back beside a braced comment that holds `%}`.
- The writer reports a symbol, tag or mention that reads as text, instead of the block around it.
- `renderView` of a parsed tree lists `includeExpansion` in `stages`.
- The HTML import gives a range for the loss of a stray `</br>` at the end of a block.

DONE
