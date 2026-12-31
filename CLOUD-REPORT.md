# Djot import: six findings after the move to php-collective/djot 0.1.39

Base: `cloud/base-php-djot`. "Before the move" is `cloud/base-php9` with php-collective/djot 0.1.37. The oracle is
`@djot/djot` 0.3.2.

## What changed

All six findings are fixed. The library is untouched. The tests are in
`tests/Import/DjotContainerBorders8040Test.php` (36 cases). For each finding its cases were run against the old source
first, and the input of the finding failed there. Some cases only guard readings that were right already.

| Finding | Commit | Change |
| --- | --- | --- |
| 5 refused group | `6de85fc` | A group that fails on the last line at hand is complete only if no blank line of the same container follows in the source. |
| 1 bare marker in a quote | `7584be3` | The line below a bare `:` is compared by its source column. |
| 2 lazy line below definitions | `56c9346`, `26951e1` | For the scan of a list item, a `:` left of the first one is moved into the column of the first one. |
| 3 sibling fence | `95a419b` | In a task item a fence that ended the definitions is no longer moved into the last description. |
| 4 tabs in terms | `bf5cef2`, `8d54881` | Each term knows its own lines, and white space cut off the end is left out of the comparison. |
| 6 loose task lists | `65c7983`, `8d54881` | A task box counts as content, so the blank line above the item makes the list loose. |

`26951e1` and `8d54881` are follow-ups: the generated comparison showed cases that the fixes for 2 and 6 had made worse
than the base. They are separate commits because the first ones were pushed already.

The fix for finding 2 is the largest one, about 60 lines of code with its helper in `DjotMarkerDefinitions.php`, so it
is at the limit that the task set. The cause is in the library: `OpenTextScanner` keeps the column of the first item for
list items, but not for definition terms. A fix there would make `scannedLines()` unnecessary.

## Tests

- `phpunit` on `tests/Import` and `tests/PublicApi` (`-d pcov.enabled=0 -d memory_limit=3G`, four parallel shards):
  5103 tests, 65646 assertions, 788 skipped, 20 failed. The untouched base: 5067 tests, 65604 assertions, 788 skipped,
  the same 20 failed (`DjotAttributeKeys6557Test` 8, `GfmControlUrl7212Test` 5, `SharedImportCauses7831Test` 4,
  `GfmImportBatch6PortTest` 3).
- `phpunit` on the six test files outside these folders that import Djot: 32 tests, all passed.
- `phpcs` on the changed files: no errors. `check-complexity.php`: 0 functions over 15. `check-internal-types.php` and
  `check-type-ratchet.php`: passed.
- `phpstan` on the changed files with `phpstan.neon`, and on the changed source files with
  `tests/PublicApi/phpstan-max.neon`: no errors in them. A run over the whole repository gives 43 lines (default) and
  93 lines (max) of errors on the base, for example for `Dom\HTMLDocument`, which PHP 8.3 does not have. The branch gave
  the same lines. That run was before the last two commits, the runs on the changed files were after them.

Not run: the other test folders, and CI.

## Repro

`php repro.php` in the root of the repository, with this file:

```php
<?php
require 'vendor/autoload.php';
foreach ([
    1 => "> :\n  > [x]: u\n\n[see][x]\n",
    2 => "- [ ] : x\n  : y\n    ---\nend\n",
    3 => "- [ ] : first\n  :\n    ~~~\n    code\n    ~~~\n",
    4 => ": a\n: b `c\n  -\td`\n",
    5 => "- : {.a\n     - word\n\n- next\n",
    6 => "- [ ] a\n\n- [ ] \t- x\n",
] as $n => $in) {
    $r = MarkupCarve\Carve\Carve::importDocument($in, ...MarkupCarve\Carve\Test\Support\Opts::import(['from' => 'djot']));
    echo "== $n (", count($r->diagnostics), " diagnostics)\n", $r->source;
}
```

Output:

```text
== 1 (0 diagnostics)
> :: %%
> : %%

[see](u)
== 2 (0 diagnostics)
- [ ] :: x
      : %%
      :: y
      : %%

  ***

end
== 3 (0 diagnostics)
- [ ] :: first
      : %%
      :: %%
      : %%

  ```
  code
  ```
== 4 (0 diagnostics)
:: a
: %%
:: b `c
   -	d`
: %%
== 5 (0 diagnostics)
- :: {.a
     \- word
  : %%
- next
== 6 (0 diagnostics)
- [ ] a

- [ ] - x
```

## Generated comparison

20,000 sources per set, up to seven lines each and up to four markers per line. The HTML of the import is compared with
the HTML of djot.js after both are reduced to one form: heading ids, wrappers of raw content, notes that djot.js does
not show and the paragraph tags around a single paragraph in a quote or note are left out. Set 1 is the requested mix.
Set 2 has more definitions, tasks and fences. Sets 3 to 6 are other seeds of these two.

| Set | Before the move | Base | This branch | Matched before the move, not now | Matched on the base, not now |
| --- | --- | --- | --- | --- | --- |
| 1 mixed | 15475 | 16600 | 16609 | 2 | 0 |
| 2 definitions | 16862 | 17961 | 17984 | 2 | 0 |
| 3 mixed | 15601 | 16644 | 16660 | 6 | 0 |
| 4 mixed | 15545 | 16560 | 16578 | 5 | 0 |
| 5 definitions | 16939 | 18024 | 18050 | 1 | 0 |
| 6 definitions | 16924 | 18001 | 18032 | 3 | 0 |

The 19 sources that matched before the move and do not now shrink to these 17. The base reads each of them as this
branch does.

```text
The line below a note with an empty `+` item becomes the term. djot.js: a paragraph below the list.
    ": [^n]: +\nd"
    ": [^n]: +\n]u"
    "> : [^n]: +\n> e"
The list is tight. djot.js: loose.
    "- [ ] > [^n]:\n\n b}"
    "- [x] > [^n]:\n\n    b"
The last line is a paragraph below the list. djot.js: lazy text of the item.
    "-\n- **\n| c"
    "-\n- **\nd"
The last line is a quote. djot.js: text of the paragraph above.
    "- [x] - ][x]\n\n   \\\n > ^ cap"
An open code block loses one blank line at its end.
    "- > a b\n  \t-\t~~~\n    - [ ] `c\n\n"
Two definition lists. djot.js: one.
    "- :\n :   :\t~~~ =html\n  : \\"
The caption line is kept as text. djot.js drops it.
    "> [^n]:\n\t    ^ cap"
No error: the branch keeps the attributes on the paragraph. The tree of djot.js has them too, but its HTML does not
show the paragraph of a tight item.
    "- [ ] \t{.a}\n a"
    "- [ ] \t{.a}\n e"
    "- [ ] \t{.a}\n x"
    "- [ ] \t{.a}\n `"
    "- [ ] \t{k=v}\n e"
    "- [ ] \t{k=v}\n \td`"
```

## Text loss

Words that djot.js shows and the import neither keeps nor reports, in sets 1 and 2: 5 of 40,000 sources, the same five
on the base. No source loses text on this branch only.

```text
"word" goes on with the destination of the unused definition. The comment of tryParseReferenceDefinition() names this
difference for lines that end in white space.
    ": [x]: u\n  \tword  \n"
The text is read into a note that a later note of the same label replaces.
    ">\t[^n]:   d`\n     \\\n{.a .b\n: x\n\n>  [^n]: +\n"
"[x]: u" is a definition that nothing uses. djot.js: text below the open group.
    "  - [ ] | c\n[^n]: note\n\n{.a .b\n\n>  - [ ] - [x] > [x]: u\n`c\td`\n"
    "  \t1. {.a\n\n    [x]: u\ncode\n"
    ">  1. :  [x]: u\n > :code\n  {.a\n:\t>\t[x]: u\n    ---\n"
```

## Speed

128 KB of ordinary Djot (headings, inline markup, lists, a quote, code, tables), the smallest time of four processes
with three runs each:

| | Before the move | Base | This branch |
| --- | --- | --- | --- |
| Djot reading alone | 229 ms | 189 ms | 192 ms |
| Whole import | 1508 ms | 1458 ms | 1422 ms |

The differences to the base are within the noise of the container. With task items that hold definitions in each section
the import took 2043 ms (base 2077 ms, before the move 5037 ms).

## Points of the task that did not match

- About 109 import tests were expected to fail in a cloud container; 20 failed here.
- Finding 3 is not limited to task items in djot.js: a plain item has the fence as a sibling as well. An existing import
  test expects the fence inside the description there, so plain items are unchanged.
- Finding 6 is not limited to a tab: before the move `"- [ ] a\n\n- [ ] - x\n"` was tight too, against djot.js. It is
  loose now.
- Where the item of a refused group ends without a blank line, such as `"- : {.a\n     - word\n- next\n"`, djot.js itself
  drops the text. The branch does so too, as the base did, and reports `import-attribute-dropped`.
- "One commit per finding" does not hold for 2, 4 and 6, see the follow-ups above.

## Still open

- The 17 sources above, apart from the last group, and the five unreported losses.
- A lazy line below such definitions in a quote (`"> - [ ] : x\n>   : y\n>     ---\nend\n"`) is outside the item
  again, but inside the quote, as before the move; djot.js puts it below the quote.

DONE
