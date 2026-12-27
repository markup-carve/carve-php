# Library options

The public methods and signatures are in the [API reference](api.md).

All entry points are static methods on `MarkupCarve\Carve\Carve`, or methods of a `CarveEngine` that keeps one set of options. Options are a readonly `MarkupCarve\Carve\Options` with one named argument per option of the specification, such as `smartTypography`, `rawHtml`, `extensions` and `urlPolicy`; enum options take the enums under `MarkupCarve\Carve\Option`. PHP-only switches have their own objects: `PhpRender` (`xhtml`, `stripAuthoredStyle`) for the render calls and `PhpImport` for import. A malformed option throws `CarveOptionError` when the object is built, and a call throws it for an option it does not read; every engine error implements `CarveException`.

Rendering, formatting and linting need `ext-ctype` and `ext-mbstring`, which the package requires, and no optional extension. Import needs `ext-dom`: PHP 8.4 and later use `Dom\HTMLDocument`, while earlier supported versions use `DOMDocument`. The optional importer libraries are listed in the [library guide](README.md#format-write-and-import).

The Markdown, plain-text and ANSI exports are `Export\MarkdownExporter`, `Export\PlainTextExporter` and
`Export\AnsiExporter`; each `export(Document $tree, ?Options $options)` returns an `Export\ExportResult` with the text and the losses.
Their `allowLosses` also takes the export's own loss codes as `Export\ExportLossCode` cases, such as
`ExportLossCode::ListStyleDropped`; the HTML render and the importers refuse those.

Render options of note: `xrefDisplay` (default false) selects the `number`, `title` or `full` form requested by a resolved cross-reference in HTML. The `page` form keeps the default text for paged bridges. `softBreak` (`newline`, `space` or `br`), `allowLosses` (the render-loss codes left out of the
record, as `Diagnostics\DiagnosticCode` cases: `allowLosses: [DiagnosticCode::DestinationDenied]`), `maxLosses` (the cap on kept losses, default 100; the result's `suppressedDiagnostics` counts the rest) and
`codeBlockRenderer`, a `CodeBlockRenderer` (or a closure of the same shape, `(CodeBlock $node, string $defaultHtml): ?string`)
that receives the readonly node and returns trusted HTML for a code block or `null` to keep the default, and `headingShift` (0 to 5, default 0), which moves every heading down by that many levels
for a page that writes its own title as `<h1>`. The shift runs before every document transform, so options that name
heading levels (`tableOfContents`, `headingPermalinks`, `headingNumbers`) name the shifted levels. A level above 6 is
written as `<div role="heading" aria-level="N">` and reported once as `heading-shift-above-6`; under `roundtrip` each
heading carries `data-carve-source-level`, which the HTML importer reads back. `MarkdownExporter` takes `headingShift`
too and writes a level above 6 as 6; the plain-text and ANSI exports refuse it. `MarkdownExporter` also takes
`roundtrip` (default false), which carries flattened colon-fence containers in `<!-- carve: ... -->` comments that GFM
import reads back for admonitions.

Writer options: `normalize` (ignore the layout record), `alignTables` (pad pipe tables). Import options: `PhpImport(from: ...)`
(`ImportFormat::Html`, `ImportFormat::Bbcode`, `Markdown`, `Gfm` or `Djot`), `rawHtml` (HTML only: keep raw HTML nodes), `adapter` (HTML only: the editor
that wrote the HTML, `generic` by default; `word` and `google-docs` read exported notes as footnotes, C2-M-102, and CSS page breaks as a `{.page-break}` thematic break, C2-M-122; every
adapter reads a Tiptap task item, the box in a leading `<label>`, `data-checked` and `data-type`, as a task),
`PhpImport(alignmentClasses: ['center' => 'text-center'])` (HTML only, C2-M-121: map effective `left`, `center` or `right` text alignment on paragraphs, divs and headings to a class. A mapped value consumes its `align` attribute or all `text-align` declarations, keeps other style declarations, and appends the class after authored classes. The empty default keeps ordinary import; table-cell alignment stays structural),
`strictLosses`, `allowLosses` and `maxLosses`, `maxNodes` and `maxDepth` (HTML only: the element and nesting budgets, past
which the import throws `ImportLimitError` naming the option and its `limit`, C2-M-114), and `labels` (an `Option\Labels`, the labels used to render generated accessible names: the 15 core labels are named
arguments, `new Labels(footnoteBacklink: 'Zurück')`, and extension labels go in `extensions` under a qualified
name, `new Labels(extensions: ['carve.details' => 'Mehr'])`; an unqualified extension key throws `CarveOptionError`). Markdown, GFM and Djot go through
the HTML importer: `league/commonmark` (CommonMark 0.31 and the GFM
extensions) and `php-collective/djot`, both optional (see the [library guide](README.md#format-write-and-import)), render HTML, which the HTML importer reads. Includes: an
`Includes` object in the `includes` option, built from an `Include\IncludeResolver` such as
`Include\FileResolver::forRoot($root)` (or a closure from `IncludeRequest` to `IncludeResponse`) and the lowered limits `depth`, `bytes`, `count` (includes per expansion, at most 1,000) and `maxDiagnostics` (include failures kept, at most 100).

Extensions are passed as `ExtensionDefinition` or `ExtensionProvider` objects in the `extensions` option.
`Extension\Tabs::bundle()` registers the standard tabs claims with their renderer; the default `TabsMode::Css` writes
radio controls, `Tabs::bundle(TabsMode::Aria)` accessible tab controls. A render mode or locale is an argument of the
extension's bundle; `renderers` keys standard and host renderers by the claim names of `Extension\ClaimName`.
