# Moving a PHP host from 0.2.0 to the typed API

This guide maps every public call of carve-php 0.2.0 to the typed API. Hosts still on 0.1 first follow the
[0.1 to 0.2 guide](migration-0.1.md), which names options by their array keys; each key is a named argument of
`Options` below.

The typed API needs PHP 8.2 or newer. It removes three things from the public surface:

- the generic `MarkupCarve\Carve\Node` with its string `type` and its `$f` field map,
- option arrays,
- the `Options` class with `Options::from()`.

A parsed tree is made of readonly classes under `MarkupCarve\Carve\Ast\Node`, one per node kind of the 0.2
schema. Options are a readonly `MarkupCarve\Carve\Options` with one named argument per option of the
specification. PHP-only switches have their own companions: `PhpRender` for rendering and `PhpImport` for import.

What stays the same: every rendered, written and formatted output, the AST JSON, diagnostic codes and their JSON, and
the refusal paths. `parse()` still returns a document, `render()` HTML, `write()` and `format()` Carve source and
`lint()` diagnostics.

The examples import `Carve` from `MarkupCarve\Carve`, `Options` from `MarkupCarve\Carve`, the option enums
and companions from `MarkupCarve\Carve\Option` and the node classes from `MarkupCarve\Carve\Ast\Node`.

## Ten common operations

Each operation shows the 0.2.0 call first and the typed call second.

### 1. Parse

```php
$document = Carve::parse($source, ['headingIds' => 'lower']);
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Options;

$document = Carve::parse("= Title\n", new Options(headingIds: HeadingIds::Lower));
$bare = Carve::parse("= Title\n", positions: false); // no `pos` on any node
```

### 2. Render HTML

```php
$html = Carve::render($source, ['profile' => 'article', 'xhtml' => true]);
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;

$html = Carve::render("Text.\n", new Options(profile: RenderProfile::Article), new PhpRender(xhtml: true));
```

### 3. Walk every node

A loop over `children` misses captions, footnotes, metadata and the other named slots. `NodeWalker` visits every slot
in schema order, and `children($node)` gives the direct child nodes of one node across all its slots.

```php
foreach ($document->children ?? [] as $child) { /* ... */ }
```

```php
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;

$document = Carve::parse("= Title\n\nText.\n");
foreach ((new NodeWalker($document))->walk() as $node) {
    echo $node->type()->value, "\n";
}
$headings = iterator_to_array((new NodeWalker($document))->filter(NodeType::Heading), false);
$same = iterator_to_array((new NodeWalker($document))->filter(Heading::class), false);
$blocks = (new NodeWalker($document))->children($document);
```

### 4. Read attributes

```php
$id = ($node->f['attrs'] ?? null)?->id;
```

```php
use MarkupCarve\Carve\Carve;

$heading = Carve::parse("{#intro}\n= Title\n")->children[0]->children[0];
$id = $heading->attrs?->id;
```

### 5. Find a kind of node

```php
if ($node->type === 'heading') { $level = $node->f['level']; }
```

```php
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;

$node = Carve::parse("== Title\n")->children[0]->children[0];
if ($node instanceof Heading) {
    $level = $node->level;
}
$isHeading = $node->type() === NodeType::Heading;
```

### 6. Change a tree and write it

Nodes are readonly. A `with...()` method returns a changed copy; rebuild the path to the root with the parent's
`withChild()` or `withChildren()`.

```php
$document->children[0]->f['level'] = 2;
$source = Carve::write($document);
```

```php
use MarkupCarve\Carve\Carve;

$document = Carve::parse("Text.\n");
$paragraph = $document->children[0];
$changed = $document->withChild(0, $paragraph);
$source = Carve::write($changed);
```

`withChild()` checks the index and the slot type of the new child. The other `with...()` methods keep every field the
call does not name.

### 7. Lint

```php
$diagnostics = Carve::lint($source, ['rules' => ['unresolved-reference-link' => false]]);
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Options;

$options = new Options(rules: ['unresolved-reference-link' => RuleState::Off]);
$diagnostics = Carve::lint("See [x][].\n", $options);
$prepared = Carve::prepareLint("See [x][].\n", $options); // lint one document repeatedly
$again = Carve::lint($prepared);
```

`rules` takes lint rules only. A parser code such as `include-not-found` throws `CarveOptionError`, and lint always
reports it. A run keeps the first 100 include failures (C2-T-024). `CarveEngine::lintWithDiagnostics()` returns a
`LintResult` with the findings in `diagnostics` and the number of failures past that cap in `suppressedDiagnostics`:

```php
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;

$missing = static fn (): IncludeResponse => new IncludeResponse(failure: IncludeFailure::NotFound);
$engine = new CarveEngine(new Options(includes: new Includes($missing)));
$result = $engine->lintWithDiagnostics(str_repeat("{{ gone.crv }}\n\n", 101));
$dropped = $result->suppressedDiagnostics; // 1
```

### 8. Import HTML, Markdown or Djot

```php
$source = Carve::importDocument($html, ['from' => 'html', 'adapter' => 'tiptap'])->source;
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\Adapter;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;

$result = Carve::importDocument(
    '<p>Hello</p>',
    new Options(adapter: Adapter::Tiptap),
    new PhpImport(from: ImportFormat::Html),
);
$source = $result->source;
$tree = $result->tree; // a readonly Document
```

`PhpImport` also takes the Markdown dialect switches `math`, `highlight`, `superscript`, `fencedDivs`, `attributes`,
`inlineFootnotes` and `abbreviations`. The HTML budgets `maxNodes` and `maxDepth` are `Options` (C2-M-114).

### 9. Export a tree

```php
$markdown = Carve::writeTo('markdown', $document);
$text = (new AnsiExporter())->export($document, ['useColors' => false])->output;
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;

$document = Carve::parse("Text.\n");
$markdown = Carve::writeTo('markdown', $document);
$text = (new AnsiExporter(useColors: false))->export($document)->output;
```

### 10. JSON tree round trip

```php
$json = Carve::encodeTree($tree);
$tree = Carve::decodeTree($json, ['extensions' => $extensions]); // a generic Node
```

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;

$json = Carve::encodeTree(Carve::parse("Text.\n"));
$document = Carve::decodeTree($json, new Options()); // a readonly Document
```

## Options

| 0.2.0 | Typed API |
|---|---|
| `['profile' => 'article']` | `new Options(profile: RenderProfile::Article)` |
| `['headingIds' => 'lower']` | `new Options(headingIds: HeadingIds::Lower)` |
| `['mode' => 'static']`, `['softBreak' => 'br']` | `RenderMode::Static`, `SoftBreak::Br` |
| `['adapter' => 'tiptap']` | `Adapter::Tiptap` |
| `['platforms' => ['github']]` | `platforms: [Platform::Github]` |
| `['rules' => ['x' => 'off']]` | `rules: ['x' => RuleState::Off]`; a boolean or an unknown rule name is refused when `Options` is built |
| `['labels' => ['endnotes' => 'Notes', 'details' => 'More']]` | `labels: new Labels(endnotes: 'Notes', extensions: ['carve.details' => 'More'])`; a misspelled core key or an unqualified extension key is refused |
| `['allowLosses' => ['destination-denied']]` | `allowLosses: [DiagnosticCode::DestinationDenied]`; a string or a code of another channel is refused |
| `['renderers' => ['carve.tabs' => ['standard' => ['mode' => 'aria']]]]` | `extensions: [Tabs::bundle(TabsMode::Aria)]`; likewise `CodeGroup::bundle(TabsMode::Aria)`, `Citations::bundle(CitationMode::AuthorDate)`, `SmartQuotes::bundle('de')` |
| `['renderers' => ['carve.toc' => 'standard']]` | `renderers: new Renderers([ClaimName::TOC => new StandardRenderer()])` |
| `['includes' => ['resolver' => $r, 'depth' => 4]]` | `includes: new Includes($r, depth: 4)`; `$r` is an `IncludeResolver` or a closure from `IncludeRequest` to `IncludeResponse` |
| `['urlPolicy' => ['deny' => ['javascript']]]` | `urlPolicy: new UrlPolicy(deny: ['javascript'])` |
| `['extensions' => ['carve.tabs']]` | `extensions: [Tabs::bundle()]`, a bundle such as `Details::bundle()`, or a catalog name such as `Name::Details`; a string is refused |
| `['social' => [...]]` | `social: new Social(...)`; resolvers are `SocialResolver` objects or closures from `SocialRequest` to `?string`, `context` is a `JsonValue` |
| `['xhtml' => true]`, `['stripAuthoredStyle' => true]` | `new PhpRender(xhtml: true, stripAuthoredStyle: true)`, the third argument of the render calls |
| `['from' => 'gfm']` | `new PhpImport(from: ImportFormat::Gfm)`, the third argument of `importDocument()` (`importHtml()` is gone) |
| `['maxNodes' => 5000]`, `['maxDepth' => 64]` | `new Options(maxNodes: 5000, maxDepth: 64)`; HTML only, another format refuses them with `unread-option` |
| `['useColors' => false]` (ANSI export) | `new AnsiExporter(useColors: false)` |
| `Options::from($array)` | removed; build `Options` directly. `Options::defaults()` gives the defaults |
| a changed copy of an array | `$options->withProfile(...)`, `withHeadingShift(...)`, `withRawHtml(...)` |

An unknown or malformed value still throws `CarveOptionError`, now when the `Options` object is built. Its message and its
`path` are the same as before.

## Every public change

### `Carve`

Every `array $options` argument is now `?Options $options`; `null` means the defaults. Every `Node` argument or result
is now a readonly `Document`, or a readonly `Ast\Node` where 0.2.0 took any node.

| 0.2.0 | Typed API |
|---|---|
| `parse(string, array): Node` | `parse(string, ?Options, bool $positions = true): Document` |
| `parseWithDiagnostics(string, array): ParseResult` | `parseWithDiagnostics(string, ?Options, bool $positions = true): ParseResult`, `->tree` is a `Document` |
| `parseWithLayout(string, array): LayoutResult` | `parseWithLayout(string, ?Options, bool $positions = true): LayoutResult`, `->tree` is a `Document`, `->layout` a `Layout\Layout` |
| `render(Node\|array\|string, array): string` | `render(Document\|string, ?Options, ?PhpRender): string` |
| `renderWithDiagnostics(Node\|array\|string, array)` | `renderWithDiagnostics(Document\|string, ?Options, ?PhpRender)` |
| `renderWithDocumentTransforms(Node\|array\|string, array $transforms, array)` | `renderWithDocumentTransforms(Document\|string, array $transforms, ?Options, ?PhpRender)` |
| `toHtml(string, array)` | removed: `render(string, ?Options, ?PhpRender)` gives the same HTML |
| `tryRenderHtmlStreaming(string, callable, array): 'complete'` | removed: 0.2 has no streaming renderer; call `render()` and pass the HTML on (markup-carve/carve#7842) |
| `toJson(string, array)` | removed: `encodeTree(parse($source, $options))` |
| `supportsIncrementalParagraphReuse()` | removed; it always returned `true` |
| none | `smartTypographyTree(Document, string $locale = 'en', ?Options): Document` (C2-T-061); only `extensions` is read |
| none | `renderView(Document\|string, ?Options, ?PhpRender): RenderView`, the view as a `Document` in `->tree()`, its JSON in `->json()` |
| none | `renderDiff(Document $before, Document $after, ?Options): string` |
| `lint(string, array): array` | `lint(PreparedLint\|string, ?Options): array` |
| none | `prepareLint(string, ?Options): PreparedLint` |
| `write(Node\|array, ?array $layout, array)` | `write(Document, ?Options, ?Layout\Layout $layout)`: the options come second, as in every other call, and the layout sidecar last. `(new Layout\LayoutReader())->fromJson($json)` reads stored JSON. A sidecar the reader or the write refuses throws `Layout\CarveLayoutError` (C2-W-001, C2-L-058) |
| `writeWithDiagnostics(Node\|array, ?array, array)` | `writeWithDiagnostics(Document, ?Options, ?Layout\Layout)`, checking the sidecar as `write()` does |
| `format(string, array, ?array)`, `formatWithDiagnostics(...)` | `format(string, ?Options, ?Layout\Layout)`, `formatWithDiagnostics(...)` |
| `writeTo(string, Node, array, ?WriterRegistry)` | `writeTo(string, Document, ?Options, ?WriterRegistry)` |
| `importHtml(string, array)` | removed: `importDocument(string, ?Options, ?PhpImport)`, which reads HTML unless the `PhpImport` companion names another format |
| `importDocument(string, array)` | `importDocument(string, ?Options, ?PhpImport)` |
| `includeDependencies(Node\|string, array)` | `includeDependencies(Document\|string, ?Options, bool $ranges = false)`, a list of `Include\IncludeDependency` records |
| `encodeTree(Node)`, `encodeEnvelope(Node)` | `encodeTree(Document)`, `encodeEnvelope(Document)`; same JSON |
| `decodeTree(string, array): Node` | `decodeTree(string, ?Options, ?AnnotationRanges $annotations): Document`; only `extensions` is read, the annotation-range sidecar is its own argument, read with `Json\AnnotationRangesReader::fromJson()` |
| `validateTree(Node\|array, array): void` | `validateTree(Document\|string, ?Options, ?AnnotationRanges $annotations): void`; a string is the tree's JSON |
| `validateLayout(string, ?array $tree)` | removed (carve#7849): read the JSON with `Layout\LayoutReader::fromJson()` and pass the `Layout` to `write()` or `writeWithDiagnostics()`, which check it against the tree; both throw `Layout\CarveLayoutError` |
| `applyPatch(Node, array $patch, array $options)` with `fingerprint` in the options | `applyPatch(Document, array $patch, ?string $fingerprint, ?Options): Document`; `$patch` holds `Json\PatchOperation` objects only, a stored patch reads in with `PatchOperationReader::fromJson()` |
| `diffTree(Node, Node)`, `treeFingerprint(Node)` | `diffTree(Document, Document)`, a list of `Json\PatchOperation` whose `value` is a `Json\PatchValue` (`json_encode()` gives the RFC 6902 entry; `applyPatch()` takes them), `treeFingerprint(Document)` |
| `migrateTree(array\|string $tree, array $options)` | `migrateTree(string $json, ?string $source)`, a `Json\MigrationResult` with `tree` (a `Document`), `layout` (a `Layout`), `diagnostics` (`Diagnostic` objects) and `envelope` (JSON text or null) |
| `headingId(string, array $options)` | `headingId(string, HeadingIds $mode = HeadingIds::KeepCase)` |
| `positionOf(string, mixed $offset)` | `positionOf(string, int $offset)`, a `SourcePosition` with `line` and `column` |
| `plainText(Node\|array)` | `plainText(Ast\Node\|array)` |
| `tableGrid(Node $table)` | `tableGrid(Ast\Node\Table $table)`, a list of `Ast\TableGridRow` (`row`, `group` as `TableHead\|TableBody\|TableFoot`, `cells`) |
| ``safeCodeFence(string $content, string $marker = '`')`` | `safeCodeFence(string $content, Export\FenceMarker $marker = FenceMarker::Backtick)` |
| `selectIncludeRegion(string $source, string $name, string $mode)` | `includeRegion(string $text, string $name, bool $code = false)`, as carve-js `includeRegion()`: an `Include\IncludeRegion` with `ok`, `text`, `start`, `end` and, for `include-region-invalid`, `reason` (an `Include\RegionError`: `->value` is the code `malformed` or `missing`, `->message()` the carve-js reason text) instead of null. Mode `'code'` is `code: true` |
| `createEditorSession(string, array)`, `new EditorSession(string, array)` | `createEditorSession(string, ?Options, ?Document $priorTree)`, `new EditorSession(string, ?Options, ?Document)` |
| `EditorSession::update(array $changes)` with `from`, `to`, `insert` arrays | `update(array $changes)` with `Ast\EditorChange` objects |
| `snapshot()` and `update()` return arrays (`ast`, `layout`, `nodes`, `identity`, `changedPaths`) | an `Ast\EditorSnapshot` (`tree`, `layout`, `nodes` of `EditorNode`, `changedPaths`); `json_encode()` gives the old JSON without `identity`. The identity sidecar is gone: pass a `priorTree` with node `id` values for ids that survive updates |
| `importDocument($input, ['from' => 'bbcode'])` | `importDocument($input, ?Options, new PhpImport(ImportFormat::Bbcode))`; only the loss options apply |
| `mergeTree(Node, Node, Node, array)` | `mergeTree(Document, Document, Document, ?Options): MergeResult`; `->tree` is a `Document` |
| `createReversibleTreePatch(Node, Node, array)` | `createReversibleTreePatch(Document, Document, ?Options): ReversibleTreePatch` |
| `applyReversibleTreePatch(Node, ReversibleTreePatch, PatchDirection\|string, array)` | `applyReversibleTreePatch(Document, ReversibleTreePatch, PatchDirection, ?Options): Document` |
| `summarizeTreeChanges(Node, Node, array)` | `summarizeTreeChanges(Document, Document, ?Options): array` |
| `createSourcePatch(SourceSnapshot, Node, array)` | `createSourcePatch(SourceSnapshot, Document, ?Options)`; `SourceSnapshot->tree` is a `Document`, `->layout` a `Layout` |
| `formatSourcePatch(string, array)` | `formatSourcePatch(string, ?Options)` |
| `assessTablePreservation(Node, TableTarget\|string, array)` | `assessTablePreservation(Document, TableTarget, ?Options, ?TablePreservationOptions)`; `maxDiagnostics`, `strictPreservation` and `useColors` move to the companion |
| `renderWithTablePreservation(Node\|string, TableTarget\|string, array)` | `renderWithTablePreservation(Document\|string, TableTarget, ?Options, ?TablePreservationOptions)` |

Beyond the calls of C2-T-005, `Carve` keeps `SPEC_VERSION`, `version()`, `headingId()`,
`includeRegion()`, `plainText()`, `tableGrid()`, `safeCodeFence()`, `writers()`, `writeTo()`,
`createEditorSession()` and `renderWithDocumentTransforms()`, which
carve-js and carve-rs offer too. `SPEC_VERSION` is the version string (`'0.2'`) and `SPEC_COMMIT` the pinned
commit, the two fields of the carve-js `SPEC_VERSION` record. The node type lists of carve-js `NODE_TYPES` are
`NodeType::BLOCK` and `NodeType::INLINE`. `lint()` keeps one call for source and a `PreparedLint` handle, as the specification
lists it; options passed with a handle throw `CarveOptionError` because they belong to `prepareLint()`.

### `CarveEngine`

New: a readonly engine that holds validated options, for a host that renders many documents with one configuration.

```php
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;

$engine = new CarveEngine(new Options(profile: RenderProfile::Article));
$first = $engine->render("Text.\n");
$second = $engine->render("More text.\n");
```

Besides `lintWithDiagnostics()`, it offers every call of `Carve` that takes options, without the options argument: `parse()`,
`parseWithDiagnostics()`, `parseWithLayout()`, `createEditorSession()`, `render()`, `renderWithDiagnostics()`,
`renderWithDocumentTransforms()`, `renderView()`, `renderDiff()`, `write()`,
`writeWithDiagnostics()`, `writeTo()`, `format()`, `formatWithDiagnostics()`, `lint()`, `prepareLint()`,
`importDocument()`, `includeDependencies()`, `decodeTree()`, `validateTree()`, `smartTypographyTree()`, `mergeTree()`,
`createReversibleTreePatch()`, `applyReversibleTreePatch()`, `summarizeTreeChanges()`, `createSourcePatch()`,
`formatSourcePatch()`, `assessTablePreservation()` and `renderWithTablePreservation()`. The tree calls read only the
engine's `extensions`, and `formatSourcePatch()` only `alignTables`, `normalize` and `extensions`. The other calls
refuse an option they do not read, as on `Carve`, so keep one engine per kind of call: `profile` is a render option
and `parse()` throws `CarveOptionError` for it.

### Results and errors

- `ParseResult`, `LayoutResult` and `ImportResult` hold a readonly `Document` in `tree`. `ImportResult` has no
  `document` field, no `treeArray()` and no public constructor; for a JSON-shaped array, decode
  `Carve::encodeTree($result->tree)`. The loss flags `hasRefusingLoss` and `hasUnallowedLoss` are gone:
  `strictLosses` makes the import throw, and the diagnostics name every loss.
- `RenderView` is new: `renderView()` returns it. `tree()` is the view as a `Document`; `json()` is the view as
  render-view-schema.json writes it, with transient fields such as the `origin` of a snippet copy.
- `MigrationResult` holds `tree` (a `Document`, which 0.2.0 called `document` and gave as an array), `layout` (a
  `Layout`) and `envelope` (the envelope as JSON text, keeping the input's vocabulary and extension declarations).
- `SourceSnapshot` takes the `Layout` of `parseWithLayout()` as it is, not its JSON array.
- `includeDependencies()` returns `IncludeDependency` records (`path`, `from`, `file`, `read`); with
  `ranges: true`, each one whose node has a position carries the directive's byte range in `range`.
- `Diagnostic` carries its position as `?ByteRange $range` (`startOffset`, `endOffset`) instead of the ints
  `$startOffset` and `$endOffset` with `-1` for no range: read `$d->range?->startOffset` and test
  `$d->range === null` where 0.2.0 tested `$d->startOffset < 0`. An `IncludeSite` carries `?ByteRange $range` too.
  `new Diagnostic(..., $path, 2, 5)` becomes `new Diagnostic(..., $path, new ByteRange(2, 5))`.
- `Diagnostic::$code` is a `RecordCode` whose string is in `value`, since importers add codes of their own; it casts to
  that string and encodes to JSON as one. `Diagnostic::knownCode()` reads it as a `DiagnosticCode` case, the codes of `data/lint-rules.json`, and gives null for any other code.
- Every result record (`ParseResult`, `LayoutResult`, `RenderResult`, `WriteResult`, `ExportResult`,
  `MigrationResult`, `MergeResult`, `SourcePatchResult`), `Diagnostic`, `IncludeSite`, `ByteRange` and
  `SourcePatchDiagnostic` is a `final readonly class` that implements `JsonSerializable`. `ImportResult` implements
  it too, with readonly fields; it is no readonly class because it reads `tree` on first use. `toArray()` is gone from `Diagnostic`, `IncludeSite`,
  `RenderResult`, `PatchOperation`, `ReversibleTreePatch`, `TreeChange`, `Layout`, `LayoutNode`, `LayoutWrap`,
  `OptionSpelling`, `TablePreservationReport` and `TableFinding`, which all implement `JsonSerializable`: call `jsonSerialize()` or `json_encode()`, which give the same JSON as before, with a
  diagnostic's `range` left out where it has none. The results with diagnostics have `codes()`.
- `Channel::ImportLoss` is gone: no entry used it, and the record has four channels (C2-A-173). Import losses are
  in `Channel::RenderLoss`.
- `SourcePatchDiagnostic` stays a separate type: a source patch reports in the shape of C2-T-066, not in the
  diagnostics record. Its position is the same `?ByteRange $range` as a diagnostic's (0.2.1, carve#8042).

### Errors

The errors follow the spec error table (`data/errors.json`, C2-T-006, C2-T-080): the spec names, the fields of
each row and a backed enum of reason codes. The prose that 0.2.0 kept in `reason` is now only in the message, and
the message is engine text, so match on the class and the fields. The import errors and `Ast\EditorChangeError`
keep their names without the `Carve` prefix, as the spec error table (`ImportInputError`, `ImportLimitError`) and
carve-js (`EditorChangeError`) spell them.

| 0.2.0 | Typed API |
|---|---|
| `InputError` | `CarveInputError` with `profile` (`RenderProfile`) and `limit` (the profile's byte limit) |
| `OptionError`, nullable `path` | `CarveOptionError` with `option` (the catalog name), `path` (always set) and `reason` (`OptionErrorReason`: `invalid-value`, `unknown-option`, `unread-option`, `unsupported-option`) |
| `RenderError` | `CarveRenderError`, `diagnostics` unchanged |
| `Json\TreeError`, `reason` prose, `pointer` | `Json\CarveTreeError` with `path` and `reason` (`Json\TreeErrorReason`, 14 codes) |
| `Json\PatchError`, `reason` prose | `Json\CarvePatchError` with `path` and `reason` (`Json\PatchErrorReason`) |
| `Layout\LayoutError`, `reason` prose, `pointer` | `Layout\CarveLayoutError` with `path` and `reason` (`Layout\LayoutErrorReason`) |
| `Merge\MergeError` | `Merge\CarveMergeError` with `reason` (`Merge\MergeErrorReason::InconsistentState`) |
| `SourcePatch\SourcePatchError`, `reason` prose | `SourcePatch\CarveSourcePatchError` with `path` and `reason` (`SourcePatch\SourcePatchErrorReason`) |
| `Import\ImportInputError` | adds `from` (`ImportFormat`) and `reason` (`Import\ImportInputReason`); the class is final |
| `Import\ImportLimitError extends ImportInputError`, `limit` `'nodes'` or `'depth'` | `Import\ImportLimitError` on its own: `from`, `option` (`Import\ImportLimitOption::MaxNodes` or `MaxDepth`) and `limit`, the integer budget. Catch both import errors where 0.2.0 caught `ImportInputError` |
| `Import\Bbcode\BbcodeInputTooLargeError` | `ImportInputError` with `from` `ImportFormat::Bbcode` and `reason` `ImportInputReason::InputTooLong` |
| `InvalidArgumentException` from `new Diagnostics\ByteRange()` | `CarveOptionError` with `option` `range` and `path` `/range/startOffset` or `/range/endOffset` (it still extends `InvalidArgumentException`) |
| `InvalidArgumentException` from a typed AST constructor (`new Heading([], 0)`) and from `NodeWalker` | `Ast\CarveNodeError` (still an `InvalidArgumentException`) with `owner` (the refusing class) and `field` (empty for the value as a whole) |

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;

try {
    Carve::decodeTree($json);
} catch (CarveTreeError $e) {
    $retry = match ($e->reason) {
        TreeErrorReason::UnsupportedVersion => true,
        default => false,
    };
}
```

Every public reader takes JSON text: `SourcePatchReader::fromJson()`, `ReversibleTreePatchReader::fromJson()`,
`PatchOperationReader::fromJson()` and `AnnotationRangesReader::fromJson()`. The patch readers throw the patch error
with its `path` and `reason`. `SourcePatchReader::read(array)` and `ReversibleTreePatchReader::fromArray()` are gone:
pass `json_encode()` of the data instead. A direction that arrives as text goes through
`ReversibleTreePatchReader::direction($text)`, which throws `CarveOptionError` for anything but `forward` and `inverse`
(C2-T-071).

### Exporters and output writers

| 0.2.0 | Typed API |
|---|---|
| `MarkdownExporter->export(Node\|array, array)`, `->write(...)` | `export(Document, ?Options)`, `write(Document, ?Options)` |
| `PlainTextExporter->export(Node\|array, array)`, `->write(...)` | `export(Document, ?Options)`, `write(Document, ?Options)` |
| `AnsiExporter->export(Node\|array, ['useColors' => false])` | `(new AnsiExporter(useColors: false))->export(Document, ?Options)` |
| `OutputWriter->write(Node, array)` | `write(Document, ?Options): string`, for every host writer |
| `CarveWriter`, `HtmlWriter`, `WriterRegistry->write(...)` | the same, with `Document` and `?Options` |

### ProseMirror bridge

| 0.2.0 | Typed API |
|---|---|
| `new ProseMirrorRenderer(['mapping' => $m, 'urlPolicy' => $p])` | `new ProseMirrorRenderer($m, new UrlPolicy(...))` |
| `->render(Node\|array)`, `->renderJson(Node\|array)` | `->render(Document)`, `->renderJson(Document, int $flags = 0)` |
| `->renderSource(string, array)` | `->renderSource(string, ?Options)` |
| `new ProseMirrorToCarve(['mapping' => $m])` | `new ProseMirrorToCarve($m)` |
| `->convert($doc, array)`, `->convertWithDiagnostics($doc, array)` | `->convert($doc, ?Options)`, `->convertWithDiagnostics($doc, ?Options)` |
| `->toTree($doc)`, an array | `->toTree($doc)`, a `Document` |
| `->toTreeWithOrigins($doc)`, an array with `tree`, `origins` and `pointers` | a `ProseMirrorTree` with the same three fields, `tree` a `Document`, and `ignoredAttributes` |

`ProseMirrorToCarve::carveTypeFor()` and `proseMirrorNames()` stay static.

### Extensions

- Renderers and matcher transforms are typed by two interfaces: `NodeRenderer::render(Node $node, RenderHost $host):
  OutputNode` and `ClaimTransform::transform(Claim $claim): ?Node`, both on readonly nodes. `ExtensionDefinition`,
  `withRenderer()`, `withBuildTimeRenderer()` and `Renderers` take an implementation or a closure of the same shape.
  A renderer or transform always receives readonly nodes: a closure that declares the 0.2.0 engine node fails as a
  renderer and is reported as `extension-renderer-failed`, and a transform must return a readonly node or null.
- `RenderHost` reads and hands back readonly nodes only: `blocks`, `inlines`, `plainText` and `attributes()` take
  readonly nodes, and `engineAttributes()`, `renderNode()`, `forTyped()`, `typedMap()` and the `texts` and `map`
  constructor arguments are gone. The renderers of the standard extensions (`Tabs::render()`, `Details::disclosure()`,
  `ImgFence::render()` and the rest) take readonly nodes too.
- Exporters are typed by `NodeExporter::export(Node $node, ExportHost $host): string` on readonly nodes.
  `ExtensionDefinition` and `withExporter()` take an implementation or a closure of the same shape; a closure that
  declares the 0.2.0 engine node fails with a `TypeError`.
- Document transforms are typed by `ViewTransform::transform(Document $view): Document`. `DocumentTransform` and the
  `documentTransform` of an `ExtensionDefinition` take an implementation or a closure of the same shape, and
  `DocumentTransform::$run` is now `$transform`. A closure that declares the 0.2.0 engine node fails and is reported as
  `extension-transform-failed`.
- The `codeBlockRenderer` option receives the readonly `CodeBlock`; a callback that declares the engine node is no longer
  accepted.
- A matcher transform reads the claimed node with `Claim::typedNode()`. `Claim::fallbackInlines()` gives the claimed
  inline content with each core inline extension lowered to its `ext-NAME` span, the form a readonly fallback holds
  (C2-X-022). The claimed nodes it keeps retain their source positions. A claim holds no engine node:
  `Claim::copyNode()`, `Claim::apply()` and the engine node of a claim are gone.
- The renderer and transform methods of the standard extensions (`Tabs::render()`, `Citations::transform()`,
  `ImgFence::render()` and the like) are private or live in internal classes. Register the bundles instead:
  `Tabs::bundle()`, `Citations::bundle()`, `ImgFence::bundle()` (`ImgFence::bundle('svg')` for other fence
  languages). `Details::definition()`, `container()`, `attrs()` and `disclosure()`, `FencedRender::source()`,
  `ExportHost::typedMap()` and `TablePreservationOptions::toArray()` are gone from the public classes.
- `Options(extensions: ...)` takes bundles (`ExtensionProvider`) as well as single `ExtensionDefinition`s and names.

### Extension renderers return structured output

A renderer no longer returns an HTML string. It returns one output node of `Extension\Output` (carve#7839, C2-X-034,
C2-X-083), which the host checks and writes. The host escapes, filters and maps ids, so a renderer passes raw values.

| 0.2.0 | Typed API |
|---|---|
| `render(...): string` returning HTML | `render(...): OutputNode`: `Element`, `Text`, `Fragment`, `Content` or `Raw` |
| `($host->blocks)($nodes, $depth)`, `($host->inlines)($nodes)` returning HTML | `$host->blocks($nodes, $depth)`, `$host->inlines($nodes)` returning a `Content` node |
| `($host->plainText)($nodes)` | `$host->plainText($nodes)` |
| `$host->attributes($node, $block = true, $bare, $element): string` | `$host->attributes($node, AttributeMode::Block, style: null): array<Attribute>`; the mode is `Inline` (the default), `Block` (adds `data-source-line`) or `Bare` (only that line) |
| `($host->nextId)($prefix, $reserve)`, `($host->idTaken)($id)` | `$host->nextId($prefix, $writtenSuffixes)`: no id in use is the result followed by any suffix |
| `RenderHost::escapeText()`, `escapeAttribute()`, `$host->attribute()` | removed: write `new Text($value)` and `new Attribute($name, $value)` |
| `$host->label($key, $default)`, `$host->groupLabel` | `$host->labels->footnoteBacklink ?? $default` for a core label, `$host->labels->extensions['carve.details'] ?? $default` for an extension label; the tabs group label is `$host->labels->tabsGroup` |
| `$host->profile`, `$host->mode` as strings | `RenderProfile` and `RenderMode` enums |
| `$host->isUrlAllowed($url)`, `$host->idPrefix`, `$host->stripAuthoredStyle` | removed: the host applies the URL policy, `idPrefix` and `stripAuthoredStyle` when it writes the output; `$host->urlPolicy` holds the policy |
| `new RenderHost(...)` | built by the engine only |
| HTML written unread | `Raw` nodes, only for `ExtensionDefinition(trustedRaw: true)` or `new TrustedRawRenderer($renderer)` (C2-X-086) |

Output that fails the check (C2-X-084: a refused element such as `script` or `iframe`, a duplicate attribute, children
on a void element, nesting deeper than 256, an untrusted `Raw`) writes the fallback and reports
`extension-renderer-failed`, as a throwing renderer does. In an old-only region of `renderDiff()` the output writes no
`id` or `name` and a trusted `Raw` node is written as text (C2-H-222).

```php
// 0.2.0
$renderer = static fn (BlockExtension $node, RenderHost $host): string
    => '<aside' . $host->attributes($node) . '>' . ($host->blocks)($node->children) . '</aside>';

// typed API
$renderer = static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element(
    'aside',
    $host->attributes($node, AttributeMode::Block),
    [$host->blocks($node->children)],
);
```

Two attributes with one name fail the check, so a renderer that adds a generated attribute an author may also write
merges it into the node first (`$node->withAttrs(...)`) and passes that node to `attributes()`. The standard
renderers write the same HTML byte for byte.

### Extension registrations and factories

The extension host is frozen as of 0.2.1. Its registration fields and the factories of the standard extensions take
typed values instead of arrays and strings.

| 0.2.0 | Typed API |
|---|---|
| `matcher: ['form' => 'fence', 'name' => 'embed']` | `matcher: new Matcher(BlockExtensionForm::Fence, 'embed')`; an inline claim takes `InlineExtensionForm::Inline` (both from `Ast\Enum`) |
| `parent: ['name' => 'carve.tabs', 'slot' => 'body']` | `parent: new ParentSlot('carve.tabs', 'body')` |
| `$claim->form === 'div'` | `$claim->form === BlockExtensionForm::Div` |
| `$claim->source['body']`, `['title']`, `['groupLabel']` | `$claim->source->body`, `->title`, `->groupLabel`: the `Ast\Value\BlockExtensionSource` or `InlineExtensionSource` the extension node carries |
| `$claim->divSourceOf($div, 'tab')['body']` | `$claim->divSourceOf($div, 'tab')->body` (a `BlockExtensionSource`) |
| `semanticKeys: [['abbr', 'title'], ['kbd', null]]` | `semanticKeys: [new SemanticKey('abbr', 'title'), new SemanticKey('kbd')]` |
| `quotes: ['„', '“', '‚', '‘']` | `quotes: new QuoteGlyphs('„', '“', '‚', '‘')`; `apostrophe` stays a string |
| `$claim->quotes[0]`, `$claim->quotes[4]` | `$claim->quotes?->openDouble`, `$claim->apostrophe` (`QuoteGlyphs` has no `toArray()`) |
| `Citations::bundle('author-date')`, `Citations::MODES` | `Citations::bundle(CitationMode::AuthorDate)`; `MODES` is gone, `CitationMode::cases()` lists the modes |
| `FencedRender::bundle(..., contentMode: 'json')` | `contentMode: FenceContent::Json` |
| `Transforms::defaultAttributes(['heading' => ['class' => 'h']])` | `Transforms::defaultAttributes(new DefaultAttributes(NodeType::Heading, new Attributes(classes: ['h'])))` |
| `SvgSanitizer::sanitize($svg, ['allowLinks' => true])`, `SvgSanitizeOptions::fromArray()` | `SvgSanitizer::sanitize($svg, new SvgSanitizeOptions(allowLinks: true))`; `urlPolicy` is a `Option\UrlPolicy`; the result is an `SvgSanitizeResult` (`svg`, `ok`) |
| `Navigation::headingPermalinks()`, `headingNumbers()`, `headingReference()`, `externalLinks()`, `linkPolicy()`, `autolink()`, `tableOfContents()`, `tocPlacement()` returning an `ExtensionDefinition` | each returns a `Bundle`; pass it in `extensions` as before |
| `headingNumbers(crossref: 'number-title')` | `crossref: CrossReference::NumberTitle` (`Number`, `NumberTitle`, `Title`) |
| `tableOfContents(listType: 'ol', position: 'bottom')` | `listType: TocListType::Ol, position: TocPosition::Bottom` |
| `Tabs::extensions(true, 'aria')`, `Tabs::extensions()` | `Tabs::bundle(TabsMode::Aria)`, `Tabs::bundle()->withoutRenderers()` (claims only, no renderer) |
| `CodeGroup::bundle('aria')` | `CodeGroup::bundle(TabsMode::Aria)` |
| `ColorSwatch::bundle('after', 'round')` | `ColorSwatch::bundle(SwatchPosition::After, SwatchShape::Round)` |
| `Name::...->create($options)` returning a list | returns one `Bundle`; drop the `...` spread in `extensions`. A configuration value for an enum parameter is its case value (`'list_type' => 'ol'`) |
| `Details::definition()`, `Citations::standardDefinitions()` | internal |

A closed option set given an unknown string used to throw `InvalidArgumentException`; an enum makes that state
unwritable, so those checks are gone.

### Removed

| 0.2.0 | Typed API |
|---|---|
| `Node`, `Node::at()`, `Node::text()`, `$node->type`, `$node->f[...]` | the generated node classes, `$node->type()`, named properties |
| `Options::from()`, `Options->label()`, `Options->textQuotes()` | `Options` |
