# Djot import: regressions from the review

Branch `cloud/b6-php-djot`, on `origin/main` at `dd6b02009`. Commits: the update to `php-collective/djot` 0.1.39 (rebased), one commit with the fixes, and this report.

Result: all seven findings are fixed. In 30,000 random sources, 26 that matched djot.js on main no longer do; before the fixes there were 135. They are listed below.

## Rebase

The only conflict was `tests/PublicApi/type-ratchet-baseline.json`. I took the file of main and ran `php scripts/check-type-ratchet.php --write-baseline`: `mixed` 2125 to 2118, `undocumented_array` 481 to 480, `static_methods` 2560 to 2554. The fixes do not change these counts.

## The findings

"main" has version 0.1.37 of the library, "before" is the rebased commit without the fixes, "now" is the branch. For djot.js 0.3.2 the block tree is shown: `DL` definition list, `DT` term, `DD` description, `UL`/`OL`/`TASK` list with `t` for tight and `l` for loose, `BQ` quote, `P` paragraph, `H1` heading, `[^n](...)` a note. The trees of main and of the branch are equal to it for every source here.

```
Finding 1: "[go][x]\n\n: [x]: first\n  - [x]: second\n"
  main    "[go](second)\n\n:: %%\n: - %%\n"  diagnostics: none
  before  "[go](first)\n\n:: %%\n: - %%\n"  diagnostics: none
  now     "[go](second)\n\n:: %%\n: - %%\n"  diagnostics: none
  djot.js P"<a second>go</a>" DL(DT"" DD(ULt(LI())))
Finding 1 (note): "go[^x]\n\n: [^x]: first\n  - [^x]: second\n"
  main    "go[^x]\n\n:: %%\n: - %%\n\n[^x]: second\n"  diagnostics: none
  before  "go[^x]\n\n:: %%\n: - %%\n\n[^x]: first\n"  diagnostics: none
  now     "go[^x]\n\n:: %%\n: - %%\n\n[^x]: second\n"  diagnostics: none
  djot.js P"go[^x]" DL(DT"" DD(ULt(LI()))) [^x](P"second")
Finding 2: "- :\n  ~~~=html\n  hello\n  ~~~\n"
  main    "- :: %%\n  : %%\n\n  ```=html\n  hello\n  ```\n"  diagnostics: none
  before  "- :: %%\n  : ```\n    hello\n    ```\n"  diagnostics: field-unspellable
  now     "- :: %%\n  : %%\n\n  ```=html\n  hello\n  ```\n"  diagnostics: none
  djot.js ULt(LI(DL(DT"" DD()) RAW:html"hello\n"))
Finding 3: ":\n  {.c}\n  [link]: url\n\nx[link][]\n"
  main    ":: %%\n: %%\n\nx[link](url){.c}\n"  diagnostics: none
  before  ":: %%\n: %%\n\nx[link](url)\n"  diagnostics: none
  now     ":: %%\n: %%\n\nx[link](url){.c}\n"  diagnostics: none
  djot.js DL(DT"" DD()) P"x<a url{class=c}>link</a>"
Finding 3 (no block): ":\n  {.c}\n"
  main    ":: %%\n: %%\n"  diagnostics: import-attribute-dropped
  before  ":: %%\n: %%\n"  diagnostics: none
  now     ":: %%\n: %%\n"  diagnostics: import-attribute-dropped
  djot.js DL(DT"" DD())
Finding 4: ": [^n]: note\n\nafter[^n]\n"
  main    ":: %%\n: %%\n\n[^n]: note\n\nafter[^n]\n"  diagnostics: none
  before  ":: %%\n: %%\n\nafter[^n]\n\n[^n]: note\n"  diagnostics: none
  now     ":: %%\n: %%\n\n[^n]: note\n\nafter[^n]\n"  diagnostics: none
  djot.js DL(DT"" DD()) P"after[^n]" [^n](P"note")
Finding 5: "- [ ]\n  > - ~~~\n  >   x\n  >   ~~~\n  >\n  > a\n  >\n  > b\n"
  main    "- [ ] > - ```\n  >   x\n  >   ```\n  >\n  > a\n  >\n  > b\n"  diagnostics: none
  before  "- [ ] > - ```\n  >   x\n  >   ```\n  >\n  > a\n  > b\n"  diagnostics: none
  now     "- [ ] > - ```\n  >   x\n  >   ```\n  >\n  > a\n  >\n  > b\n"  diagnostics: none
  djot.js TASKt(LIo(BQ(ULt(LI(CODE:"x\n")) P"a" P"b")))
Finding 6: "- a\n{name}\n"
  main    "- a\n  {name}\n"  diagnostics: none
  before  "- a\n\n{name}\n"  diagnostics: none
  now     "- a\n  {name}\n"  diagnostics: none
  djot.js ULt(LI(P"a\n{name}"))
Finding 7: ": {k=\"{}\"}\n  # h\n"
  main    ":: %%\n: {k=\"{}\"}\n  = h\n"  diagnostics: none
  before  ":: # h\n: %%\n"  diagnostics: none
  now     ":: %%\n: {k=\"{}\"}\n  = h\n"  diagnostics: none
  djot.js DL(DT"" DD(H1{k={}}"h"))
```

Main and djot.js agree on all of them, so no old test had to win over djot.js.

## What changed

- **Findings 1, 3, 4, 7** had one cause: blocks on a definition marker were cut out and parsed after the list. `DjotMarkerDefinitions` now only marks the first line of such a block, and the library reads the whole item in order. The separate parsing is gone. The mark is set in full for every accepted group, so braces in a quoted value and groups over several lines work too.
- **Finding 2**: a fence belongs to a bare marker only if its source column is past that marker. An owned raw block keeps its format.
- **Finding 5**: quote paragraphs are joined only where the marker line of the task item opens the quote and the next line ends the fence. That is the form `DjotTaskColumn6992Test` pins. djot.js keeps those paragraphs apart as well; the test stays, as told.
- **Finding 6**: a group that djot.js refuses gets another mark, which the library does not trim. This also fixes terms, descriptions and nested lists.

The deleted line rewriting is not back. No complexity limit and no `phpcs:disable` was added.

Found by the comparison and fixed too:

- `- [ ] : a`, `    : b`: the terms of a task item were split into two definition lists.
- `> x`, `> | c |`, `lazy`: the lazy line left the quote. The same happened in a note.

## Changed expectation

`DjotParser8040Test`, case "a line that an empty note does not hold": the note now comes right after the definition list and before `y`. The first commit had added this case with the wrong place; finding 4 names the right one, and main gives the same output. No other expectation, fixture or snapshot changed.

## Tests

PHP 8.3.6 in the cloud container.

- New `tests/Import/DjotMarkerBlocks8040Test.php`: 20 tests, 21 assertions, pass. 18 of them fail without the fixes. 18 pass on main; the other two (a group over two lines, a line after a term below a definition) are wrong on main and right in djot.js.
- `Djot*` tests and the Djot import fixtures, in four parts: 3750 tests, 7845 assertions, 23 failures, 6 skipped. 4 of the failures are GFM and HTML cases that the filter also takes in. The other 19 are Djot tests.
- **The same 19 Djot tests fail on `origin/main` in this container**, and the 4 others fail there as well: main has the same count of failures in each part. They are 11 cases of `ImportFixturesTest` and 8 of `DjotAttributeKeys6557Test::testKey`. I did not look for the cause.
- `--filter 'ImportCommand'`: 20 tests, 197 assertions, pass.
- `--filter 'TypeRatchet|PublicApi|InternalType|Readme|ComposerTest'`: 431 tests, 12512 assertions, pass.
- `vendor/bin/phpcs` on the changed files: pass, after setting `installed_paths` in `vendor`.
- `vendor/bin/phpstan`: 43 errors, line for line the same as on main (PHP 8.3 has no `Dom\HTMLDocument`). None is in `src/Import/Hub`.
- `php scripts/check-type-ratchet.php`, `php scripts/check-complexity.php`, `php scripts/check-internal-types.php`: pass.
- Not run: the full test suite, and any PHP version other than 8.3.

## Comparison with djot.js

Block trees with their text, attributes, tightness and notes, 5000 sources per seed. "Worse" matched on main and does not match now; "better" is the reverse.

| Source | Match on main | Match now | Better | Worse before the fixes | Worse now |
|---|---|---|---|---|---|
| seed 31 | 4112 | 4287 | 181 | 22 | 6 |
| seed 32 | 4092 | 4268 | 179 | 19 | 3 |
| seed 41 | 4075 | 4241 | 173 | 23 | 7 |
| seed 42 | 4034 | 4227 | 196 | 24 | 3 |
| seed 51 (new) | 4084 | 4281 | 202 | 23 | 5 |
| seed 52 (new) | 4081 | 4280 | 201 | 24 | 2 |
| 2333 Djot fixture sources | 1592 | 1645 | 54 | not measured | 1 |

The one fixture is `{__proto__=v}` above a note: djot.js loses the attribute, as `__proto__` is no normal key in JavaScript.

For seeds 31 and 52 and the fixtures I also compared the import output and the diagnostics wherever main and the branch have the same tree. The output never differed and no diagnostic of main was missing. The branch adds `import-attribute-dropped` for a group on the marker line with no block after it (`: {.c}`); main dropped that group without a word.

### Worse than main, not fixed

I judged these 26 as shapes that a person would hardly write:

- the columns of definition markers go back and forth (31-4840, 31-1579, 41-239, 41-2877, 41-4478, 41-3657, 42-3601, 51-2950, 52-3037, 52-2270)
- an unclosed fence loses the blank line at its end (31-2268, 31-3517, 32-3934, 32-3378)
- code in a task item that is indented with a tab above and spaces below keeps extra spaces (31-3530, 41-3777, 41-4052, 42-648, 51-918)
- a fence or div on a definition marker in a task item, with its next line left of that marker (41-3372, 51-453, 51-4802)
- an item starts with a refused group and has a later line that looks like a block, then a lazy line (32-4891, 42-1952)
- tightness: a note in a quote of a task item (31-3723), and a list with odd indents in a quote (51-870)

```
31-1579 "1. : [^m]: ``` =html\n  : {.c} t\n\n\n   : x[y][] w\n"
31-2268 "> : * t {.c}\n>   2. para\n>   ~~~\n>      t {.c}\n>   \t```\n>\n"
31-3517 "1. : > {name}\n    > ## k\n  : - [ ]\n     1. ~~~\n        - [x] {.c\n        > ```=html\n        : b\n\n"
31-3530 "\n a. - y z\n\t- [ ] ~~~\n  > [^m]: `c`\n\n    :::\n- [x] > {.c} t\n    - * t {.c}\n"
31-3723 "- [ ] > [^n]: # h\n\n    ## k\n  2. _e_\n\n\n"
31-4840 "1. - [x] a\n  : - >\n  \t: - - -\n\n     `c`\n"
32-3378 "> - > {% c %}\n>   2. {.a\n>   \t- ``` =html\n>   ~~~\n>      > {.a\n>     - [ ] para\n>\n"
32-3934 "\n2. t {.c}\n\n: : ## k\n  - ``` =html\n\n\n"
32-4891 "    > [^n]: t {.c}\n1. {name}\n      a. x\n  [x]:\nfoo bar\n: `c`\n"
41-239 "1. 1.\n> :\n    > : b\n`c`\n"
41-2877 "- [ ] : [x]:\n\n     :\n      |a|b|\n\n"
41-3372 "* [^m]:  .b}\nt {.c}\n - b\n\t- [ ] : ~~~ php\n    [y]: v\n{.c\n"
41-3657 "\n - - -\n-\n\t: > y z\n\t: a. ~~~\n  : 2. - - -\n"
41-3777 "\t- [x] ```=html\n    : {#i}\n\n  - para\n  [^n]: [^m]: {#i}\n"
41-4052 "    {k=\"{}\"}\n\t- [x] ```=html\n      * - {% c %}\n\t- [^m]: |a|b|\n\n  - [ ] ``` =html\na. : a\n"
41-4478 ": * [x]: u\n   : ***\n    : > [y]: v\n"
42-648 "- [ ] : # h\n: ***\n\t: - [ ] ~~~\n\n      > ``` =html\n    - > ~~~\n"
42-1952 "> - {name}\n>  : > a\n>       :::\n> go[^n]\n>    - go[^n]\n"
42-3601 "1. - - y z\n    : : x\n     : 1. [x]:\n"
51-453 "\t- [ ] : :::\n    : b\n\n[^n]: ***\n    [^n]: 2. :::\n"
51-870 ">   - _e_\n>\n> - b\n>   - -\n>       -\n>\n>   - ## k\n> x[y][] w\n"
51-918 "\t- [x] ~~~\n      > >\n  > # h\n## k\n: 1. b\n"
51-2950 "> 1. > ``` =html\n> \t[^m]: {.a\n> \t: : |-|-|\n>   : {.c}\n>   : * t {.c}\n"
51-4802 "> - [ ] : - [x] {.c} t\n>   x\n>   \t: ```=html\n>      > - |a|b|\n"
52-2270 " - [ ] {.c}\n  - [ ] t {.c}\n: >  .b}\n* a\n  - # h\n> : ## k\n      > : para\n"
52-3037 "- [ ] : {.c}\n       .b}\n  \t: * {name}\n    2. [^m]: para\n"
```

## Repro

```
$ printf '[go][x]\n\n: [x]: first\n  - [x]: second\n' | php bin/carve import --from djot -
[go](second)

:: %%
: - %%
$ printf -- '- a\n{name}\n' | php bin/carve import --from djot -
- a
  {name}
$ printf ': [^n]: note\n\nafter[^n]\n' | php bin/carve import --from djot -
:: %%
: %%

[^n]: note

after[^n]
```

## Time

Import of 128 KB, best user CPU time in seconds over several runs. The container is noisy: the same input varied by up to 40 % between runs, so smaller differences mean nothing.

| Input | main | Before the fixes | Now |
|---|---|---|---|
| lists | 5.72 | 5.50 | 5.65 |
| quotes | 1.35 | 1.27 | 1.23 |
| definitions | 1.49 | 1.25 | 1.32 |
| notes | 1.05 | 1.05 | 1.20 |
| attributes | 1.32 | 1.14 | 1.17 |
| definitions with a reference | 2.03 | 1.73 | 1.91 |
| definitions with a note | 1.77 | 2.08 | 1.89 |
| definitions with `{.c}` above a heading | 1.82 | 3.08 | 3.03 |
| refused groups below items | 3.50 | 5.71 | 3.93 |
| definitions in task items | 3.93 | 5.02 | 4.50 |
| definitions with an open group | 5.11 | 4.87 | 5.10 |

`{.c}` above a heading is slower than on main because main read the heading as term text there; now each one is a heading with a class and an id.

## Points of the task that did not match

- The random generator of the first round was not committed. I wrote a new one and used the same seed numbers, so the sources are not those of the first round.
- The review says that the fence test depends on a fence "not indented past" the marker. The pinned test has a fence that is indented past its own marker, only not past the first marker of the list. So the column check and the test do not conflict.
- Skipped as told: codex review, release PR, CI result, API corrections. `CHANGELOG.md` is unchanged.

## Still open

- The 26 sources above.
- `: {.c}` with no block left in the item: djot.js gives the group to the next block after the list. The import drops and reports it.
- `dropDescriptionAttributes()` in `DjotBlockDefinitions` looks unused with 0.1.39: 7333 sources never reached its removal code. I left it, as it is not part of the findings.

DONE
