# Standard extensions

The standard extensions of the 0.2 catalog, ported from the carve-js reference. They follow `extensions.md` of the
specification; their factories and the extension host are frozen as of 0.2.1. The core never loads them: a host registers each one it wants.

Each factory returns an `Extension\Bundle`. Pass it in the `extensions` option of `parse`, `render`, `format`,
`write` and `decodeTree`; pass `$bundle->transforms()` to `Carve::renderWithDocumentTransforms()` when the bundle
has any. `Bundle::merge(...)` combines bundles, and two claims of one name fail with `CarveOptionError` (C2-X-014).
`$bundle->withoutRenderers()` keeps the claims and writes every fallback (C2-X-035).

An `Extension\Name` case in `extensions` stands for its bundle with the default options: `Name::Tabs` is
`Tabs::bundle()`. `Name::FencedRender` and `Name::DefaultAttributes` have required options, so pass the bundle of
their `create([...])` instead. `Name::HeadingPermalinks` and the other [navigation](#navigation) names run their document transform
with its default options. A string such as `'carve.tabs'` is refused with `CarveOptionError`; the catalog names are for
the command line and for `Option\Renderers`.
`Tabs::bundle()` registers `carve.tab` and `carve.tabs` with the tabs renderer; its `TabsMode` argument picks the
output:

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Options;

$source = ":::: tabs\n::: tab \"First\"\nHello.\n:::\n::::\n";
Carve::render($source, new Options(extensions: [Tabs::bundle(TabsMode::Aria)]));
```

`TabsMode::Css`, the default, writes radio controls; `TabsMode::Aria` writes a tablist with buttons and named panels.
Both modes keep authored `role`, `aria-label` and `aria-labelledby` on the wrapper before generated defaults.
`Tabs::bundle()->withoutRenderers()` registers the claims only, so each tab group writes its fallback.
`CodeGroup::bundle(TabsMode::Aria)` switches code groups the same way.

`SmartQuotes::bundle('de')` takes one of the 20 locales of its row, `en` by default, for the quote glyphs of smart
typography (C2-X-075). `Citations::bundle(CitationMode::AuthorDate)` picks the citation style (see
[citations](#glossary-index-and-citations)). A render mode or locale is always a bundle argument; `StandardRenderer` takes none.

`Option\Renderers` is keyed by claim name. `Extension\ClaimName` holds the name of every standard claim
(`ClaimName::TOC` is `carve.toc`), so `new Renderers([ClaimName::TOC => new StandardRenderer()])` gives a named
catalog extension its standard renderer and `new Renderers([ClaimName::TABS => $myRenderer])` replaces one.

On the command line, `--extensions` registers named standard extensions on `render`, `ast`, `lint` and `fmt`, and
`render` gives each its standard renderer; `--extension-options` sets the renderer options (C2-T-010):

```
vendor/bin/carve render --extensions '["carve.tabs"]' --extension-options '{"carve.tabs":{"mode":"aria"}}' doc.crv
```

Inside this checkout, run the command as `php bin/carve`.

The names are those of `data/extensions.json`: `carve.autolink`, `carve.cite`, `carve.codeCallouts`,
`carve.codeGroup`, `carve.colorSwatch`, `carve.details`, `carve.externalLinks`, `carve.fencedRender.abc`, `.chart`,
`.d2`, `.dot`, `.graphviz`, `.mermaid`, `.plantuml`, `.puml`, `.vega-lite` and `.wavedrom`, `carve.glossary`,
`carve.headingNumbers`, `carve.headingPermalinks`, `carve.headingReference`, `carve.imgFence.image`,
`carve.imgFence.img`, `carve.index`, `carve.indexTerm`, `carve.listTable`, `carve.mathBlock`, `carve.semanticSpan`,
`carve.smartQuotes`, `carve.spoiler`, `carve.spoilerBlock`, `carve.tab`, `carve.tableChart`, `carve.tabNormalize`,
`carve.tabs`, `carve.term`, `carve.toc`, `carve.tocPlacement` and `carve.wiki`. `carve.glossary` registers
`carve.term` with it, and `carve.index` registers `carve.indexTerm`. Any other name is a usage error, and so is an
options entry for an extension that `--extensions` does not list. Host extensions stay library-only.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Extension\MathBlock;
use MarkupCarve\Carve\Options;

$source = "```math\nx^2\n```\n";
$all = Bundle::merge(FencedRender::presets(), MathBlock::bundle(), CodeGroup::bundle(), CodeCallouts::bundle());
$html = Carve::renderWithDocumentTransforms($source, $all->transforms(), new Options(extensions: [$all]))->html;
```

## Configuration names

`Extension\Name` is a string-backed enum of the names a configuration file uses for these extensions, the names the
Laravel, Symfony, Tempest and CakePHP adapters accept. `create()` builds the bundle of one name from its options.
An option is snake_case and binds to the factory parameter of the same name in camelCase, so `css_class` is
`$cssClass`; an unknown option or one of the wrong type throws `CarveOptionError`, with `option` the name and `path`
the key (`/color_swatch/colour`).

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Options;

$source = "= Title\n\nSee [the site](https://example.com).\n";
$extensions = [
    Name::CodeCallouts->create(),
    Name::ExternalLinks->create(['internal_hosts' => ['example.com']]),
    Name::from('table_of_contents')->create(),
];
$html = Carve::render($source, new Options(extensions: $extensions));
```

`tabs` takes `mode` (`css` or `aria`), `plantuml` takes `css_class`, `img_fence` takes `language` (one fence name or a
list, as `ImgFence::bundle('svg', 'img')` does in code), and `wikilinks` takes `url_template` (with `{page}`), `css_class` and `new_window`. `index` is the same as
`index_terms`. `Name::values()` lists every name. An option a factory types as an enum takes the case value, as
`'list_type' => 'ol'` or `'shape' => 'round'`; any other value is refused.

## Fenced renderers

`FencedRender::bundle(language, cssClass, tag, contentMode, wrapInFigure, figureClass, label, build)` claims one or
more fence words. Each word is its own extension, `carve.fencedRender.<word>`, version `1`.

- `contentMode: FenceContent::Text` (default) writes the fence body escaped in a `<pre>`; `>` stays, so arrow syntax
  reaches the client library as written. `FenceContent::Json` writes it in `<script type="application/json">` inside a `<div>`.
- The css class (default: the first word) comes before the author's classes. `role="img"` and an `aria-label`
  (default: the css class; `label: ''` writes neither) are added unless the author wrote their own.
- `build` is a host function from diagram source to self-contained HTML. It registers the static channel
  (C2-X-052): in `mode: static` the output is a `<div>` holding the built HTML. Without `build`, static mode writes
  the fallback code block. The engine makes no network call.

Presets, each taking the other parameters of `bundle()` by name: `mermaid()`, `d2()`, `graphviz()` (`dot`, `graphviz`),
`wavedrom()`, `abc()`, `plantuml()` (`plantuml`, `puml`), `vegaLite()` and `chart()` (json mode).
`presets($builders)` registers all of them; `$builders` maps a preset's css class to its `build` function.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Options;

$source = "```mermaid\ngraph TD; A-->B\n```\n";
$bundle = FencedRender::mermaid(build: fn (string $source): string => '<svg></svg>');
Carve::render($source, new Options(extensions: [$bundle], mode: RenderMode::Static));
```

## Charts from tables

`TableChart::bundle(build, table, summary)` draws a chart from each pipe table that carries the attribute `chart=bar`,
`chart=line` or `chart=pie` (`carve.tableChart`). The first column gives the labels, and each further column is one
series named by its header cell. The output is the marker element of the `chart` fence with the Chart.js configuration
made from the cells, so the page loads Chart.js as it does for the fence.

```crv
{#sales chart=bar}
|= Quarter |= North |= South |
| Q1 | 120 | 98 |
| Q2 | 135 | 104 |
^ Sales by region
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\TableChart;
use MarkupCarve\Carve\Extension\TableDisplay;
use MarkupCarve\Carve\Options;

$source = "{chart=bar}\n|= Quarter |= North |\n| Q1 | 120 |\n";
Carve::render($source, new Options(extensions: [TableChart::bundle(table: TableDisplay::Details)]));
```

The chart and the table stand in a `<figure class="chart-figure">`, which takes the id, the language, the direction and
the caption of the table, so a link to the table still works. The caption is also the accessible name of the chart.

- `build` is a host function from the Chart.js JSON to self-contained HTML, for static mode. Without it static mode
  writes the plain table and reports `extension-fallback-rendered`.
- `table: TableDisplay::Visible` (default) writes the table below the chart. `TableDisplay::Details` puts it in a
  collapsed `<details>`, which static mode writes open.
- `summary` is the text of the `<summary>` of that `<details>`, `Data table` by default.

A data cell holds a plain number and nothing else: `1200`, `-3` or `4.5`. A pie chart takes one data column. The rows of
a table foot are not drawn. A table stays a table, with one `extension-fallback-rendered` diagnostic that names the
reason and the row and column of the cell, where it has a merged, empty or non-numeric data cell, rows of different lengths, a label or series name without
text, no data column or data row, not exactly one header row, or an unknown chart type. A panel of a figure group and
a table inside another chart table stay tables without a diagnostic. The tree, the written source and every export keep the plain table.

## Math block

`MathBlock::bundle(language: 'math', build: null)` renders the fence as `<div class="math display">\[…\]</div>`,
the delimiters KaTeX and MathJax read. The element has `role="math"`. `build(string $tex, bool $display)`
registers the static channel.

## Code group

`CodeGroup::bundle(mode, wrapperClass, panelClass, labelClass, radioClass, idPrefix, groupLabel, highlighter)` claims
a `::: code-group` div whose body is one or more code blocks; any other body stays a core div.

- `mode: TabsMode::Css` (default) writes radio inputs and labels, no script. `TabsMode::Aria` writes tab buttons
  bound to panels and needs a script to switch them. Static mode writes one `<section>` per panel with an `<h3>` label.
- Panel label: the bracket label, then the quoted title, then the language, then `Code N`. The first block marked
  `{selected}` is selected, the first block when none is.
- The group name is `groupLabel`, else the `codeGroup` label of the `labels` option.
- `highlighter(string $code, ?string $language)` replaces the core code block HTML of a panel.

## Code callouts

`CodeCallouts::bundle()` holds a document transform. A `<n>` that ends a code line becomes a callout bubble
(`carve.codeCallouts.code`), and a paragraph right after the code block whose every line starts with `<n> ` becomes
its list (`carve.codeCallouts.list`). Both channels write the same HTML. A code group keeps a panel whose code block
the transform replaced.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Options;

$bundle = CodeCallouts::bundle();
$result = Carve::renderWithDocumentTransforms(
    "```js\nlet a = 1 <1>\n```\n<1> One\n",
    $bundle->transforms(),
    new Options(extensions: [$bundle]),
);
```

## Details and spoiler

`Details::bundle()` claims `::: details "Title"` (`carve.details`, slots `summary` and `body`) and writes a native
`<details>` with the title as `<summary>` (the `carve.details` extension label, `Details`, without one). Static mode adds `open`
unless the author wrote it.

`Spoiler::bundle()` claims `:spoiler[text]` (`carve.spoiler`, a `<span class="spoiler">`) and `::: spoiler "Title"`
(`carve.spoilerBlock`, a `<details class="spoiler">`; an untitled one reads the `carve.spoilerBlock` extension label,
`Spoiler` by default). The inline node holds its content in `children`, which the
renderer writes, and a copy in its fallback. Static mode reveals both: the span gains `spoiler-revealed`,
and the block becomes a `<section class="spoiler spoiler-revealed">` headed by `<h3 class="spoiler-title">`.

Without a renderer, a titled div falls back to its title as a strong paragraph and then its body.

## List table

`ListTable::bundle()` claims a `::: list-table` div whose body is one list of rows, each row item holding one list of cells and
nothing else; another such div stays a core div. A cell of only `<` spans from the left, `^` from above. The div
attributes `header-rows`, `header-cols`, `footer-rows` (a decimal integer above 0; another value, or none, has no
effect), `aligns`, `valigns` and `widths` shape the table; a cell takes `header`, `header-row`, `align` and `valign`. The
quoted title is the caption, a bracket label a `<p class="div-label">` before the table.

## Color swatch

`ColorSwatch::bundle(position, shape, tint, reveal)` claims `:color[value]` for a hex, `rgb()`/`hsl()` or named
CSS color, and writes a chip beside the value (`position`: a `SwatchPosition`, `Before`, `After` or `None`; `shape`: a
`SwatchShape`, `Square`, `Round` or `Ring`). `{contrast}` writes the value on its own color instead. Any other value stays the core span.

## Semantic spans

`SemanticSpan::bundle()` adds the span keys `samp`, `var`, `cite`, `dfn` and `q` to the core `abbr`, `time` and `kbd`
(C2-H-075, C2-X-066), nesting from inside out with `q` outermost. A `dfn` value becomes `title`. Beside `q`, a
nonempty `cite` value becomes the quote's `cite` attribute. A bare or empty `cite` remains an inner `<cite>` element;
without `q`, `cite` keeps its element meaning. Lint reads the same keys for `semantic-attribute-outside-span` and
`semantic-attribute-value-ignored`.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Options;

Carve::render('[x]{samp} [w]{dfn=term}', new Options(extensions: [SemanticSpan::bundle()]));
// <p><samp>x</samp> <dfn title="term">w</dfn></p>
Carve::render('[hello]{q cite="https://example.org/a"}', new Options(extensions: [SemanticSpan::bundle()]));
// <p><q cite="https://example.org/a">hello</q></p>
```

## Wiki links

`Wikilinks::bundle(urlGenerator, cssClass, newWindow)` is the standard `:wiki` matcher (C2-X-057) with a link
renderer. `:wiki[Page#anchor|Display]` links the page through `urlGenerator` (default: a lowercase hyphen slug) and
appends the anchor. A URL the URL policy refuses renders as text. The generated `data-wikilink`, `target` and `rel`
replace authored pairs of those names.

## Smart quotes

`SmartQuotes::bundle(locale, openDoubleQuote, closeDoubleQuote, openSingleQuote, closeSingleQuote)` sets the quote
glyphs smart typography writes; the `smartTypography` option still turns it on. The locale is matched exactly, then
by its language, then falls back to English; `SmartQuotes::locales()` lists the table and
`SmartQuotes::isLocaleSupported()` checks one. Only quote nodes that carry the default glyph of their kind change.
An apostrophe is a closing single quote and takes its glyph (C2-I-105). The glyphs also reach generated text, such as
task names, cross-reference text and index back-link names, and the Markdown, plain-text and ANSI exports when the
bundle is in their `extensions` option. Straight glyphs for all four reproduce the 0.1 quotes-source mode:
`SmartQuotes::bundle('en', '"', '"', "'", "'")`.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Options;

Carve::render("\"Hi\" it's 'x'", new Options(extensions: [SmartQuotes::bundle('de')]));
// <p>„Hi“ it’s ‚x‘</p>
```

## Document transforms

`Transforms` holds three bundles with one document transform each and no definitions:

- `defaultAttributes(new DefaultAttributes(NodeType::Heading, new Attributes(classes: ['h'], keyValues: [['data-a', '1']])))`:
  default attributes per node type, under the authored ones (each class is added, the id sets a missing id, each
  key-value pair a missing key). It takes any number of `Extension\DefaultAttributes` entries. The configuration
  name `default_attributes` keeps the map form `{defaults: {heading: {class: h, data-a: '1'}}}`.
- `tabNormalize($width = 2)`: each tab in code blocks and code spans becomes `$width` spaces (0 to 16).
- `inlineFootnotesToParentheses()`: each inline footnote becomes its content in parentheses after a space.

## Glossary, index and citations

Each of these bundles holds an inline matcher, a document transform that resolves the uses against the whole view
(C2-X-053 to C2-X-055), and a renderer that writes the same core content in both channels. Pass the bundle in
`extensions` and its `transforms()` to `renderWithDocumentTransforms()`. Without the transform every construct keeps
its core reading. `Citations::bundle()` carries its transform on the `carve.cite` definition, so a plain `render()`
resolves citations too.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Options;

$source = "Use :term[HTTP].\n\n::: glossary\n:: HTTP\n: HyperText Transfer Protocol.\n:::\n";
$all = Bundle::merge(Glossary::bundle(), IndexTerms::bundle(), Citations::bundle());
$html = Carve::renderWithDocumentTransforms($source, $all->transforms(), new Options(extensions: [$all]))->html;
```

`Glossary::bundle()`: `:term[word]` (`carve.term`) links to the entry of the same text in a `::: glossary`
description list (`carve.glossary`), matched exactly after whitespace collapse and NFC. Each entry gets a
`gloss-<slug>` id that avoids authored ids; the lists get the class `glossary`. An undefined term is a
`<span class="term">`.

`IndexTerms::bundle(backrefLabel)`: `:index[term]` (`carve.indexTerm`) is an invisible marker with an
`idx-<slug>-<n>` id; a `::: index` directive (`carve.index`) lists every term in code point order, with one back-link
per use named `Back to <term>` (or `backrefLabel`). Markers in notes are not counted, and the output of repeated
index directives is capped as in 0.1. `backrefLabel` defaults to `Back to`, independently of render `labels`.

`Citations::bundle(mode, bibliography)`: `:cite[key; key]` (`carve.cite`, the one implementation of C2-X-058; its
fallback is the key text) resolves against the description list of a `::: references` or `::: bibliography`
directive (`carve.references`), then the decoded CSL-JSON array `bibliography`. `mode` is `CitationMode::Numbered` (`[1]`, an
ordered list) or `CitationMode::AuthorDate` (`(Doe 2020)`, a list sorted by author, which reads `author` and `year` from a span
around the key: `:: [doe]{author="Doe" year="2020"}`). The citation attributes `locator`, `prefix`, `suffix` and
`mode` (`suppress-author`, `author-in-text`) shape the text. With a `bibliography`, each use gets an id and each
entry back-links to its uses. A key without an entry keeps its text; without a directive the list goes at the end.

## Navigation

`Navigation` holds eight factories. Each returns a `Bundle` of one definition with a `documentTransform`, which
`render()`, `renderWithDiagnostics()` and `renderWithDocumentTransforms()` run in registration order on a copy of the
resolved view (C2-X-053). Pass the bundles straight in `extensions`; no transform list is needed.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Options;

$source = "= Heading\n";
Carve::render($source, new Options(
    extensions: [
        Navigation::headingNumbers(),
        Navigation::headingPermalinks(),
        Navigation::tableOfContents(),
    ],
    renderers: new Renderers(['carve.toc' => new StandardRenderer()]),
));
```

`tableOfContents()` and `tocPlacement()` carry no renderer: register it through `renderers`
(`'carve.toc' => new StandardRenderer()`, `'carve.tocPlacement' => new StandardRenderer()`), in both modes. Without that entry the table is
written as its fallback `<div class="toc">` and the render reports `extension-fallback-rendered` (C2-X-052).

- `tableOfContents(minLevel, maxLevel, listType, cssClass, position, collapsible, summary, open)`: a `carve.toc`
  node of nested links to the top-level headings (`listType`: `TocListType::Ul` or `Ol`), at the top or the bottom
  (`position`: `TocPosition::Top` or `Bottom`), written in a `<nav>` named by the
  `tocNav` label, or in a `<details>` when `collapsible`. A table placed at the bottom lands inside the last section,
  since a 0.2 section holds every block after its heading.
- `tocPlacement()`: claims each `::: toc` directive (`carve.tocPlacement`), with the headings window from
  `{depth=N}` or `{from=X to=Y}`; a quoted title names the nav. Like `tableOfContents()`, it lists only the
  top-level headings, the ones a section wraps.
- `headingPermalinks(symbol, cssClass, ariaLabel, levels, prepend, showOnHover, copyToClipboard)`: an anchor to its
  own id in each heading.
- `headingNumbers(minLevel, label, crossref)`: section numbers in `<span class="section-number">`, and cross-references
  `</#id>` written as `Section 1.2 - Title` (`crossref`: `CrossReference::Number`, `NumberTitle` or `Title`). A number follows
  nesting depth, not the level, so a skipped level repeats no number (`= A`, `=== C`, `== B` is 1, 1.1, 1.2). Only
  the top-level headings, the ones a section wraps, are numbered: headings in a quote, note, footnote or list item,
  with the class `unnumbered`, or above `minLevel` take no number.
- `headingReference(cssClass)`: a class on each reference link a heading resolves (`[Heading][]`). The 0.1
  `[[Heading]]` spelling is gone (C2-X-013).
- `externalLinks(target, rel, nofollow, internalHosts)`: `target` and `rel` on links and autolinks to `http` and
  `https` URLs. Links to a host in `internalHosts` (compared without case) stay as written.
- `linkPolicy(allowedSchemes, deniedSchemes, allowedDomains, deniedDomains, allowExternal, allowInternal, rel,
  baseHost)`: a link, autolink or image the policy refuses is written as its text; links that stay get the `rel`
  values. Hosts are read as a browser reads them (IPv4 number forms, IDNA), and a bare relative path is internal.
  It narrows the core URL policy, never widens it.
- `autolink(allowedSchemes)`: bare URLs and email addresses in text become links; trailing punctuation stays outside.

A transform that edits heading text keeps the heading's id and turns the references the heading resolved into
direct links, since ids and references are resolved again over the edited view (C2-X-055).

## SVG sanitizer

`SvgSanitizer::sanitize($svg, $options)` cleans an SVG string for a host that embeds SVG itself, the same as
carve-js `sanitizeSvg`. It returns an `SvgSanitizeResult` with `svg` and `ok`; when `ok` is false the input was not one
well-formed `<svg>` root, `svg` is empty, and the host shows the source as text. A kept output holds only
characters XML allows: raw control characters are dropped and a numeric reference to one is escaped.

The output keeps only presentational elements and attributes: no `<script>`, `<foreignObject>`, `<style>`, event
handlers, external references or active CSS. `SvgSanitizeOptions` widens that:
`allowLinks` keeps `<a>` with external `href`, `allowExternalImages` keeps `<image>`, `allowAnimation` keeps
`<animate>`, `<animateTransform>`, `<animateMotion>`, `<set>` and `<mpath>`, and `allowStyle` keeps a `style` attribute that cannot fetch or execute.
`urlPolicy` takes a `Option\UrlPolicy`, the type of the render option of the same name.

```php
use MarkupCarve\Carve\Extension\SvgSanitizer;

$result = SvgSanitizer::sanitize('<svg><script>alert(1)</script><circle r="5"/></svg>');
// $result->ok === true, $result->svg === '<svg xmlns="http://www.w3.org/2000/svg"><circle r="5"/></svg>'
```

The img fence (`carve.imgFence.img`) does not need it: it sanitizes its own SVG.
