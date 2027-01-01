# Report: heading references without heading ids, and the second write of tables with a loss

Base: `origin/main` at `044222dde`. Spec: `markup-carve/carve` main, pinned release 0.2.4.

## What changed

| Commit | Issue | Change |
| --- | --- | --- |
| Resolve heading references against snippet copies when heading ids are off | 8059 | `TypedHeadingIds::derive()` resolves the references with `headingIds: off` too. It reads the headings of the body first, then those of the notes in number order. Nothing is parsed again. |
| Write every escape in the rows of a table with a loss | 7925, case 4 | `TableRepair` writes the rows that lost nothing once more as they read back, and takes the new row only where it differs in backslashes (and padding, in an aligned table). |

## Changelog lines

- With `headingIds: off`, a reference to a heading with its own id is matched against the heading text with its snippets expanded.
- The writer gives the rows of a table with a loss the same escapes as a second format.

## Cases on the base

| Case | On the base | Now |
| --- | --- | --- |
| 8059, missing link | open: `<p>[t][A 1]</p>` for a source and a parsed tree; the decoded tree was right | fixed |
| 8059, wrong link | open: `<a href="#own">t</a>` for a source and a parsed tree; the decoded tree was right | fixed |
| 7925, 1: report | already fixed: `structure-unspellable` at `/children/0`, beside an empty caption at `/children/0/children/0` | unchanged |
| 7925, 1: second write | the second write puts a blank line behind the comment | unchanged, see below |
| 7925, 2 | already fixed: `field-unspellable` at `.../children/1/value` beside the two feet | unchanged |
| 7925, 3 | already fixed: `field-unspellable` at the `alt` beside the caption | unchanged |
| 7925, 4: escapes | open: `` \`c` `` became `` \`c\` ``, `_u_` became `\_u_` | fixed, with the exceptions below |
| 7925, 4: `{class="a b"}`, blank at the start of a cell | open | unchanged, see below |

## What did not match the task

The issue asks that the second write of every table with a loss equals the first. Conformance cases of the spec give a first write that cannot meet this. I followed the cases:

- **Comment in front of the rows:** CC-9371 and CC-9422 expect `%% c` directly above the table. It reads back in front of the table, where the second write puts a blank line. CC-9371 also puts the report at the table when nothing else is lost, not at the comment.
- **A class with a space:** CC-9422 expects `{class="a b"}`. It reads back as two classes, which are written `{.a .b}`.
- **A blank at the start of a cell:** two clause cases in C2-W expect it in the source (`%% c`, `|  a |` and `|  ![a b](u) | b |`).
- **A row below a row span:** CC-9362 expects `` | ^ | \`c` ^\[n] | ``, so rows with a row span mark keep their short form.

Tables without a loss give the same output as before: no such table of the generator and no file of the spec changed.

## Still open

- The four groups above. The spec cases would have to change first.
- A row that has both a lost blank at the start of a cell and a missing escape keeps the short escape (4 of 7,200 generated tables).
- A row that took in a neighboring cell is not written again.
- Two `table_foot` groups: the losses name one foot or both, depending on the text of the body (`a` gives `/children/0/children/1`; `` `x `` gives `/children/0/children/2` too). The base does the same. I left it, since the issue does not name it.
- Long tables with escapes and a loss are slow on the base already: 43 s for 128 KB.
- carve-js and carve-rs were not touched.

## Tests

- New: 9 cases in `ReadonlySnippetHeadingReference8056Test` (7 fail on the base), 8 in `TableSecondWrite7925Test` (6 of its first 7 fail on the base; the aligned case came later and was not run there).
- Full suite in 4 shards (`scripts/ci-test-shard.php`): 57,715 tests, 109 failures, 1,388 skipped. All 109 fail on the base too; they are in `ImportFixturesTest` and four other import test classes. PHP here is 8.3.6, without the DOM classes of 8.4. One more test, `ApiSchemaTest::testCheckedInFilesMatchPinnedSchema`, failed only in my copy of the base, where the formatter was not set up.
- `phpcs` on `src` and `tests`: clean. `phpstan` on the whole repository: the same messages as on the base, none in changed files.
- `check-complexity.php`, `check-internal-types.php`, `check-type-ratchet.php`, `generate-tables.php --check`, `api-reference.php --check`, `check-spec-pin-is-tag.sh`, `check-ledger-refs.mjs`: pass.
- Not run: `writer-gates.php`, `consumer-smoke.sh`, `fuzz.php`, the coverage jobs, anything on PHP 8.4.

## Measurements

Generated tables (7,200; 30 x 30 cell contents under 8 kinds of loss, none included):

| | base | now |
| --- | --- | --- |
| second write differs | 2,599 | 2,278 |
| reports changed | | 0 |
| sources changed | | 441, all in backslashes alone |
| second write differs with `alignTables` (872 tables) | 280 | 261 |

The 2,278 are the groups that the spec cases give, plus the 4 rows named above.

Spec repository: 1,322 `.crv` and `.md` files, compared by hash. HTML with reports (default and `headingIds: off`), formatted source with reports, lint reports and the write of the parsed tree: no difference.

Include resolver: one call per include before and after, also with notes and references in the document.

| Render with `headingIds: off` | base | now |
| --- | --- | --- |
| 1 MiB file that includes itself 48 times | 48 calls, 46.6 MiB, 407 ms | 48 calls, 46.6 MiB, 410 ms |
| README repeated to 128 KB | 32.3 ms | 32.3 ms |
| issue input repeated to 128 KB (3,276 links now resolve) | 208 ms | 213 ms |

The peak of 46.6 MiB is that of my test file, not the 13 MiB file of the issue.

| Format or write | base | now |
| --- | --- | --- |
| README repeated to 128 KB, format | 99 ms | 99 ms |
| 16 KB table, no loss | 520 ms | 516 ms |
| 16 KB table of plain texts, with a loss | 119 ms | 120 ms |
| 16 KB table with escapes, with a loss | 3.7 s | 4.3 s |
| 128 KB table with escapes, with a loss (one run, before the last edit) | 42.9 s | 47.9 s |
| many small tables with escapes and a loss, 13 KB together | 1.7 s | 2.6 s |

Only tables with a loss whose source holds a backslash or an underscore pay for the second write. The many small tables were not measured at 128 KB, because the base is too slow.

## Repro

`php repro.php /path/to/carve-php`

```php
<?php
require $argv[1] . '/vendor/autoload.php';
use MarkupCarve\Carve\{Carve, Options, Writer\Writer};
use MarkupCarve\Carve\Option\HeadingIds;
$off = new Options(headingIds: HeadingIds::Off);
foreach (["{\$v}: 1\n\n{#own}\n= A {{ \$v }}\n\n[t][A 1]\n", "{\$v}: 1\n\n{#own}\n= C{{ \$v }}\n\n[t][C]\n"] as $source) {
    $tree = Carve::parse($source, $off);
    foreach ([$source, $tree, Carve::decodeTree(Carve::encodeTree($tree))] as $input) {
        echo preg_match('~<p>.*</p>~', Carve::render($input, $off), $m) ? $m[0] : '', "\n";
    }
}
$cell = static fn (string $text): array => ['type' => 'table_cell', 'header' => false, 'children' => [
    ['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $text]]]]];
$row = static fn (string ...$texts): array => ['type' => 'table_row', 'children' => array_map($cell, $texts)];
$table = static fn (array $children, array $more = []): array => ['type' => 'document', 'astVersion' => '3.0', 'children' => [
    $more + ['type' => 'table', 'columns' => [['type' => 'table_column'], ['type' => 'table_column']], 'children' => $children]]];
$body = static fn (array ...$rows): array => ['type' => 'table_body', 'children' => $rows];
$caption = ['caption' => ['type' => 'caption', 'children' => []]];
$foot = ['type' => 'table_foot', 'children' => [$row('a', 'b')]];
$comment = static fn (string $value): array => ['type' => 'comment', 'form' => 'line', 'value' => $value];
$image = $row('a', 'b');
$image['children'][0]['children'][0]['children'] = [['type' => 'image', 'src' => 'u', 'alt' => "a\nb"]];
foreach ([
    '1 alone' => $table([$comment('c'), $body($row('a', 'b'))]),
    '1 beside a caption' => $table([$comment('c'), $body($row('a', 'b'))], $caption),
    '2' => $table([$body($row('a', 'b'), $comment('a '), $row('a', 'b')), $foot, $foot]),
    '3' => $table([$body($image)], $caption),
    '4 backticks' => $table([$body($row('`c`', '_u_'))], $caption),
    '4 one backtick' => $table([$body($row('`x', 'b'))], $caption),
    '4 class' => $table([$body($row('a', 'b'))], ['attrs' => ['classes' => ['a b']]]),
    '4 blank' => $table([$body($row(' a', 'b'), $row('`c`', 'b'))], ['caption' => $caption['caption']]),
    'feet, text a' => $table([$body($row('a', 'b')), $foot, $foot]),
    'feet, text `x' => $table([$body($row('`x', 'b')), $foot, $foot]),
] as $name => $tree) {
    $first = (new Writer())->writeWithDiagnostics($tree);
    $second = Carve::format($first->source);
    echo "$name: ", json_encode($first->source, 64), $second === $first->source ? ' = second' : ' second: ' . json_encode($second, 64), "\n";
    foreach ($first->diagnostics as $entry) {
        echo '    ', $entry->code->value, ' ', $entry->path, "\n";
    }
}
```

Output on this branch:

```
<p><a href="#own">t</a></p>
<p><a href="#own">t</a></p>
<p><a href="#own">t</a></p>
<p>[t][C]</p>
<p>[t][C]</p>
<p>[t][C]</p>
1 alone: "%% c\n| a | b |\n" second: "%% c\n\n| a | b |\n"
    structure-unspellable /children/0
1 beside a caption: "%% c\n| a | b |\n" second: "%% c\n\n| a | b |\n"
    structure-unspellable /children/0/children/0
    structure-unspellable /children/0/caption
2: "{footer-rows=2}\n| a | b |\n%% a\n| a | b |\n| a | b |\n| a | b |\n" = second
    field-unspellable /children/0/children/0/children/1/value
    structure-unspellable /children/0/children/1
3: "| ![a b](u) | b |\n" = second
    field-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/alt
    structure-unspellable /children/0/caption
4 backticks: "| \\`c\\` | \\_u_ |\n" = second
    structure-unspellable /children/0/caption
4 one backtick: "| `x | b |\n" = second
    structure-unspellable /children/0/caption
4 class: "{class=\"a b\"}\n| a | b |\n" second: "{.a .b}\n| a | b |\n"
    field-unspellable /children/0/attrs
4 blank: "{table header-rows=0}\n```csv\n a,b\n`c`,b\n```\n" = second
    structure-unspellable /children/0/caption
feet, text a: "{footer-rows=2}\n| a | b |\n| a | b |\n| a | b |\n" = second
    structure-unspellable /children/0/children/1
feet, text `x: "{footer-rows=2}\n| `x | b |\n| a | b |\n| a | b |\n" = second
    structure-unspellable /children/0/children/1
    structure-unspellable /children/0/children/2
```

Lines of the base that differ (`<` base, `>` this branch):

```
1,2d0
< <p>[t][A 1]</p>
< <p>[t][A 1]</p>
6a5,6
> <p>[t][C]</p>
> <p>[t][C]</p>
18c18
< 4 backticks: "| \\`c` | _u_ |\n" second: "| \\`c\\` | \\_u_ |\n"
---
> 4 backticks: "| \\`c\\` | \\_u_ |\n" = second
```

DONE
