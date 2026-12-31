# Cloud report: render and import fixes

Base: `main` at f9cad27c0. All three bugs were reproduced there first. One commit per issue, each with its test.

## What changed

- **8057, column widths.** `Decimal::percent()` writes the width times 100 as the shortest decimal that gives the width again when divided by 100, the rule carve-js uses. Both table renderers call it.
- **7976, image description in a Markdown import.** The pass in `ImageAltText.php` that removes HTML tags ran for GFM only. It now runs for Markdown too, when the input holds an image and a `<`.
- **8056, references to a heading with a snippet.** The readonly renderer already derived the heading ids again from the expanded text (`TypedHeadingIds`), but kept the references as the parse had resolved them. It now looks up each reference that has no definition again, against the expanded headings. A reference no heading matches is written as text. This also fixes `headingIds: off` with an authored id on the heading, which had the same bug.

## Changelog lines

- Table column widths are written without a rounding error: `{widths=7}` gives `7%`, not `7.000000000000001%`.
- Markdown import: HTML tags in an image description are dropped, as in GFM import.
- A reference to a heading with a snippet in its text gives the same link on every render route, and no route links to an id that only exists without the snippet.

## Tests

New tests, run on `main` and on this branch:

- On `main` 18 of the 23 fail: 16 failures and 2 errors. The 2 errors are tests that call `Decimal::percent()`, which `main` does not have. The other 5 cover behavior that was already right.
- On this branch all 23 pass: `ReadonlySnippetHeadingReference8056Test` (12), `ColumnWidthPercent8057Test` (4), `MarkdownImageAltHtml7976Test` (7).

Full suite on this branch, run in parts by folder. `OK` includes skipped tests.

| Part | Tests | Result |
| --- | --- | --- |
| tests/Html | 1411 | OK |
| tests/Render | 1132 | OK |
| tests/Conformance, corpus test included | 15273 | 89 failures, all in `ImportFixturesTest` |
| tests/Import | 4510 | 20 failures |
| tests/Writer | 9336 | OK |
| 23 other folders | 24125 | OK |
| test classes directly in tests/ | 1217 | OK |
| tests/Performance | 1 | skipped by its own condition |
| tests/Support | 5 | OK |

The 89 and 20 failures have the same test names on unchanged `main` in this container. The ones I read concern control characters in imported HTML. The container has libxml 2.9.14, which is a likely cause, but I did not confirm it.

- phpstan on the whole repository: 43 errors, the same 43 on `main`, all in 4 files this branch does not touch (`HtmlImageTableTokens.php`, `HtmlParser.php`, `WideTags.php`, `Width.php`). It ran on PHP 8.3.6.
- phpcs on the whole repository: no errors. The complexity and internal type checks pass.

## Extra checks against carve-js 0.2.5 from npm

- **8056:** 9,000 generated documents with snippets in headings, references, notes, includes and tabs, some with `headingIds`, `smartTypography`, `roundtrip` or `sections` set. 0 differ from carve-js. On one set of 1,500 of them, `main` differs in 281. The PHP routes (`render`, `Engine::render`, `Engine::toHtml`, with diagnostics, with document transforms, a parsed tree, a decoded tree) agree with each other in all of them, each route run where it applies. The final code ran on 3,000 of the 9,000; the other 6,000 ran before the speed change to the key lookup.
- **8057:** trees with every width from 0.001 to 1 in steps of 0.001: 0 of 1,000 differ from carve-js (63 on `main`). 4,000 authored `widths` values, up to 17 decimals: 0 differ (329 on `main`).
- **7976:** 25 image descriptions with tags, comments, entities, code and references: the `markdown` output is the same as that of carve-js in all 25.

## Time on 128 KB inputs

Best of 5 in milliseconds, two runs each, `main` then this branch:

| Input | main | branch |
| --- | --- | --- |
| render, every heading with a snippet, two references each | 133.5 / 130.9 | 134.5 / 107.8 |
| render, one heading with a snippet, many references | 117.4 / 115.8 | 119.5 / 96.5 |
| render, no snippets | 111.0 / 111.1 | 108.0 / 111.0 |
| render, tables with widths | 182.3 / 183.9 | 184.8 / 189.2 |
| Markdown import, images with tags | 4005.8 / 4272.0 | 1034.4 / 1063.2 |
| Markdown import, images without tags | 592.4 / 602.5 | 615.1 / 613.8 |

The first row, measured again in 8 alternating processes per side: median 129.5 on `main`, 131.5 here. The machine is noisy: repeated runs of the same code differ by 20% and more. The table and plain import rows are 1 to 4% higher here, which this measurement cannot tell from noise.

## Repro

Run with `php repro.php` in a checkout with its dependencies installed:

```php
<?php
require 'vendor/autoload.php';

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;

$sources = ["{\$v}: 1.2\n\n[t][Version 1.2]\n\n= Version {{ \$v }}", "{\$w}: B\n\n[u][A]\n\n= A{{ \$w }}"];
foreach ($sources as $source) {
    echo strtok(Carve::render($source), "\n"), "\n";
    echo strtok(Carve::render($source), "\n"), "\n";
    echo strtok(Carve::renderWithDiagnostics($source)->html, "\n"), "\n";
}
foreach ([7, 14, 28, 29, 55, 56, 57, 58] as $width) {
    preg_match('/<col [^>]*>/', Carve::render("{widths=$width}\n| a |\n"), $match);
    echo $match[0], "\n";
}
echo Carve::importDocument("![<b>hi</b>](url)\n", null, new PhpImport(from: ImportFormat::Markdown))->source;
```

Output on `main`:

```
<p><a href="#Version-1-2">t</a></p>
<p>[t][Version 1.2]</p>
<p>[t][Version 1.2]</p>
<p><a href="#A">u</a></p>
<p><a href="#A">u</a></p>
<p><a href="#A">u</a></p>
<col style="width: 7.000000000000001%;">
<col style="width: 14.000000000000002%;">
<col style="width: 28.000000000000004%;">
<col style="width: 28.999999999999996%;">
<col style="width: 55.00000000000001%;">
<col style="width: 56.00000000000001%;">
<col style="width: 56.99999999999999%;">
<col style="width: 57.99999999999999%;">
![<b>hi</b>](url)
```

Output on this branch:

```
<p><a href="#Version-1-2">t</a></p>
<p><a href="#Version-1-2">t</a></p>
<p><a href="#Version-1-2">t</a></p>
<p>[u][A]</p>
<p>[u][A]</p>
<p>[u][A]</p>
<col style="width: 7%;">
<col style="width: 14%;">
<col style="width: 28%;">
<col style="width: 29%;">
<col style="width: 55%;">
<col style="width: 56%;">
<col style="width: 57%;">
<col style="width: 58%;">
![hi](url)
```

## Points of the task that did not match

- **8057, "every width":** carve-js itself writes a long decimal for 183 of the 1,000 tree widths, for example `0.7000000000000001%` for a tree width of 0.007. No shorter decimal divided by 100 gives that width. carve-php now writes the same. An authored `{widths=0.7}` gives `0.7%` in both.
- **7976:** the issue text says "Held until 0.2.4 is published"; ignored as told.
- **Clause C2-N-068**, named as an example in the task, is about include messages and decides nothing here.
- No existing test, fixture or expectation was changed.

## Still open, not changed here

- `carve lint` reports `unresolved-reference-link` for `[t][Version 1.2]` in the first source of 8056, although it now links on every route. carve-js 0.2.5 reports the same.
- With `roundtrip`, an include and an unresolved snippet, `renderWithDiagnostics()` lists its entries in another order than the engine path. This was so before: 5 of 3,000 documents, the same ones on `main`.
- An independent review of the change and a CI run are left for later, as the task says.

DONE
