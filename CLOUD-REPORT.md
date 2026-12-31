# Djot import with `php-collective/djot` 0.1.39 (issue 8040)

Base: `main` at `f9cad27c0`. One commit for the issue, this report on top.

## What changed

- `composer.json`: `require-dev` is `0.1.39`, `conflict` is `<0.1.39 || >=0.1.40`, and the `suggest` text names 0.1.39. The README names 0.1.39 too.
- The four sources of the issue import as Djot reads them.
- The library now tracks source columns itself, and it needs the lines as written. The old line rewriting of the import broke that: with only the new version and adapted signatures, 106 more tests failed and some inputs did not end. So that rewriting is gone. 14 helper classes under `src/Import/Hub` have no use left and are deleted; `DjotBlankCodeLines` is now `DjotCodeLines`.
- New `DjotMarkerDefinitions`: a definition, note or attribute group that starts a definition item. An attribute group above a block in a definition now stays with the block (`: {.c}` above `# h`), as in djot.js.
- The type ratchet baseline is lowered: `mixed` 2134 to 2127, `undocumented_array` 481 to 480, `static_methods` 2560 to 2554.

No existing expectation, fixture or known-failure list changed.

### Overrides that stay

An existing test or fixture fails without each of these. For the first three and the fifth, djot.js 0.3.2 reads the input differently from the test. The Carve spec does not decide it (C2-T-003 leaves Djot import outside), so the test was kept.

| Form | Pinned by |
|---|---|
| Unclosed `{.a` line below a quote stays in the quote | `DjotLazyRefusedAttribute6503Test` |
| A bare `:` in a list item owns the fence on the next line, also when the fence is not indented past it | `DjotQuoteFence7142Test` |
| Quote paragraphs after a nested fence in a task item are joined | `DjotTaskColumn6992Test` |
| Line break before an invalid attribute line at the end of a heading | fixture `test-djot-ee8c1c40c7` |
| A list that ends in an empty item after a blank line is loose | fixtures `test-djot-3868380d50`, `6c28ce5f2d`, `c0ee7630e6` |

The third one looks like a wrong expectation: djot.js has separate paragraphs in its tree, but its HTML shows them without `<p>` because the list is tight.

## Changelog line

- Djot import supports `php-collective/djot` 0.1.39 and needs that version. Text after a fence in a quote is a paragraph of its own, an attribute group left open ends a heading, a tab separates a heading marker from its text, and a fence of any length closes.

## Tests

PHP 8.3.6 in the cloud container.

- New `tests/Import/DjotParser8040Test.php`: 8 tests, 8 assertions, all pass. All 8 fail on the base with 0.1.37.
- Targeted classes (all `Djot*` tests, the import fixtures and clause cases, the import command and related importer tests), run in four parts with `vendor/bin/phpunit --filter`: 5275 tests, 13005 assertions, 19 failures, 489 skipped.
- **The same 19 tests fail on the base in this container, with 0.1.37.** There are no other failures. They are 11 cases of `ImportFixturesTest` (`test-djot-08fa279cb1`, `0a1ce78d22`, `270b2a6b2f`, `3e8ced2256`, `755a9980ab`, `856ccc1b55`, `85c2514162`, `ba1dfecb78`, `c890488f04`, `ca649c8f23`, `d20c02cafe`) and 8 of `DjotAttributeKeys6557Test::testKey`. The cause was not examined further; the libxml version of the container is a guess.
- `vendor/bin/phpunit --filter 'PublicApi|TypeRatchet|InternalType|ComposerTest|Readme'`: 431 tests, 12504 assertions, pass.
- `vendor/bin/phpcs`: pass for the full project. The container needed `installed_paths` set in `vendor`.
- `vendor/bin/phpstan`: no errors in `src/Import/Hub`. The full run reports 43 errors in `HtmlImageTableTokens`, `HtmlParser`, `WideTags` and `Width`, the same as on the base (PHP 8.3 has no `Dom\HTMLDocument`).
- `php scripts/check-type-ratchet.php`, `php scripts/check-complexity.php` and `php scripts/check-internal-types.php`: pass.

Comparison of the block trees with djot.js 0.3.2:

| Input | Differs on base | Differs now |
|---|---|---|
| 2422 sources from the shared fixtures | 650 | 649 (0 worse) |
| 10,000 random sources (seeds 31, 32) | 1397 | 1264 (7 worse, 140 better) |
| 6,000 random sources (seeds 41, 42) | 798 | 727 (4 worse, 75 better) |

The last row is the final code; the first two rows were measured shortly before its last small changes.

## Repro

```
$ printf '> # h\n> ~~~\noutside\n' | php bin/carve import --from djot -
> = h
>
> ```
> ```

outside
$ printf '# h\n{.c\nx\n' | php bin/carve import --from djot -
= h

\{.c
x
$ printf '#\tH\n' | php bin/carve import --from djot -
= H
$ php -r '$f=str_repeat("`",70000);echo "$f\ncode\n$f\nafter\n";' | php bin/carve import --from djot -
```
code
```

after
```

On the base the first source has `outside` in the code block, the second is one heading of three lines, the third is a paragraph, and the fourth warns `preg_match(): Compilation failed` and does not close the fence.

## Time

Import of 128 KB from Djot, best user CPU time in seconds, base and new in turn:

| Input | Base | New |
|---|---|---|
| prose | 0.83 | 0.82 |
| headings | 5.09 | 4.64 |
| lists | 2.29 | 2.32 |
| quotes | 0.93 | 0.89 |
| nested quotes | 1.40 | 1.21 |
| definitions | 1.96 | 1.74 |
| long definition list | 1.79 | 1.68 |
| attributes | 1.40 | 1.41 |
| one quote | 0.23 | 0.24 |
| one list | 1.05 | 0.86 |
| one long item | 0.68 | 0.62 |
| notes | 1.43 | 1.50 |
| code | 0.26 | 0.22 |
| unclosed groups below quotes | 6.51 | 6.43 |
| definitions of a group only | 3.38 | 3.08 |
| tables | 5.08 | 5.09 |

Repeated runs differed by up to 20 %, so differences of a few percent are noise. One input is slower for a reason: definitions with `: {.c}` above `# h` take 3.05 s instead of 2.57 s. The base read each `# h` there as term text; now each is a heading, with an id and a class.

## Points of the task that did not match

- "Remove overrides only where a test shows that they are unnecessary": many old overrides could not be tested one by one, because they no longer work with 0.1.39 at all. They were removed together, and what the tests then missed was added back.
- The commit is larger than "small": 0.1.39 changed the methods the import overrides.
- Both comments on the issue are only hold notes and add no requirement.
- Skipped as told: codex review, release PR, CI result, API corrections. `CHANGELOG.md` is unchanged.

## Still open

- Rare nested shapes from the random comparison that matched djot.js before and do not now:
  - `  - | c |`, `     :`, then a fence that is not indented past the `:`. This follows from the second override in the table.
  - `- - `, `   : `, `    : `: read as two items of one definition list; djot.js nests them.
  - `: [^n]: > `, `x y`, `  ***`, `: `: `x y` becomes a paragraph after the list and the rest is read as definitions; djot.js reads all of it as that paragraph.
  - `1. `, `  : [^n]: `, `   - `, `    [^n]: y` with the list indented by a tab: the later note is lost to the empty one.
  - `1. [^n]: `, a blank line, `1. `: the list is loose; djot.js has it tight. This follows from the last override in the table.
  - A raw block in a quote (`> ``` =html`) with later lines `   > ` and `   > - - -`: the first content line is empty; djot.js keeps `> ` in it.
- An attribute group in a definition item with no block left in the item is dropped, as on the base. djot.js gives it to the next block after the list.
- The decision whether the expectations in the table above should follow djot.js.

DONE
