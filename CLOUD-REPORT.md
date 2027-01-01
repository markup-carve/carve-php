# Djot import: blank lines and attribute groups

Base: `origin/cloud/base-php-djot2` (3f8c21016). Oracle: `@djot/djot` 0.3.2. Library: `php-collective/djot` 0.1.39, compared with `origin/main` and 0.1.37.

## What changed

The two findings of the review, one commit each:

1. `4c28dbac3` A blank line right of the brace no longer refuses a multiline attribute group. `isAboveBlank()` became `groupBlanks()`: it compares the length of the blank source line with the column of the `{`. djot.js also refuses a failed group when another blank line follows the wide one, so `- {.a\n   - word\n   \n\n- b\n` stays text.
2. `aca98f153` A group that closes in front of more text, or that fails at the end of its line, has ended there. The blank line below it belongs to the list again.

Found by the generated comparison, all present on the base, one commit per cause:

3. `3e6345afe` `- b\n\n- x\n  y\n\n  - z\n` became a tight list. This is an ordinary document: two items with a blank line between them, the second with two lines of text and a nested list.
4. `09bd2d2b8` A `{%` line below a quoted item became text of the item instead of ending the quote.
5. `593652900` and `ac68036ce` `:\n {\n }\n` lost both lines without a report. They are text of the term now. The second commit keeps terms with a lazy line below a block-like line as they were.
6. `c59370e2f` An open fence in a nested item lost the last blank line of its content.

`a48cca1dc` wraps two test lines that phpcs refused on the base. `1e2f9cbcb` keeps the type ratchet at its baseline.

## Repro

Rendered HTML (shortened), then the imported source. "main" is `origin/main` with 0.1.37.

```
'- {.a\n   - word\n   \n'
  djot.js  <ul><li></li></ul>
  main     <ul><li></li></ul>             import-attribute-dropped   '- %%\n'
  base     <ul><li>{.a - word</li></ul>   no report                  '- \\{.a\n  \\- word\n'
  branch   <ul><li></li></ul>             import-attribute-dropped   '- %%\n'

'- {\n   } tail\n\n- b\n'
  djot.js  <ul><li></li><li><p>b</p></li></ul>
  main     <ul><li><p>{ } tail</p></li><li><p>b</p></li></ul>   '- {\n  } tail\n\n- b\n'
  base     <ul><li>{ } tail</li><li>b</li></ul>                 '- {\n  } tail\n- b\n'
  branch   <ul><li><p>{ } tail</p></li><li><p>b</p></li></ul>   '- {\n  } tail\n\n- b\n'
```

To repeat the two: `php -d pcov.enabled=0 vendor/bin/phpunit --no-coverage tests/Import/DjotContainerBorders8040Test.php`

```
OK (54 tests, 74 assertions)
```

Each new test for a fix failed before its fix. A few new cases are guards that passed before.

## Generated comparison

Six sets of 20,000 different sources, up to seven lines: three random mixes of all the named parts (general, attribute groups, definitions) and three sets of better nested lists. The HTML of the imported source was compared with the HTML of djot.js, without ids, white space and back links. A call to each defined note was added, so that text in a note is visible.

| | origin/main | branch |
|---|---|---|
| same reading as djot.js | 79,796 | 81,978 |
| exceptions | 0 | 0 |

- Right on the branch only: 2,186.
- Right on origin/main only: 4, listed under "Still open".
- Neither equals djot.js, and the two differ: 1,794. These were not examined one by one.
- Same right reading, other reports: 809. In the three general sets nearly all are an `import-attribute-dropped` or `import-whitespace-normalized` that origin/main did not give; the three list sets were only counted.

The absolute numbers include known differences that are no reading errors, such as a caption without a table, which djot.js drops and the import keeps.

## Time and memory

Peak memory and time of one import of 128 KB, PHP 8.3, one run each (two for the first two rows).

| Input | main | base | branch |
|---|---|---|---|
| ordinary Djot | 1.3 s, 90 MB | 1.3 s, 92 MB | 1.3 s, 92 MB |
| `- `, 60 spaces, `: x` per line | 0.46 s, 42 MB | 0.41 s, 42 MB | 0.41 s, 42 MB |
| `- `, 2,000 spaces, `: x` per line | 0.02 s, 24 MB | 0.02 s, 26 MB | 0.02 s, 26 MB |
| finding 1 repeated | 1.1 s, 88 MB | 9.4 s, 179 MB | 1.2 s, 84 MB |
| finding 2 repeated | 1.8 s, 82 MB | 1.8 s, 86 MB | 1.8 s, 84 MB |
| cause 3 repeated | 3.2 s, 146 MB | 3.2 s, 152 MB | 3.1 s, 152 MB |
| `> - x` and `{% c` repeated | 4.2 s, 208 MB | 3.9 s, 212 MB | 4.2 s, 212 MB |
| `: {`, `  }`, `c` repeated | 2.2 s, 106 MB | 1.6 s, 106 MB | 3.5 s, 151 MB |

The last row is slower because the base dropped that text and the branch keeps it. Half the input takes half the time (1.75 s).

## Files of the spec repository

1,322 `.crv` and `.md` files of `markup-carve/carve` main: HTML, formatted source, lint findings, the Djot import with its reports, and for `.md` files the Markdown import. Base and branch give the same output for every file. No differences to list. This ran before `1e2f9cbcb`, which only takes a return type off a closure.

## Tests

PHP 8.3.6, phpunit by folder with `-d pcov.enabled=0 -d memory_limit=3G`.

| Part | Tests | Failed on the branch | Failed on the base |
|---|---|---|---|
| tests/Import | 4,690 | 20 | the same 20 |
| tests/Cli, tests/Conformance | 16,791 | 89 | the same 89 |
| tests/ProseMirror, PublicApi, Extension | 3,355 | 0 | not run |
| tests/Writer, Export | 9,107 | 0 | not run |
| tests/Performance | 3 (1 skipped) | 0 | not run |
| all other folders and the files in tests/ | see below | 0 | not run |

- The 109 failures are 8 in `DjotAttributeKeys6557Test`, 12 in three GFM and shared import tests, and 89 import fixtures of all formats. I did not look for their cause in this container.
- The other folders ended with OK each, for example Lint 11,995, Json 2,429, Html 1,445, Block 1,278, Render 1,135.
- After the last commit the Djot tests and the type ratchet test ran again: 1,273 tests, the same 8 failures.
- phpcs over the repository: clean at the last full run, and the one file changed after it is clean too.
- phpstan over the repository: 44 errors on the base and the same 44 on the branch. One is in a Djot file, `DjotBlockLists.php:357`, which this branch does not touch.
- check-complexity, check-internal-types, check-type-ratchet, generate-tables --check, generate-api --check, api-reference --check, check-spec-pin-is-tag, check-ledger-refs with its test, import-fixture-ratchet: passed.

## Points that did not match the task

- Finding 2: djot.js also drops ` tail`. The import keeps it, as origin/main does. Only the loose list was restored.
- djot.js gives the attributes of a failed group to the next block, `- {.a\n   - word\n   \n- b\n` gives `b` the class. The import drops and reports them, as before.
- The list of older cases to check on the base was empty apart from the two findings, and both still existed. No clause of the spec was needed: djot.js decides the reading.

## Still open

- `- [ ] : x\n  : y\n    ---\nend\n`: `end` is inside the item, djot.js puts it below the list. Left as asked.
- `- x\n\n- - y\n-\n` (2 of the 4 sources): the list is loose, tight in djot.js. A list that ends in an empty item keeps the reading of the library, because the shared import fixtures expect it. An empty item has no known source line, so the two shapes cannot be told apart there yet.
- `> * a\n>  ~~~\n> t\n{\n` (1 source): `{` is text of the quote, djot.js ends the quote. `DjotLazyRefusedAttribute6503Test` expects this for `> foo\n{.a\nx\n`, and origin/main reads that simple shape the same way. djot.js disagrees with that test.
- `(1) ~~~\n>  : >- x\n  > {.a\t\n      {% c\n  > {.a}\n>  ``` x\n      \n` (1 source): the last line of the quote is read as a code block. Shorter forms are right; the cause is not known.
- An open fence in an item of the document itself still loses one blank line at its end, as on origin/main. `DjotUnclosedFenceBlank7444Test` expects that, djot.js keeps the line.

## Changelog lines

- Djot import: an attribute group above an indented blank line is dropped with a report again, not written as text.
- Djot import: a blank line below a closed attribute group with text behind it makes the list loose again.
- Djot import: a list stays loose when an item with several lines of text and a nested list follows a blank line.
- Djot import: a line that opens an attribute comment ends the quote above it when that quote ends in a list item.
- Djot import: a refused attribute group in a definition term is kept as text and no longer lost.
- Djot import: an open code fence in a nested list item keeps its last blank line.

DONE
