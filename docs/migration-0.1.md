# Moving a PHP host from Carve 0.1 to 0.2

This maps every 0.1 call that the PHP integrations use today (Laravel, Symfony, CakePHP, Tempest, Shopware, wp-carve,
carve-php-media-embed, carve-php-chat, tempest-highlight-carve) to its 0.2 call. Source documents move with the
`upgrade` tool of the reference engine (`UPGRADING.md` of the specification); this page is about PHP code.

0.2 replaces 0.1 in the same package and namespace: `MarkupCarve\Carve` now holds the 0.2 engine, and every 0.1 class
listed below is gone. The command line stays `vendor/bin/carve`, with the 0.2 commands. A host moves all its call sites
together with the version bump.

The main change of shape: 0.1 built a configured `CarveConverter` object and called methods on it; 0.2 has static
calls on `MarkupCarve\Carve\Carve` that each take one validated `Options` object, or a `CarveEngine` that keeps one.
Keep the options where you kept the converter. The calls below use the typed API: `Options` takes the spec options
as named arguments (`new Options(profile: RenderProfile::Article)`), and the PHP-only switches go through `PhpRender`
and `PhpImport` (the [typed API guide](migration.md) lists every call). `Options`, `PhpRender` and `PhpImport` are in
`MarkupCarve\Carve` and `MarkupCarve\Carve\Option`.

## Converter and rendering

| 0.1 | 0.2 |
|---|---|
| `new CarveConverter(...)`, `CarveConverter::create(...)` | none; pass the settings as `$options` to each call |
| `$converter->convert($source)` | `Carve::render($source, $options)` |
| `$converter->convertWithReport($source, $strict, $max)` | `Carve::renderWithDiagnostics($source, new Options(strictLosses: $strict, maxLosses: $max))`; `suppressedDiagnostics` counts the entries past the cap |
| `$converter->convertWithReport(...)->toArray()` | `Carve::renderWithDiagnostics(...)->jsonSerialize()`; the array has `html`, `diagnostics`, and `suppressedDiagnostics` |
| `$converter->parse($source)` | `Carve::parse($source, $options)` |
| `$converter->render($document)` | `Carve::render($tree, $options)` |
| `$converter->renderWithReport($document, ...)` | `Carve::renderWithDiagnostics($tree, $options)` |
| `$converter->parseWithSourceLayout($source)` | `Carve::parseWithLayout($source)` |
| `$converter->convertFile($path)`, `parseFile($path)` | gone: read the file, pass `includes` with `FileResolver::forRoot(dirname($path))` |
| `$converter->setProfile($profile)`, `getProfile()` | option `profile`: `full`, `article`, `comment`, `minimal` |
| `new CarveConverter(xhtml: true)` | `Carve::render($source, $options, new PhpRender(xhtml: true))`; the CLI keeps `-x` and `--xhtml` |
| `$converter->setSafeMode(...)`, `SafeMode` | option `profile` plus `urlPolicy`; strict style filtering is `new PhpRender(stripAuthoredStyle: true)`; raw HTML is off unless `rawHtml` |
| `$converter->setRenderMode($mode)`, `getRenderMode()` | option `mode`: `interactive` or `static` |
| `SmartTypographyMode` | option `smartTypography` (on by default); locale quotes through `Extension\SmartQuotes` |
| `$converter->getWarnings()`, `hasWarnings()`, `clearWarnings()` | `parseWithDiagnostics()->diagnostics`, `renderWithDiagnostics()->diagnostics`; reference findings such as an undefined `[text][missing]` come only from `Carve::lint()` (`unresolved-reference-link`, C2-W-107, C2-W-113, C2-T-025) |
| `getProfileViolations()`, `hasProfileViolations()` | `renderWithDiagnostics()`, the entries of channel `render-loss` |
| `$converter->setRenderers([...])` | gone: a renderer belongs to its `ExtensionDefinition`; option `renderers` (`Option\Renderers`) replaces the renderer of a registered extension by its claim name |
| `$converter->on($event, $listener)`, `RenderEvent` | gone: no render events; use an extension renderer or walk the tree |
| `$converter->off($event, $listener)` | No event registry in 0.2; remove the extension renderer or transform from the host configuration |
| `$converter->addOutputTransformer($fn)` | gone: post-process the HTML string |
| `$converter->transform($document, ...$transformers)` | gone: a `documentTransform` on an `ExtensionDefinition`, or `Extension\DocumentTransform`s passed to `Carve::renderWithDocumentTransforms()` |
| `$converter->tryRenderHtmlStreaming($source, $sink)` | gone: 0.2 has no streaming renderer; call `Carve::render($source, $options)` and pass the HTML on (markup-carve/carve#7842) |
| `getRenderer()`, `getHtmlRenderer()`, `getParser()`, `getHeadingIdTracker()` | gone: internal in 0.2 |
| `$converter->createEditorSession($source)` | `Carve::createEditorSession($source, $options)`; edit ranges remain UTF-8 byte offsets |
| `$converter->supportsIncrementalParagraphReuse()` | gone: drop the check |
| `parseWithNodeIdentity()`, `parseWithProvenance()` | gone |
| `Renderer\HtmlRenderer` | `Carve::render()`; the HTML renderer is internal in 0.2 |
| `Renderer\CarveRenderer` | `Carve::format()` for source, `Carve::write()` for a tree |
| `Filter\ProfileFilter` | option `profile` |
| `Transform\TransformerInterface`, `RenderAwareTransformerInterface` | `Extension\DocumentTransform` |

For a resolved tree before document transforms or HTML rendering, call `Carve::renderView($source, $options)`.
Admitted snippet copy roots carry `origin` in this transient view. Use `carve ast --view render` to inspect it as JSON;
`Carve::encodeTree()` and `encodeEnvelope()` reject view-only origins.

For a readable comparison of two document trees, call `Carve::renderDiff($before, $after, $options)`. It returns an HTML
fragment with inserted and deleted content marked by `<ins class="carve-diff">` and `<del class="carve-diff">`.

## Carve output

| 0.1 | 0.2 |
|---|---|
| `CarveConverter::toCarve($source, $alignTables)` | `Carve::format($source, new Options(alignTables: $alignTables))` |
| `CarveConverter::carve()` with `->convert($source)` | `Carve::format($source)`, or `Carve::write($tree)` for a tree |
| `toCarvePatch()` | `Carve::formatSourcePatch($source, $options)`: the exact `format()` output as a version 2 source patch |
| `stampCarve()` | gone |

## Other output formats

| 0.1 | 0.2 |
|---|---|
| `CarveConverter::markdown()`, `MarkdownRenderer` | `(new Export\MarkdownExporter())->export($tree)`, or `Carve::writeTo('markdown', $tree)` |
| `CarveConverter::plainText()`, `PlainTextRenderer` | `(new Export\PlainTextExporter())->export($tree)`, or `Carve::writeTo('plain', $tree)` |
| `CarveConverter::ansi()`, `AnsiRenderer` | `(new Export\AnsiExporter())->export($tree)`, or `Carve::writeTo('ansi', $tree)`; `setUseColors(false)` becomes `new Export\AnsiExporter(useColors: false)` |
| the export cap `maxRenderLosses` | `new Options(maxLosses: $max)` on the three exports: the first losses stay in `diagnostics`, `suppressedDiagnostics` counts the rest, the output does not change, and `strictLosses` counts every loss |
| `RendererInterface`, `RenderTarget`, `RenderTargetInterface` | `Output\OutputWriter`, registered on `Carve::writers()` |
| `TableLayout::expand()` | `Carve::tableGrid($table)` |
| `StringUtil::findSafeCodeFence()` | `Carve::safeCodeFence($content)` |
| `SoftBreakMode` | option `softBreak` (`newline`, `space` or `br`) |

`MarkdownExporter` keeps the opt-in `roundtrip` option (CLI `render --to markdown --roundtrip`). It carries flattened
colon-fence containers in HTML comments containing their canonical Carve opener and closer. GFM import restores
admonition carriers. Other container carriers remain comments when imported by the current 0.2 GFM importer. Inside an
admonition, the exporter leaves out unsupported inner carriers and reports their loss so that GFM import can still
restore the admonition. The target `text` is named `plain`. `docs/README.md` lists the losses the exports report.

## ProseMirror bridge

The bridge keeps its class names and moves to the schema of the 0.2 Tiptap kit in carve-grammars
(`tiptap/tree.js`). Details in [prosemirror.md](prosemirror.md).

| 0.1 | 0.2 |
|---|---|
| `(new ProseMirrorRenderer())->renderJson($document, $flags)` | `(new ProseMirrorRenderer())->renderJson(Carve::parse($source), $flags)`, or `renderSource($source)` for the array; JSON flags such as `JSON_PRETTY_PRINT` remain supported |
| `(new ProseMirrorToCarve())->convert($array)`, `convertJson($json)` (a `Document`) | `convert($arrayOrJson)` for Carve source, `toTree($arrayOrJson)` for the tree |
| lossy ProseMirror save with no diagnostic result | `convertWithDiagnostics($arrayOrJson)` for nearest source and writer diagnostics |
| `droppedTypes()`, `degradedTypes()` | gone: nothing is dropped; a node the editor cannot hold travels as a `carveBlock` or `carveInline` atom |
| `droppedAttributes()`, `degradedAttributes()` | every tree field travels in the `carve` attribute; `ignoredAttributes()` lists the editor attributes the save did not read, such as `textAlign` or a link `target` |
| `destination-denied` in `droppedTypes()` | `blanked()`: the denied link and image destinations, `null` in the editor attribute and kept in `carve` |
| `ProseMirrorRenderer::register()`, `ProseMirrorToCarve::register()` | the `mapping` constructor option of both classes, one table for both directions ([prosemirror.md](prosemirror.md#application-nodes)); an unknown ProseMirror name is an error |
| `SchemaMap::carveTypeFor()` | `ProseMirrorToCarve::carveTypeFor()`, and `proseMirrorNames()` for the whole map |
| `withSourcePositions()`, `carvePos` | gone: positions never reach the editor document |
| `resources/prosemirror-schema-map.json`, `resources/prosemirror-wire-fixtures.json`, `scripts/check-schema-map.php` | the kit itself is the schema; `tests/fixtures/prosemirror/kit-wire.json` pins its output |
| 0.1 attributes (`id`, `class`, `carveKeyValues`, `carveTight`, `carveMarker`, ...) and nodes (`carveLinkRefDef`, `carveSymbol`, `carveFigure`, ...) | not read: load a stored 0.1 editor document with carve-php 0.1, write its Carve source, and load that source. The 0.1 inline nodes `carveMention`, `carveTag`, `carveLiteral` and `carveCommentInline`, and text directly in a table cell, are read ([prosemirror.md](prosemirror.md#content-from-a-stock-tiptap-editor)) |

## Includes

| 0.1 | 0.2 |
|---|---|
| `new IncludeExpander($resolver, ...)`, `->transform($document)` | option `includes` on `parse`, `render`, `lint` |
| `IncludeResolverInterface::resolve($path, IncludeContext $context)` | `Include\IncludeResolver::resolve(IncludeRequest $request): IncludeResponse`: `path`, `from`, `options`, `section`, `budget` |
| `ResolvedInclude` | `Include\IncludeResponse`: `text` and `id`, or a `failure` from `Include\IncludeFailure` (`NotFound` and the other causes) |
| `new FilesystemIncludeResolver($root)` | `Include\FileResolver::forRoot($root)` (absolute root) |
| `$expander->getDependencies()` | `Carve::includeDependencies($tree)` |
| `$expander->getWarnings()` | the `include-*` entries of `parseWithDiagnostics()` |
| `$expander->getSuppressedWarnings()` | `suppressedDiagnostics` on the result of `Carve::parseWithDiagnostics()`: the include failures past the cap of 100 (C2-T-024); on `renderWithDiagnostics()` it also counts capped render losses |
| `$converter->toHtmlWithIncludes(...)`, `renderIncluded(...)` (host helpers) | `Carve::render($source, new Options(includes: new Includes($resolver)))` |
| `IncludeExpander::includeSitesForPosition()` | gone: a node from an included file carries `pos.file` |
| `IncludeExpander::selectIncludeRegion($source, $name, $mode)` | `Carve::includeRegion($text, $name, $mode === 'code')`, an `Include\IncludeRegion` (`ok`, `text`, `start`, `end`, `reason`) instead of null |

## Lint

| 0.1 | 0.2 |
|---|---|
| `(new DocumentLinter())->lint($source, $options)` | `Carve::lint($source, new Options(rules: ['rule-name' => RuleState::On], platforms: [Platform::Github]))` |
| `(new IncludeLinter())->lint($source, $options, $resolver, $path)` | `Carve::lint($source, new Options(includes: new Includes($resolver, file: $path)))` |
| `ReferenceLinter` | rules of `Carve::lint()` |
| `ReferenceLinter::rewriteCaseOnlyReferences()` | No direct rewrite API; use `Carve::lint()` for reference findings and apply a host source edit after reviewing the target |
| `MarkdownHabitLinter::knownPlatforms()` | Use the published platform ids in the lint options data; pass the selected ids as `platforms` to `Carve::lint()` |
| `LintWarning`, `SourceOffsets` | `Diagnostics\Diagnostic` with byte offsets and a tree path |

To find text that 0.1 or Djot read differently (a bare `_x_` pair, a 0.1 cell alignment prefix, a `---` break, a code span padded with a space on each side, whose spaces 0.2 keeps), lint with `new Options(upgrade: true)` (`carve lint --upgrade`). These notices also
run for a document whose line-1 frontmatter declares `carve: 0.1` and stay off for a 0.2 document. `carve fix` keeps the same
gate: it rewrites them only under `--upgrade`, in such a document, or when `--rules` turns them on. A padded code span
(`code-span-padding-kept`) has no fix: often no 0.2 spelling keeps its 0.1 value, so check its spaces by hand.

## Import

Pass the 0.1 HTML importer's `maxNodes` budget as `Carve::importDocument($html, new Options(maxNodes: $limit))`. An exceeded budget throws `Import\ImportLimitError` with
`$option === ImportLimitOption::MaxNodes` and the budget in `$limit`. The 0.1 `maxDepth` budget is `new Options(maxDepth: $limit)` on the same call (HTML only): an element
nested deeper than the limit, the body's top level being 1, throws `ImportLimitError` with `$option === ImportLimitOption::MaxDepth` before
conversion. HTML `colspan` above 1,000 is clamped to 1,000 before table allocation, as in 0.1.

| 0.1 | 0.2 |
|---|---|
| `(new HtmlToCarve())->convert($html)` | `Carve::importDocument($html)->source` |
| `convertWithReport($html)`, `convertWithFidelityReport($html)` | `Carve::importDocument($html)->diagnostics` |
| `convertToAst($html)` | `Carve::importDocument($html)->tree` |
| `(new MarkdownToCarve())->convert($md)` | `Carve::importDocument($md, null, new PhpImport(from: ImportFormat::Markdown, abbreviations: true))->source` preserves the 0.1 abbreviation default; fresh 0.2 Markdown imports default to false (`ImportFormat::Gfm` defaults to true) |
| `MarkdownToCarve` options `fencedDivs`, `attributes`, `inlineFootnotes`, `abbreviations` | Pass the same booleans to `new PhpImport(...)`, the third argument of `Carve::importDocument()`, with `from` set to `ImportFormat::Markdown` or `ImportFormat::Gfm`. The first three default to false; `abbreviations` defaults to false for Markdown and true for GFM. |
| `MarkdownToCarve::preserveHeadingIds()` or `DjotToCarve::preserveHeadingIds()` with `MapIds` | `Carve::importDocument($source, null, new PhpImport(from: ImportFormat::Gfm, preserveHeadingIds: $ids))` (also `Markdown` or `Djot`): one id per heading in document order; each id the renderer would not generate becomes the heading's authored id, and a list of another length throws `ImportInputError` |
| `carve migrate --from markdown --directory SRC --output DST` | `carve import --from gfm --directory SRC --output DST`; writes converted `.crv` files, copies assets, checks links, and writes `migration-report.json` |
| `DjotToCarve::convert($djot)` | `Carve::importDocument($djot, null, new PhpImport(from: ImportFormat::Djot))->source` |
| `HtmlToCarve` option `maxDiagnostics` (default 1000) | `new Options(maxLosses: $max)` (default 100) on `Carve::importDocument()`; inspect `suppressedDiagnostics` for losses past the cap. The old name is refused. |
| `HtmlToCarve` option `alignmentClasses` | `Carve::importDocument($html, new Options(), new PhpImport(alignmentClasses: ['center' => 'text-center']))`; effective `text-align` on paragraphs, divs and headings, or `align` where no `text-align` appears, appends the chosen class. Other styles remain and table cells keep structural alignment. Invalid keys or class names throw `CarveOptionError`. |
| `HtmlToCarve::convertToAstWithReport($html)` | `Carve::importDocument($html)`: read `tree` and `diagnostics` from the same `ImportResult` |
| `HtmlToCarve::convertFile($path)` | `Carve::importDocument(file_get_contents($path))->source`; read the file in the host |
| `MarkdownToCarve::convertFile($path)`, `convertFileAndSave($path, $target)` | Read with `file_get_contents()`, import with `new PhpImport(from: ImportFormat::Markdown, abbreviations: true)`, and write `->source` with `file_put_contents()` in the host |
| `MarkdownToCarve::hadDamagedCarrierMarkers()`, `authoredDestinations()`, `fragmentFixup()` | No direct 0.2 method; inspect `ImportResult->diagnostics` and the imported `tree`, then apply any host-specific fixup to the source |
| `BbcodeToCarve::convert($bbcode)` | `Carve::importDocument($bbcode, null, new PhpImport(from: ImportFormat::Bbcode))->source`; the tree and the findings are on the same `ImportResult`. An unclosed tag stays literal text, and a dropped style or quote field is reported with its byte range in the input. |
| `MigrationResult`, `MigrationDiagnostic` | `ImportResult` and its diagnostics |

Markdown and GFM import keep dollar math literal by default, as the 0.1 converter did. To import `$x$` and `$$`
blocks as math, pass `new PhpImport(from: ImportFormat::Gfm, math: true)` (or `ImportFormat::Markdown`). Currency such as `$5-$10` stays text.

Djot import reports each attribute block of a footnote definition, which Carve cannot hold, as `import-attribute-dropped`
with the byte range of the attribute line in the Djot source, where 0.1 reported `djot-footnote-definition-attributes-dropped`.

A Djot block attribute group applies only to the next block in its own container (carve#7402). djot.js 0.3.2 carries
a group left at the end of a div, quote, list item, definition or footnote to the next block outside; the importer
drops it instead and reports `import-attribute-dropped` with `foreignType` `block_attributes`, ranged from the `{` to
the end of its line. A group a blank line or the end of the input leaves without a block is reported the same way.

Spaces and tabs after the destination of a Djot link definition are dropped (carve#7495). djot.js 0.3.2 reads such a
line as text. `[r]: /u ` and an indented `/v` on the next line define `/u/v`.

## Tree

| 0.1 | 0.2 |
|---|---|
| `Node\Document`, `Node\Block\*`, `Node\Inline\*`, `NodeType` | one readonly class per node kind under `Ast\Node`: `$node->type()` is the `Ast\NodeType`, other fields are named properties |
| exporting the AST | `Carve::encodeTree()`, `Carve::encodeEnvelope()`, `Carve::decodeTree()`, `Carve::validateTree()` |
| `Ast\AstCodec` | the same calls: `Carve::encodeTree()`, `Carve::encodeEnvelope()`, `Carve::decodeTree()` |
| `AstCodec::register()`, `decodeImporterTree()`, `schema()` | No codec registry in 0.2; use declared extension nodes and `Carve::decodeTree()` against the published schema |
| `AstCodec::canonicalizeBlockImages()`, `isApplicationType()` | No direct method; use the 0.2 schema's image nodes and inspect `$node->type()` |
| `AstCodec::encodeJson($tree, $flags)` | `Carve::encodeTree($tree)` emits canonical JSON; decode it and call `json_encode()` with flags if alternate JSON formatting is needed |
| `Ast\AnnotationRanges::create()/read()` | Keep annotation ranges in a host sidecar and pass them as the `annotations` argument to `Carve::decodeTree()` or `validateTree()`; `encodeTree()` encodes the document only |
| `Ast\Provenance::create()/read()` | No multi-source provenance counterpart in 0.2 (C2-A-196); retain the 0.1 record in host storage if needed |
| `Ast\AstPatch` | `Carve::diffTree($a, $b)` and `Carve::applyPatch($tree, $patch)`; a bad patch throws `Json\CarvePatchError` |
| `AstMerge::merge()` | `Carve::mergeTree($base, $ours, $theirs)`: a `Merge\MergeResult` with a merged tree without positions, or typed `MergeConflict`s and no tree (C2-T-063, C2-T-064) |
| `SourcePatch` | `Carve::createSourcePatch(SourceSnapshot, $target)`, `Carve::applySourcePatch()`, `Carve::formatSourcePatch()`: version 2 patches with SHA-256 fingerprints and UTF-8 byte edits (C2-T-066 to C2-T-069); version 1 patches must be rebuilt |
| `AstPatch::createReversible()/applyReversible()`, `formatChanges()` | `Carve::createReversibleTreePatch($before, $after)`, `Carve::applyReversibleTreePatch($tree, $patch, $direction)` and `Carve::summarizeTreeChanges($before, $after)`: version 2 patches store both operation lists and SHA-256 endpoint fingerprints (C2-T-070 to C2-T-073); version 1 patches cannot be replayed |
| `Stamp::read()/needsReview()` | No stamp API in 0.2; store source fingerprint and review state in the host |
| `Exception\AstDecodeException`, `Exception\AstEnvelope*Exception` | `Json\CarveTreeError` from `Carve::decodeTree()`, with a `reason` code and a JSON pointer `path` |

## Extensions

The 0.2 extension host is frozen as of 0.2.1 (see the [guide](README.md#extensions)).

| 0.1 | 0.2 |
|---|---|
| `ExtensionInterface::register(CarveConverter $converter)`, `addExtension()`, `addExtensions()` | an `Extension\ExtensionProvider` (or `ExtensionDefinition`s) in option `extensions` |
| `getExtensions()` | gone: the host keeps its list |
| `FencedRenderExtension`, `MermaidExtension` and the other diagram presets | `Extension\FencedRender::bundle()` and its presets (`mermaid()`, `presets()`), see [extensions.md](extensions.md) |
| `MathBlockExtension`, `CodeGroupExtension`, `CodeCalloutsExtension` | `Extension\MathBlock::bundle()`, `Extension\CodeGroup::bundle()`, `Extension\CodeCallouts::bundle()` |
| `DetailsExtension`, `SpoilerExtension`, `ListTableExtension`, `ColorSwatchExtension`, `SemanticSpanExtension` | `Extension\Details::bundle()`, `Extension\Spoiler::bundle()`, `Extension\ListTable::bundle()`, `Extension\ColorSwatch::bundle()`, `Extension\SemanticSpan::bundle()` |
| `WikilinksExtension` | `Extension\Wikilinks::bundle()` (the standard `:wiki` matcher with a link renderer) |
| `SmartQuotesExtension(locale: 'de')` | `Extension\SmartQuotes::bundle('de')` |
| `TableOfContentsExtension`, `HeadingPermalinksExtension`, `HeadingNumbersExtension`, `HeadingReferenceExtension`, `ExternalLinksExtension`, `LinkPolicy`, `AutolinkExtension` | `Extension\Navigation::tableOfContents()`, `::tocPlacement()`, `::headingPermalinks()`, `::headingNumbers()`, `::headingReference()`, `::externalLinks()`, `::linkPolicy()`, `::autolink()` |
| `HeadingLevelShiftExtension` | the render option `headingShift` (0 to 5) and `--heading-shift`; a level above 6 is no longer merged into 6 (C2-H-208) |
| `GlossaryExtension`, `IndexExtension`, `CitationsExtension(mode:, bibliography:)` | `Extension\Glossary::bundle()`, `Extension\IndexTerms::bundle()`, `Extension\Citations::bundle(mode:, bibliography:)` with their transforms |
| `DefaultAttributesExtension`, `TabNormalizeExtension` | `Extension\Transforms::defaultAttributes()`, `::tabNormalize()` |
| `InlineFootnotesExtension` (`[note]{.fn}`) | core syntax: write `^[note]` (C2-I-089); it shares the numbering of labeled footnotes |
| `InlineFootnotesToParenthesesTransform` | `Extension\Transforms::inlineFootnotesToParentheses()` |
| `InlineExtension` nodes | inline extensions; a registered renderer writes them, else their fallback |
| `TabsExtension` | `Extension\Tabs::bundle(TabsMode::Css)` |
| `SvgSanitizer::sanitize($svg, $options)` | the same call: `Extension\SvgSanitizer::sanitize()` with `SvgSanitizeOptions` (adds `urlPolicy`); the img fence sanitizes on its own |
| `PlusBulletExtension` | dropped: in 0.2 a line that starts with `+` is text unless it is a table continuation row (C2-B-059, C2-B-175). Write `-` or `*`; `carve lint --upgrade` reports each `+` bullet (`djot-plus-bullet`) and `carve fix --upgrade` rewrites it where `-` opens a list; a `+` line directly after paragraph text stays as it is |
| `AdmonitionExtension(icons: ...)` | dropped: the core admonition renders `<aside class="admonition note">` (C2-H-154), so a stylesheet adds the icon, for example with `.admonition.note::before` |
| `FrontmatterExtension`, `MentionsExtension`, `AdmonitionExtension`, and the other 0.1 extensions | not ported; several are core syntax in 0.2 (admonitions, mentions, citations, autolinks), the rest wait for the extension catalog |
| `LowercaseHeadingIdsExtension`, `AsciiHeadingIdsExtension` | option `headingIds` for the id forms |

## Errors

| 0.1 | 0.2 |
|---|---|
| `ParseException`, `ParseWarning` | parse problems are diagnostics; bad options throw `CarveOptionError`. `Diagnostic::jsonSerialize()` has `code`, `severity`, `channel`, `message` and an optional byte range and path; the 0.1 `category`, `suggestion`, line and column have no counterpart (C2-A-173, C2-A-174) |
| `RenderLossException` | `CarveRenderError` under `strictLosses` |
| `ProfileViolationException`, `ProfileViolation` | `render-loss` diagnostics, or `CarveInputError` for a source over the profile limit |
| `Profile::minimal()->setMaxLength($n)` and its `LengthException` | gone: `max_length` is fixed in the profile data (C2-H-163), so check the length in the host before calling |
| catching every engine error | `catch (\MarkupCarve\Carve\CarveException $e)` |

## Command line

The program is still `vendor/bin/carve`. The 0.1 flags were global and selected the output with a switch; 0.2 has
commands, and each command takes its own flags. Run `carve --help` for the full list.

`-w` changed meaning. In 0.1.18, `-w` on the render path was `--warnings` (print warnings to standard error). In 0.2,
`-w` is `--write` on `fmt`, `fix` and `lint --fix`, which rewrites the files in place (`lint -w` without `--fix` and
`render -w` are usage errors).
A script that called `carve -w doc.crv` to see warnings now gets exit `2`; use `carve diagnostics doc.crv` instead.
`fmt -w` writes the file in both versions.

| 0.1 | 0.2 |
|---|---|
| `-h`, `-V` | `--help`, `--version`; the short forms still work |
| `--html` | `carve render` (the default command) |
| `--markdown`, `--md` | `carve render --to markdown` |
| `--plain`, `--plain-text` | `carve render --to plain` |
| `--ansi` | `carve render --to ansi` |
| `--carve` | `carve fmt` |
| `--json`, `--ast` | `carve ast`; `render --json` is refused in 0.2 so a 0.1 AST call cannot silently render HTML |
| `--from-json` | `--from-ast` (on `render` and `fmt`); `ast` reads Carve source |
| `-w`, `--warnings` | `render` prints its render losses on standard error without a flag; `carve diagnostics FILE` lists the parse diagnostics |
| `--strict` | `--strict` stays: exit `1` when the render reports a diagnostic; `--strict-losses` also withholds the output on a loss |
| `-s`, `--safe` | `--profile` (see `setSafeMode()` above) with `--no-includes`; raw HTML is off unless `--raw-html` |
| `--static` | `--mode static` |
| `--smart-typography glyph\|source\|quotes-source` | the switch `--smart-typography` / `--no-smart-typography` |
| `--report-conversion-diagnostics FILE`, `--max-conversion-diagnostics N` | `--report-losses FILE` and `--max-render-losses N`, which also cover `render --to markdown\|plain\|ansi` |
| `--stamp-info`, `--stamp-check`, `fmt --stamp`, `fmt --stamp-block` | gone: 0.2 writes no provenance stamp |
| `fmt --migrate` | gone |
| `lint --platform github` | `lint --platforms '["github"]'` |
| `lint --extension NAME` | `lint --extensions '["NAME"]'`, names from the [catalog](extensions.md) |
| `carve migrate --from FORMAT FILE` | `carve import --from markdown\|gfm\|djot\|bbcode\|html FILE` |
| `carve migrate --report FILE`, `--check-loss`, `--mode`, `--djot-php` | gone: `import` prints each diagnostic as `carve[CODE]:` on standard error; `--strict-losses` fails the run on a loss |
| `carve merge base ours theirs` | `carve merge [--json \| --keep-layout] BASE OURS THEIRS` (C2-T-065) |
| `carve trace FILE` | gone |

`carve trace` and `carve migrate` are not commands in 0.2: the word is read as a file name and the run fails with
`input-unreadable`.

New in 0.2: the commands `ast`, `diagnostics`, `fix`, `flatten`, `migrate-ast` and `import`, and `--no-NAME` for
every switch. `fmt` adds `--diff`, `--normalize` and `--from-ast`; `lint` and `fix` add
`--rules`, `--platforms`, `--upgrade` and `--ignore`; `render` adds `--to`, `--profile`, `--url-policy`,
`--heading-ids`, `--heading-shift`, `--soft-break`, `--sections`, `--source-lines`, `--labels`, `--social` and
`--symbols`; `render`, `ast`, `lint` and `fmt` take `--extensions` and `--extension-options`. The
[command line guide](cli.md) describes them.

## Same input, different result

The tables above map calls. The entries below are cases where the same source, HTML or tree gives a different result
in 0.2, found while porting the 0.1.18 test suite. Each names the clause that decides it. A `U-` number points to the
row of the specification's
[upgrade map](https://github.com/markup-carve/carve/blob/main/spec/0.2/UPGRADING.md), which also says whether the
`upgrade` tool rewrites the source.

### Reading source

- **A lone CR is not a line ending** (C2-B-010). For the bytes `{.a}` CR `word` CR,
  `createEditorSession($input)->snapshot()` had an attribute token at bytes `[0, 4)` in 0.1 and has none in 0.2. LF
  and CRLF still give the token.
- **A tab after a list or description marker is padding.** `-`, a space, a tab and `x` rendered `<li>	x</li>` in 0.1
  and renders `<li>x</li>` in 0.2; ordered items behave the same (U-153, C2-B-027, C2-B-033). A description term
  `<dt>	x</dt>` becomes `<dt>x</dt>`, and a description body `<p>	x</p>` becomes `<p>x</p>` (U-193, C2-B-067,
  C2-B-069).
- **A malformed region marker is a comment line** (C2-B-137, C2-B-053). This source rendered two lists in 0.1 and
  renders one list in 0.2:

  ```
  - a
  %% #region 9
  - b
  ```

- **The table head wins over the footer** (C2-B-187). On a one-row TSV table with
  `{table header-rows=1 footer-rows=1}`, the row was a body cell in 0.1 and is a head cell in 0.2.
- **A braced comment inside image alt text** (C2-I-074). `![a{% ] %}b](/u)` was a literal `!` and a link in 0.1, and
  is an image with alt `a{% ] %}b` in 0.2.
- **An indented reference definition is text** (C2-B-081). Outside a container, a definition starts at column 0. With
  two spaces before `[a]: https://e.com/@mark`, 0.1 read a definition; 0.2 reads text, and
  `Carve::lint($source)` reports `definition-in-container` for the line.
- **A definition-shaped lazy line below an item column stays item text** (C2-B-024). After `- - a`, a footnote, link or
  abbreviation definition indented by one space was registered in 0.1; in 0.2 it continues the open paragraph, and a
  later reference to it stays unresolved.
- **A definition-shaped line ends a line-block stanza** (C2-B-024, U-130). In 0.1 `: d` stayed in the stanza; in 0.2
  the line block holds only `v`, and `: d` is not in the rendered HTML:

  ```
  - b
    ::: |
      v
      %%%
  : d
  ```

- **A table row indented past a description mark belongs to the description** (C2-B-078). In 0.1 this table followed
  the description list inside the quote; in 0.2 it is inside the description body:

  ```
  > :: t
  > : para
  >  | a |
  ```

### Rendering

- **Heading ids inside footnotes follow footnote number order** (C2-H-025). With notes defined `b` then `a` and
  referenced `a` then `b`, 0.1 gave the first rendered note heading `H-2` and the second `H`; 0.2 gives `H`, then
  `H-2`, after the body headings.
- **An unresolved reference under a profile** (C2-H-086, C2-H-177). Under `profile: comment`, `</#missing>` rendered
  `<p>missing</p>` in 0.1 and renders `<p>&lt;/#missing&gt;</p>` in 0.2.
- **A caption is filtered like its figure** (C2-H-163). 0.1 exempted a caption from custom profile allow lists. In 0.2 a
  captioned quote is a `figure`; under `profile: comment` it is degraded and reported as `profile-construct-degraded`.
- **Attribute values are HTML-escaped, not percent-encoded** (C2-H-003). For the Djot link
  `[x](https://example.org/a->b)`, 0.1 wrote the `>` in `href` as `%3E` and 0.2 writes `&gt;`. Both point to the same
  URL after HTML parsing.
- **Static diagrams use the plain code block** (C2-X-061). With the Mermaid extension in static mode, 0.1 rendered
  `<pre class="mermaid"><code class="language-mermaid">` and 0.2 renders `<pre><code class="language-mermaid">`. The
  final line break of the payload stays.
- **The table of contents lists only document-level headings** (C2-X-077). With `carve.toc` and `carve.tabs` enabled, a
  heading inside a tab had a TOC link in 0.1. In 0.2 the panel keeps `<h3 id="Heading-Inside-Tab">`, but the TOC has
  no link to it. The `upgrade` tool moves the tab's `label` attribute to its quoted title (U-413).
- **Mentions** (C2-H-100, C2-H-126, C2-H-159, C2-H-160). The URL templates stay; the classes are fixed as `mention` and
  `tag`, so the 0.1 `mentionClass` and `tagClass` overrides are gone. A denied social URL renders an anchor with
  `href=""` where 0.1 rendered an inert span. The resolver request still has `kind`, `name` and `context` but no longer
  the mention's attributes; the rendered mention keeps its authored attributes.

### Formatting and writing

- **Padding after a hard break at the end of a cell** (C2-W-062). `Carve::format()` adds one space after the terminal
  backslash: `| a\ | b |` becomes `| a\  | b |`. The same applies to `| a\ | b\ |`, `|= head\ | data |` and
  `| a\|b\ | c\|d |`. The HTML is unchanged.
- **Padding after a braced comment opener** (C2-W-059). 0.1 kept the input below as written; 0.2 writes a space after
  `{%` at the end of the first line. A one-line comment is unchanged, and a missing space before `%}` is still added.

  ```
  a {%
  A b
   %} c
  ```

- **Code that 0.1 refused to write** (C2-W-016). A code value `a`, a line feed and `# h` inside a list item was refused
  by the 0.1 writer; `Carve::writeWithDiagnostics()` in 0.2 writes a code run that reads back to the same value.
- **An empty raw inline node** (C2-W-011, C2-W-134). 0.1 threw `SourceUnspellableException` with `nodeType` and
  `reason`. In 0.2 `Carve::write($tree)` throws `CarveWriteError` with the message
  `structure-unspellable: Carve source cannot spell a raw_inline node here at /children/0/children/0`, and
  `Carve::writeWithDiagnostics($tree)` returns the nearest source with a `structure-unspellable` diagnostic. The 0.1
  exception fields have no direct counterpart.

### Tree

- **A line-block stanza holds `line` nodes** (C2-A-069). For `::: |`, `![a](i.png)`, `:::`, the 0.1 stanza was a
  `Paragraph`; in 0.2 it is a `line` node with an `image` child. The HTML is the same.
- **Abbreviation order is child order** (C2-A-080). `Document::hasAbbreviationsBeforeBody()` is gone. Document order
  decides definition precedence, so read the order of `abbreviation_def` among the document's children.
- **The AST envelope vocabulary is an object** (C2-A-012). 0.1 refused a foreign vocabulary string unless the caller
  allowed it. `Carve::decodeTree()` accepts a vocabulary object with a foreign entry without an allow list, so it no
  longer works as a gate.
- **Positions in included files are UTF-8 byte offsets** (C2-A-141). For an included file that starts with a BOM, 0.1
  gave `startOffset=1`. 0.2 gives `start=3`, `end=3` for a BOM-only file and `start=3`, `end=4` for a BOM followed by
  `a`.

### Includes

- **An invalid line range does not call the resolver** (C2-N-025, C2-N-062). For `@lines:0-2`, `2-1` and `01-2`, 0.1
  left the directive literal but still called the resolver and recorded `data.txt` as resolved. 0.2 leaves it literal,
  reports `include-option-invalid`, does not call the resolver, and `Carve::includeDependencies($tree)` lists
  `data.txt` with `read=false`.
- **No resolver means a diagnostic and a dependency** (C2-N-003, C2-N-014, C2-N-083). `FileResolver::forRoot()` throws
  `CarveOptionError: option includes: root must be absolute` for a blank, whitespace-only, `.` or relative root. Without a
  resolver, 0.1 returned no warnings and no dependencies for `{{ child.crv }}`; 0.2 reports `include-no-resolver`, and
  the dependency list holds `child.crv` with `read=false`.
- **The byte budget** (C2-N-065, C2-N-062). Under a four-byte budget, 0.1 read a five-byte target, charged five bytes
  and called no resolver for later directives. 0.2 calls the resolver, reports `include-budget`, and does not charge
  the rejected text, so the next directive calls the resolver too. Includes are block-only in 0.2 (C2-N-002): with
  each directive on its own line, a nine-byte cap admits two four-byte targets, reads the third, and reports
  `include-budget` for it.
- **An authored id beats a generated heading id** (C2-H-024, C2-N-027). `{{ r.crv #Hello }}` into a file with
  `# Hello` and a later paragraph `{#Hello}` selected the heading section in 0.1. 0.2 reserves authored ids first, so
  the heading id takes a suffix and the include renders `<p id="Hello">para</p>`.
- **Table includes** (C2-N-045, C2-B-181, C2-N-046, C2-N-039, C2-N-074).
  - `{table}` above `{{ m.csv @code:csv @lines:2-2 }}`, for a file with `h`, `b` and an unmatched quote on a later
    line: 0.1 rendered a code block with `b`; 0.2 renders a table with header `h` and cell `b`, and reports
    `delimited-table-malformed`. A quote inside the first field is literal and gives the same table without the
    diagnostic.
  - A CSV record on lines 2 and 3 selected with `@lines:3-3` gave a code fallback in 0.1; 0.2 renders the table with
    only its header, because a record is selected only when its first line is in the range.
  - `#region r` inside a quoted CSV field was a region marker in 0.1. In 0.2 it is field data, so there is no region
    `r`: the include stays literal and reports `include-region-invalid`.
  - A refused `{table}` code include with `@rows:9-10` followed by `^ Plans` rendered the caret literally in 0.1. 0.2
    reports `include-rows-out-of-range` and renders `<p>Plans</p>` (U-360).
- **`carve flatten` refuses what would render differently** (C2-T-048). A parent and two included files that each
  define `[^note]` and `{#intro}` flattened with renamed labels in 0.1. 0.2 exits `1`, writes no source, and reports
  `carve[flatten-changed]: FILE: flattened source renders differently`. `flatten` on standard input with no root
  exits `1` with `carve[include-unresolved]`, where 0.1 exited `2` with an `--include-root` hint.
- **An unusable include root** (C2-T-018, C2-T-040). The exit status stays `2`. From 0.2.1 the root is checked before
  any document is read, also for a document without includes and with `--no-includes`: an empty value gives
  `carve[usage]: the include root is empty`, a file `the include root is not a directory: PATH`, and a missing path
  `the include root cannot be read: PATH`. 0.2.0 accepted an empty value and reported a missing entry file first.

### HTML import

- **Footnote sections** (C2-M-061, C2-M-110). Every item with an `id` in the first ordered list of a `doc-endnotes` or
  `footnotes` section becomes a footnote, even one nothing references. 0.1 kept unreferenced notes visible (as an
  `<hr>` and `<ol>`, or as text under the `word` adapter); 0.2 writes `[^2]: Nothing points here.`, which renders
  nothing, and reports no diagnostic. An item without an `id` is dropped with `import-structure-repaired`.
  `<section data-footnotes>` alone is no longer a note section: it needs `role="doc-endnotes"` or class `footnotes`.
- **Line feeds in text are soft breaks** (C2-M-015). LibreOffice HTML that wraps `The` and `first note body.` across a
  source line imported as `The first note body.` in 0.1. 0.2 keeps the break in the source and the HTML.
- **Edge spaces stay inside inline elements** (C2-M-021). `<a href="/x"> x</a>` imported as ` [x](/x)` in 0.1 and as
  `[ x](/x)` in 0.2. Links, spans and emphasis behave the same.
- **Semantic spans** (C2-M-056, C2-M-057, C2-I-043). `<p><samp>out</samp></p>` imported as `[out]{samp}` in 0.1 and
  imports as `[out]{}` with `import-element-mapped` in 0.2; `var`, `cite` and `dfn` behave the same. `<small>`,
  `<bdi>` and `<output>` import as empty attribute spans instead of plain text. `<mark>` imports as `{=m=}`, not
  `=m=`. `<p><q cite="c">a<br>b</q></p>` imported with curly quotes around the text; 0.2 writes the span without them
  and reports `import-element-mapped`.
- **Containers and ids** (C2-M-056, C2-M-025, C2-M-091, C2-M-035, C2-W-039). `<div class=""><p>a</p></div>` imported
  as `a` in 0.1 and imports as a `:::` div holding `a` in 0.2. A heading with `id="Methods"` and no roundtrip marker
  imports with an authored `{#Methods}`. The HTML of a `::: note` admonition imports as the shorthand `::: note`.
- **Container labels are literal** (C2-A-187, C2-W-117). 0.1 folded whitespace in a `<p class="div-label">` into
  spaces. In 0.2 a tab stays in `groupLabel`. Up to 0.2.3 a label with a line feed is left out of the source and
  reported as `field-unspellable`; later versions fold the line feed into a space, as 0.1 did. For
  `<div><p class="div-label">a  b` LF `c</p><p>body</p></div>`, 0.1 and versions after 0.2.3 write the first block
  and 0.2.0 to 0.2.3 write the second:

  ```
  ::: [a b c]
  body
  :::
  ```

  ```
  :::
  body
  :::
  ```

- **Task items** (C2-M-032). `<li data-task-state="x"><input type="checkbox">open` imported as
  `-{data-task-state=x} [ ] open` in 0.1 and imports as `- [x] open` in 0.2. An unrecognized state attribute is
  dropped with `import-attribute-dropped`.
- **Image size in `style`** (C2-M-055, C2-M-080). 0.1 read pixel values from `style` into `width` and `height`. 0.2
  keeps the style as an attribute: `<img src="x" alt="x" style="width:20px;height:30px">` imports as
  `![x](x){style=width:20px;height:30px}`.
- **Empty inline code is dropped** (C2-M-069). 0.1 wrote an empty code span at the end of a block and reported
  `structure-unspellable` for many others. 0.2 drops every empty inline `<code>`, with no loss when it has no
  attributes and `import-structure-repaired` when an attribute is lost. An empty `<pre><code>` still imports
  (C2-M-030).
- **MathML** (C2-M-049, C2-M-050). Presentation MathML imports all its text: `<mfrac><mn>1</mn><mn>2</mn></mfrac>`
  imports as `12` with `import-element-mapped`, where 0.1 dropped it. A MathML node next to an image imports both;
  0.1 treated the image as the formula's fallback and kept one. Preprocess the HTML to keep the 0.1 behavior.
- **Line breaks in an alt text** (C2-M-043, C2-M-050). An alt text keeps its line breaks, without indentation and blank
  lines. 0.1 kept the spaces. In a figure with a caption, where 0.1 kept the line break, it is now one space, because only
  an image on one line takes a caption. Each change is reported with `import-whitespace-normalized`.
- **A caret in a table cell is escaped** (C2-B-172, C2-B-174). An attributed caret cell imported as `|{#x} ^ |` in 0.1
  and imports as `|{#x} \^ |` in 0.2, because an unescaped caret joins cells even after an attribute prefix. The cell
  renders the same.
- **Fewer, merged loss rows** (C2-M-066, C2-M-032). `<p><input type="checkbox"></p>` gave separate `element-dropped` and
  `attribute-dropped` rows in 0.1 and one `import-element-dropped` row in 0.2. A task checkbox with `onclick`, `name`
  and `value` gave three attribute rows and now gives one `import-attribute-dropped` row.

### Markdown, GFM and Djot import

- **No per-node fidelity rows outside GFM** (C2-M-080). 0.1 returned a fidelity record for each imported node, including
  preserved paragraphs. In 0.2 a GFM import returns them as `import-assessment` entries (see the
  [guide](README.md#format-write-and-import)); the diagnostics of a Markdown or Djot import list losses only.
- **Canonical source spelling.** The importer writes what `Carve::format()` writes, so several spellings changed while
  the HTML stayed the same (C2-B-024, C2-B-053, C2-W-024, C2-W-028, C2-W-044): a table after text in a list item, a
  bullet change in a quote, an ordered list's start and content column, a lazy heading-shaped line, lazy
  definition-shaped lines, the markers of a loose list, and an item followed by a separate code block.
- **An empty quoted list item** (C2-B-145) gets a comment marker where 0.1 wrote an `{empty}` sentinel.
- **GFM `~~` is a deletion** (C2-H-073). The first block imported as the second in 0.1 (`<s>`) and as the third in 0.2
  (`<del>`):

  ```
  a ~~b
    c~~
  ```

  ```
  a ~b
  c~
  ```

  ```
  a {-b
  c-}
  ```

- **No escape on a lazy line** (C2-B-012, C2-B-015). For `a`, U+0002, `b`, a line break and `    - c`, 0.1 wrote
  `\- c` on the second line; 0.2 writes `- c`, which is a lazy line of the same paragraph.
- **Escapes that keep GFM text** (C2-I-096). `[a </#x\]> b](u)` imported as `[a </#x]> b](u)` in 0.1, which reads an
  `xref` in Carve, and imports as `[a \</\#x\]> b](u)` in 0.2. The link renders the same.
- **Trailing spaces and blank lines** (C2-I-002). GFM `hello ` and `hello` followed by two line feeds both import as
  `hello` and one line feed. The HTML is unchanged.
- **A caret label with a space is a link** (GFM spec, ruling on markup-carve/carve#7445). GFM footnote labels hold no
  space, so `[^my ref]: https://example.com` defines a link. 0.1 imported a footnote; 0.2 writes each reference as an
  inline link, `[\^my ref](https://example.com)`.
- **A line break inside `<...>` ends the link** (GFM spec, ruling on markup-carve/carve#7059). The GFM link destination
  rule forbids a line break even inside angle brackets. 0.1 imported this as a link to `a\%0Ab`; 0.2 leaves it as text
  and renders `<p>[a](&lt;a<br>` followed by `b&gt;)</p>`:

  ```
  [a](<a\
  b>)
  ```

- **Djot continuation lines start at the content column** (C2-W-024). Djot `x`, a line break and `  a. y` imported with
  the indent in 0.1 and as `x` and `a. y` on two lines in 0.2. Both render one paragraph with the literal `a. y`.
