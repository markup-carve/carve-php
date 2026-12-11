# Upgrading from carve-php 0.2.0 to the typed API

The typed API is the public API of the release after 0.2.0 and needs PHP 8.2 or newer. Rendered HTML,
written and formatted Carve source, diagnostic codes and option refusals stay the same as in 0.2.0. AST JSON moves
to contract 3.0 (step 14).

[docs/migration.md](docs/migration.md) shows the 0.2.0 call and the typed call for every public method, starting
with the ten operations most hosts use. Hosts still on 0.1 first follow the
[0.1 to 0.2 guide](docs/migration-0.1.md).

The typed API preview used `Ast\Generated\*`, `Generated\Options` and `Generated\Option\*`.
These names move to `Ast\Node\*`, `Options` and `Option\*` in 0.2.1, with no aliases for the preview names.
The former internal root `Options` class is now `EngineOptions`; hosts use the readonly public `Options`.

HTML import restores the 0.1 `alignmentClasses` switch through the typed host companion:
`Carve::importDocument($html, new Options(), new PhpImport(alignmentClasses: ['center' => 'text-center']))`.
It maps recognized `text-align` declarations outside table cells to the chosen class. Invalid alignment keys and class names throw `CarveOptionError` when `PhpImport` is constructed.

## What to change

**ProseMirror bridge mappings.** Pass the mapping table directly to either constructor:
`new ProseMirrorRenderer($mapping)` and `new ProseMirrorToCarve($mapping)`. The 0.2.0 wrapper
`['mapping' => $mapping]` is no longer accepted; an unknown top-level mapping key now throws
`CarveOptionError` when the bridge is constructed. Mapping values must be `MappingEntry` objects; array entries
also fail at construction. For example:

```php
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;

// 0.2.0
$mapping = ['nodes' => ['badge' => ['as' => 'span', 'class' => 'badge']]];

// 0.2.1
$mapping = ['nodes' => ['badge' => MappingEntry::declared(Placement::Inline, 'badge')]];
```

The 0.2.1 preview accepted a string placement in `MappingEntry::declared()` and its public constructor.
Pass `Placement::Inline` for `span` or `Placement::Block` for `div` in both calls. Entries now store
`?Placement`, so an invalid placement fails when the entry is constructed instead of when a bridge is built:

```php
// Before: accepted until bridge construction.
$entry = MappingEntry::declared('section', 'badge');

// After: only the two placements are constructible.
$entry = MappingEntry::declared(Placement::Block, 'badge');
```

Custom `toTree` callbacks now return an `Ast\BlockContent` or `Ast\InlineContent` node, and `fromTree` callbacks
receive that node. Their child helpers also use typed nodes on the Carve side. Returning an array from `toTree`
throws `CarveOptionError`. See [the bridge guide](docs/prosemirror.md#application-nodes).

1. **Options.** Replace every option array with `new Options(...)` from `MarkupCarve\Carve`, using the types in `MarkupCarve\Carve\Option`:
   its enums (`RenderProfile`, `HeadingIds`, `RenderMode`, `Adapter`, `RuleState`, ...) and value objects (`Renderers`,
   `Includes`, `UrlPolicy`, `Social`). `Options::from()` is gone. Options take no strings, booleans or bare
   closures where a type exists: `extensions` lists definitions, bundles or `Extension\Name` cases (not
   `'carve.tabs'`), `rules` maps to `RuleState` (not `true`/`false`), `codeBlockRenderer` is a `CodeBlockRenderer`
   and the `Social` resolvers are `SocialResolver`s (closures of the same shape still work; a resolver now receives
   a `SocialRequest` instead of an array), and `Social::$context` is a `JsonValue` (`SocialContext` is gone).
   `labels`, `renderers` and `urlPolicy` no longer accept `null`. The value objects `Includes`, `PhpImport`,
   `PhpRender`, `Renderers`, `Social` and `UrlPolicy` have no `toArray()`, and `StandardRenderer` has no
   `toLegacy()`: the option array they produced is internal. Read their public properties instead.
2. **PHP-only switches.** Pass `xhtml` and `stripAuthoredStyle` as `new PhpRender(...)`, the third argument of the
   render calls. Pass the import format and the Markdown dialect switches as `new PhpImport(...)`, the third
   argument of `importDocument()`, which also replaces `importHtml()`. The HTML budgets `maxNodes` and `maxDepth` are named
   arguments of `Options` (C2-M-114); `PhpImport` has no `maxDepth`.
3. **Trees.** `parse()`, `decodeTree()`, `applyPatch()` and the result objects return a readonly `Document` from
   `MarkupCarve\Carve\Ast\Node`. Read fields as properties (`$heading->level`, `$node->attrs?->id`), test kinds
   with `instanceof` or `$node->type()`, and walk every slot with `NodeWalker`. When constructing one by hand,
   `new Document($blocks)` uses the engine's current AST version; an explicit second argument remains valid and
   is checked.
4. **Edits.** Nodes are readonly. Change a tree with `with...()` copies, rebuilding the path to the root.
5. **Extensions.** Callbacks receive readonly nodes. Renderers implement `NodeRenderer`, matcher transforms
   `ClaimTransform`, exporters `NodeExporter` and document transforms `ViewTransform`, or are closures of the same
   shape; one that declares the 0.2.0 engine node no longer works, and neither does such a `codeBlockRenderer`
   (it receives the readonly `CodeBlock`). `DocumentTransform::$run` is now `$transform`. A
   transform reads its claimed node with `Claim::typedNode()` and returns a readonly node or null.
   `Claim::copyNode()` is gone, and the `Claim::$sourceName` and `$divSource` closures are the methods
   `divName($div)` and `divSourceOf($div, $name)`. Register the
   standard extensions through their bundles; their render and transform methods are internal. The bundle
   parameters are typed for static analysis: `Navigation::externalLinks()` takes `internalHosts` as `array<string>`,
   `Citations::bundle()` a `bibliography` of decoded CSL-JSON items, and `Extension\Name::create()` options of
   decoded configuration values, keyed by string.
   `SvgSanitizer::sanitize()` returns an `Extension\SvgSanitizeResult` instead of `['svg' => ..., 'ok' => ...]`:
   read `$result->svg` and `$result->ok` where 0.2.0 read `$result['svg']` and `$result['ok']`.
   `RenderHost::attributes()` takes an `AttributeMode` in place of the `block` and `bare` flags:
   `attributes($node, AttributeMode::Block)` for `block: true`, `AttributeMode::Bare` for `block: true, bare: true`.
6. **Exporters and writers.** `export()` and `write()` take a `Document` and `?Options`; ANSI colors are a
   constructor switch, `new AnsiExporter(useColors: false)`. A host `OutputWriter` implements
   `write(Document $tree, ?Options $options = null): string`.
7. **Errors.** The errors take the names and fields of the spec error table (C2-T-006, C2-T-080):
   `InputError`, `OptionError`, `RenderError`, `Json\TreeError`, `Json\PatchError`, `Layout\LayoutError`,
   `Merge\MergeError` and `SourcePatch\SourcePatchError` gain the `Carve` prefix. `reason` is a backed enum of
   codes, `$pointer` is `$path`, and the prose moves to the message. `ImportLimitError` no longer extends
   `ImportInputError`, and `Import\Bbcode\BbcodeInputTooLargeError` is gone. The
   [error table in docs/migration.md](docs/migration.md#errors) lists every change. The extension factories
   (`Extension\Name::create()`, `FencedRender::bundle()`, `Navigation::externalLinks()`,
   `Transforms::tabNormalize()`) refuse a bad option with `CarveOptionError` instead of a plain
   `InvalidArgumentException` (which it still extends): `option` is the extension's configuration name and `path`
   points at the key, as `/color_swatch/colour`. `new Diagnostics\ByteRange()` refuses a negative start or an end
   before the start with `CarveOptionError` (option `range`) instead of a plain `InvalidArgumentException`.
8. **Diagnostics.** `Diagnostic::$code` and `SourcePatchDiagnostic::$code` are `RecordCode` values.
   Compare `$d->code->known()` with a `DiagnosticCode` case for catalog codes, or read `$d->code->value` for the
   wire string, including an importer's declared extension code. Construct a public entry with
   `new RecordCode(DiagnosticCode::WriterRefused)` or `new RecordCode('vendor-code')`.
   Result `codes()` helpers still return the wire strings. `Diagnostic::$severity` is a `Severity` enum (`Error`, `Warning`, `Hint`, `Info`),
   `$channel` a `Channel` enum, and `$fidelity` and `$confidence` are `Fidelity` and `Confidence` enums, all from
   `MarkupCarve\Carve\Diagnostics`. Compare with the case (`$d->channel === Channel::RenderLoss`) or read `->value`
   for the old string. The position is `?ByteRange $range` (`startOffset`, `endOffset`), null where 0.2.0 gave
   `-1`, and `$includedBy` is a list of `IncludeSite` objects (`file`, `range`). `Diagnostic::knownCode()` also gives the
   `DiagnosticCode` case of a catalog code. Diagnostics and result records are `final readonly` and
   `JsonSerializable`: `jsonSerialize()` replaces `toArray()` and the JSON output keeps its 0.2.0 shape.
   The same holds for `PatchOperation`, `ReversibleTreePatch`, `TreeChange`, `Layout`, `LayoutNode`, `LayoutWrap`,
   `OptionSpelling`, `TablePreservationReport` and `TableFinding`, which had both methods or only `toArray()`:
   write `$layout->jsonSerialize()` (or `json_encode($layout)`) where 0.2.0 wrote `$layout->toArray()`.
   `Channel::ImportLoss`, which no entry used, is gone.
9. **Result records.** `positionOf()` returns a `SourcePosition`, `selectIncludeRegion($source, $name, $mode)` is
   `includeRegion($text, $name, $code)` as in carve-js and returns an `IncludeRegion` (`ok`, `text`, `start`, `end`,
   `reason`) instead of null, `tableGrid()` returns `TableGridRow` objects, `migrateTree()` returns a
   `MigrationResult` and `diffTree()` returns `PatchOperation` objects. Read fields as properties instead of array keys.
   The region `reason` is an `Include\RegionError` backed by the codes `malformed` and `missing`; `->message()` gives
   the reason text. `tableGrid()` takes an `Ast\Node\Table` (another node is a `TypeError`, no longer a
   `CarveOptionError`), and a row's `group` is a `TableHead`, `TableBody` or `TableFoot`. The fence marker of
   `safeCodeFence()` is an `Export\FenceMarker`: `safeCodeFence($content, '~')` becomes
   `safeCodeFence($content, FenceMarker::Tilde)`, and the default stays the backtick.
   A patch operation holds its value as a `PatchValue` (JSON text). `applyPatch()` and `ReversibleTreePatch` take
   only `PatchOperation` objects: read a stored patch with `PatchOperationReader::fromJson()`. Every public reader
   takes JSON text only: `(new SourcePatchReader())->read($array)` is `->fromJson($json)`,
   and `ReversibleTreePatchReader::fromArray()` is gone (use `fromJson()`); `ReversibleTreePatchReader::direction()`
   stays, as the refusal of a direction given as text (C2-T-071). `decodeTree()` and
   `validateTree()` take the annotation sidecar as `(new AnnotationRangesReader())->fromJson($json)`;
   `AnnotationRanges::check()` is gone.
   `tryRenderHtmlStreaming()` and `StreamOutcome` are gone: 0.2 has no streaming renderer, so call `render()` and
   pass the HTML on (markup-carve/carve#7842).
10. **Layout record.** `parseWithLayout()->layout` gives a `Layout\Layout` (`nodes` of `LayoutNode`, `encoding`,
    `source`, `lineEndings`, `bom`, with enums for the fixed values), and `write()`, `writeWithDiagnostics()`,
    `format()` and `formatWithDiagnostics()` take one instead of an array. Build a sidecar with
    `new Layout([new LayoutNode('/children/0', bare: false)])`; `json_encode()` and `jsonSerialize()` give the record's
    JSON as before. `validateLayout()` is gone (carve#7849): `(new Layout\LayoutReader())->fromJson($json)` reads
    stored JSON, and the write calls check the sidecar against the tree they write; both throw
    `Layout\CarveLayoutError` with `path` and `reason` for a record C2-L-058 refuses.
11. **Include resolvers.** `IncludeResolver::resolve()` takes an `IncludeRequest` (`path`, `budget`, `options` as the
    tree's `IncludeNodeOptions`, `section`, `from`) and returns an `IncludeResponse` (`text` and `id`, or a `failure`
    from `IncludeFailure`). `Includes` takes the resolver object itself, or a closure of the same shape, instead of an
    array callback. `FileResolver::forRoot()` gives a typed resolver and is its only public entry:
    `FileResolver::closure()`, the array form, is gone (it type-checked as an `Includes` closure and failed at run
    time). Replace `new Includes(FileResolver::closure($root))` with `new Includes(FileResolver::forRoot($root))`.
12. **Editor changes.** `EditorSession::update()` takes a list of `Ast\EditorChange` (`from`, `to`, `insert`) instead
    of arrays.
13. **Editor snapshots.** `EditorSession::snapshot()` and `update()` return an `Ast\EditorSnapshot` instead of an
    array: `tree` is the readonly `Document` (was the decoded `ast`), `layout` a `Layout\Layout`, `nodes` a list of
    `EditorNode` (`type` a `NodeType`, `tokens` of `EditorToken` with an `EditorTokenRole`), and `changedPaths` is
    null on revision 0. `json_encode()` gives the old JSON shape without `identity`. The path-based identity sidecar
    (`identity`, `{version, session, nodes: [{id, path}]}`) is gone: AST 3.0 carries node identity in the core `id`
    field (step 14). A host that needs stable node ids passes a `priorTree` with `id` set to
    `createEditorSession()`; the session carries those ids across `update()` (C2-A-227).
14. **AST 3.0.** Trees carry `"astVersion": "3.0"` and node identity is the core `id` field of every node class
    (`$node->id`, `withId()`), no longer `data["carve.identity"]`. `decodeTree()` and `validateTree()`
    refuse a 2.x tree and any `carve.identity` declaration; run stored trees through `migrateTree()` or
    `carve migrate-ast` once. Supply ids as `id`; `write()` and `render()` ignore them.
15. **`carve import` exit status.** A `field-unspellable` or `structure-unspellable` loss no longer fails the file:
    `carve import` writes the nearest source, prints the loss on standard error and exits 0. Only a `writer-refused`
    loss still fails. A pipeline that must fail on any loss passes `--strict-losses` (C2-T-034). `importDocument()`
    is unchanged.
16. **Enum fields.** Closed string fields of the tree are backed enums from `MarkupCarve\Carve\Ast\Enum`: `dir` is a
    `Dir`, table `align` a `TableAlign`, a comment `form` a `CommentForm`, a reference `refForm` a `RefForm`, and so
    on. Write `$node->dir === Dir::Rtl` instead of `$node->dir === 'rtl'`, or `$node->dir?->value` for the string, and
    pass cases to constructors. `TreeChange::$nodeType` and `LocatedNode::$type` are `NodeType` cases.
    `Carve::NODE_TYPES` is gone: its lists are `NodeType::BLOCK` and `NodeType::INLINE`. `Carve::SPEC_VERSION` is
    the version string instead of an array, and the pinned commit is `Carve::SPEC_COMMIT`:
    `Carve::SPEC_VERSION['commit']` becomes `Carve::SPEC_COMMIT`, and
    `in_array(NodeType::Text, Carve::NODE_TYPES['inline'], true)` becomes
    `in_array(NodeType::Text, NodeType::INLINE, true)`. `nodeId()` is gone; read `$node->id`. AST JSON is unchanged.
    The `kind` value of each `ListNodeMarkerBullet`, `ListNodeMarkerOrdered` and `MetadataValue*` variant is fixed
    by its class. Omit the old first `kind` argument when constructing one; `withKind()` is removed from these
    variants. The `kind` property and AST JSON discriminator remain unchanged.
17. **Command line flags.** The command line takes exactly the flags of `spec/data/cli.json` and the engine flags it
    lists for carve-php (C2-T-003). `carve format` is gone; use `carve fmt`. `--tree` is gone; use `carve ast`, which
    takes the same `--positions` and `--no-positions`. `carve --version` still prints `carve-php X.Y.Z`, the form
    every engine now uses (C2-T-081).
18. **Inline spoiler tree.** A `carve.spoiler` node holds the bracket content in `children`, and the standard
    renderer writes `children`; the fallback keeps a copy for a host without the renderer (C2-X-064, carve#8009).
    In 0.2.0 `children` was empty. A reference or footnote inside a spoiler now resolves on every path, from source,
    from a parsed tree and from a decoded tree, and a spoiler nested in a spoiler renders as a spoiler. A host
    renderer for `carve.spoiler` that read `fallback` reads `children` instead.
19. **Render modes.** A render mode or locale is an argument of the extension's bundle; `StandardRenderer` takes no
    arguments and only gives a catalog extension registered by name its standard renderer. `Tabs::bundle()` now
    includes the tabs renderer in `TabsMode::Css`; `Tabs::bundle()->withoutRenderers()` keeps the fallback. Renderer
    keys are the constants of `Extension\ClaimName` (`ClaimName::TABS`, `ClaimName::TOC`, ...).

    ```php
    // Before
    new Options(extensions: [Tabs::bundle()], renderers: new Renderers(['carve.tabs' => new StandardRenderer(mode: 'aria')]));
    new Options(extensions: [Name::SmartQuotes], renderers: new Renderers(['carve.smartQuotes' => new StandardRenderer(locale: 'de')]));
    // After
    new Options(extensions: [Tabs::bundle(TabsMode::Aria)]);
    new Options(extensions: [SmartQuotes::bundle('de')]);
    ```

    `CodeGroup::bundle(TabsMode::Aria)` replaces the `carve.codeGroup` mode, and
    `Citations::bundle(CitationMode::AuthorDate)` the `carve.cite` mode. The citations bundle now carries its
    transform on the `carve.cite` definition, so a plain `render()` resolves the citations as the named
    `carve.cite` with a standard renderer did; `Citations::bundle()->transforms()` is empty.
20. **Allowed losses and rule names.** `Options::$allowLosses` is a list of `Diagnostics\DiagnosticCode` cases; a
    string or a code outside the render-loss channel throws `CarveOptionError`. `rules` stays keyed by rule name,
    and an unknown name now throws `CarveOptionError` (`invalid rule <name>`) when `Options` is built instead of at
    the first lint call.

    ```php
    // Before
    new Options(allowLosses: ['destination-denied']);
    // After
    new Options(allowLosses: [DiagnosticCode::DestinationDenied]);
    ```
21. **Labels.** `labels` is an `Option\Labels` value object instead of a string map. The 15 core labels are named
    arguments (null keeps the default); extension labels go in `extensions` under their qualified name. The block
    extensions read `carve.details` and `carve.spoilerBlock` instead of `details` and `spoiler`. A misspelled core
    key or an unqualified extension key throws `CarveOptionError`, also in an option array (`--labels`).
    `RenderHost::$labels` is the same type, with the defaults filled in.

    ```php
    // Before
    new Options(labels: ['endnotes' => 'Notes', 'details' => 'More']);
    $label = $host->labels['tabsGroup'];
    // After
    new Options(labels: new Labels(endnotes: 'Notes', extensions: ['carve.details' => 'More']));
    $label = $host->labels->tabsGroup;
    ```
22. **Export targets.** `ExtensionDefinition::withExporter()` takes an `Export\ExportTarget` case (`Markdown`, `Plain`,
    `Ansi`) instead of a string, and `ExportHost::$target` is that case. The `exporters` constructor argument stays
    keyed by the target value and refuses an unknown key with `CarveOptionError`. `Carve::writeTo()` keeps a string
    target, because hosts register their own targets on a `WriterRegistry`.

    ```php
    // Before
    $definition->withExporter('markdown', $exporter);
    if ($host->target === 'ansi') { /* ... */ }
    // After
    $definition->withExporter(ExportTarget::Markdown, $exporter);
    if ($host->target === ExportTarget::Ansi) { /* ... */ }
    ```

## Source ranges, codes and the layout argument (carve#8042)

One spelling for a range of the source, as in the spec (carve 8045): `startOffset` and `endOffset`, in PHP and in
JSON. There is no alias; a sidecar or patch that still has `startByte` is refused (C2-L-009, C2-T-068).

| 0.2.0 | 0.2.1 |
| --- | --- |
| `LayoutNode::$startByte`, `$endByte`; JSON `"startByte"`, `"endByte"` | `$startOffset`, `$endOffset`; JSON `"startOffset"`, `"endOffset"` |
| `SourceEdit::$startByte`, `$endByte`; edit JSON `{startByte, endByte, replacement}` | `$startOffset`, `$endOffset`; `{startOffset, endOffset, replacement}` |
| `EditorNode` and `EditorToken` `$startByte`, `$endByte` | `$startOffset`, `$endOffset` |
| `SourcePatchDiagnostic::$startByte`, `$endByte` | `?Diagnostics\ByteRange $range`, as on `Diagnostic` |
| `Include\IncludeRange` (`IncludeDependency::$range`) | `Diagnostics\ByteRange` |
| `ContinuationStyle::MarkerLine->value` `'marker_line'` | `'marker-line'` |
| `IncludeFailure` values `'not_found'`, `'outside_root'`, `'non_text'`, `'size_exceeded'` | `'not-found'`, `'outside-root'`, `'non-text'`, `'size-exceeded'` |
| `Carve::write($tree, null, $json)` with sidecar JSON | `Carve::write($tree, null, (new LayoutReader())->fromJson($json))` |
| `CarveEngine::format($source)` | `format($source, ?Layout $layout = null)`, as `Carve::format()`; the same for `formatWithDiagnostics()` |
| `CarveEngine::decodeTree($json)`, `validateTree($tree)` | an optional `?AnnotationRanges $annotations` last, as on `Carve` |
| `labels: ['details' => ..., 'spoiler' => ...]` for the block extensions | `labels: new Labels(extensions: ['carve.details' => ..., 'carve.spoilerBlock' => ...])` (EXT-162, item 21) |

Before:

```php
$written = Carve::write($tree, null, $storedLayoutJson);
$start = $layout->nodes[0]->startByte;
$resolver = static fn (array $request): array => ['error' => 'not_found'];
```

After:

```php
use MarkupCarve\Carve\Layout\LayoutReader;

$written = Carve::write($tree, null, (new LayoutReader())->fromJson($storedLayoutJson));
$start = $layout->nodes[0]->startOffset;
$resolver = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(failure: IncludeFailure::NotFound);
```

A stored 0.2.0 sidecar or source patch is rewritten once with the two keys renamed, or produced again from the source.
The diagnostic codes (`include-not-found` and the rest) do not change.

## Extension host types (carve#8042)

These changes land with the freeze of the extension host in 0.2.1.

- **One claim form and source type.** `Extension\ClaimForm` and `Extension\ClaimSource` are gone. A matcher and a
  claim use the AST enums, and `Claim::$source` is the source record the extension node carries:

  ```php
  // Before
  new Matcher(ClaimForm::Fence, 'embed');
  $claim->form === ClaimForm::Inline;
  $claim->source->toArray();                 // ClaimSource
  $claim->divSourceOf($div, 'tab')['body'];  // array<string, string>

  // After
  use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
  use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;

  new Matcher(BlockExtensionForm::Fence, 'embed');
  $claim->form === InlineExtensionForm::Inline;
  $claim->source;                            // BlockExtensionSource|InlineExtensionSource
  $claim->divSourceOf($div, 'tab')->body;    // BlockExtensionSource
  ```

  A div, fence or leaf claim takes a `BlockExtensionForm` and carries a `BlockExtensionSource`; an inline claim
  takes `InlineExtensionForm::Inline` and carries an `InlineExtensionSource`. Pass the source straight to the node:
  `new BlockExtension(..., source: $claim->divSourceOf($div, 'tab'))`.
- **`Claim::$quotes` is a `QuoteGlyphs`.** The five-glyph array is gone: the four quotes are a `QuoteGlyphs` and the
  apostrophe is its own field. `QuoteGlyphs::toArray()` is gone too; read the properties.

  ```php
  // Before
  [$open, $close] = $claim->quotes ?? ['"', '"'];
  $apostrophe = $claim->quotes[4] ?? "'";

  // After
  $open = $claim->quotes?->openDouble ?? '"';
  $close = $claim->quotes?->closeDouble ?? '"';
  $apostrophe = $claim->apostrophe ?? "'";
  ```
- **`Transforms::defaultAttributes()` takes typed entries.** Each entry is an `Extension\DefaultAttributes` of a
  `NodeType` and the `Ast\Value\Attributes` to merge under the authored ones. The configuration name
  `default_attributes` of `Extension\Name::create()` keeps its map form and refuses an unknown node type with
  `CarveOptionError`.

  ```php
  // Before
  Transforms::defaultAttributes(['heading' => ['class' => 'h', 'data-a' => '1']]);

  // After
  use MarkupCarve\Carve\Ast\NodeType;
  use MarkupCarve\Carve\Ast\Value\Attributes;
  use MarkupCarve\Carve\Extension\DefaultAttributes;

  Transforms::defaultAttributes(
      new DefaultAttributes(NodeType::Heading, new Attributes(classes: ['h'], keyValues: [['data-a', '1']])),
  );
  ```
- **`RenderHost::blocks()` and `inlines()` refuse the wrong kind.** `blocks()` takes a `list<BlockContent>` and
  `inlines()` a `list<InlineContent>`. In 0.2.0 they dropped a node of the other kind without a word; now it throws
  `CarveOptionError` whose `path` points at the node (`/blocks/1`). Pass the nodes of the kind you mean:

  ```php
  // Before: the inline title node was dropped silently
  $host->blocks([...$node->children, $titleText]);

  // After
  new Fragment([$host->blocks($node->children), $host->inlines([$titleText])]);
  ```
- **Internal helpers left the public extension classes.** Methods that were public but marked `@internal` are now
  private or moved to internal classes, so the frozen surface no longer lists them: the render and transform methods
  of `CodeCallouts`, `CodeGroup`, `ColorSwatch`, `FencedRender`, `Glossary`, `ImgFence`, `IndexTerms`, `ListTable`,
  `MathBlock` and `Spoiler`; `Details::definition()`, `container()`, `attrs()`, `disclosure()` and
  `titledFallback()`; `FencedRender::source()` and `bareFallback()`; `ExportHost::typedMap()` (the `ExportHost`
  constructor no longer takes `texts`); `TablePreservationOptions::toArray()`; `QuoteGlyphs::toArray()` and
  `ClaimSource::fromRecord()` (see above). Register the bundles instead. `ImgFence::bundle()` takes the fence
  languages, which replaces building the definitions from `ImgFence::definition()` and `ImgFence::render()`:

  ```php
  // Before
  new Bundle([ImgFence::definition('svg')->withRenderer(new ClosureRenderer(ImgFence::render(...)))]);

  // After
  ImgFence::bundle('svg');
  ```
- **Typed AST constructors throw `Ast\CarveNodeError`.** A value outside the schema (`new Heading([], 0)`), a list
  element of the wrong kind and fields that contradict each other used to throw a bare `InvalidArgumentException`.
  They now throw `Ast\CarveNodeError`, which implements `CarveException` and still extends
  `InvalidArgumentException`, so existing catches keep working. `owner` names the refusing class and `field` the
  field (empty for the value as a whole); the message is unchanged. `NodeWalker` throws it for an undeclared
  extension slot.

  ```php
  // Before
  try { new Heading([], 0); } catch (InvalidArgumentException $e) { /* "Invalid level" */ }

  // After
  try {
      new Heading([], 0);
  } catch (CarveNodeError $e) {
      [$e->owner, $e->field]; // [Heading::class, 'level']
  }
  ```
- **`Ast\Enum\CitationMode` is `Ast\Enum\CitationForm`.** The AST field `Citation::$mode` (`AuthorInText`,
  `SuppressAuthor`) keeps its cases under the new name, so it no longer shares a short name with the render style
  `Extension\CitationMode` (`Numbered`, `AuthorDate`) that `Citations::bundle()` takes:

  ```php
  // Before
  use MarkupCarve\Carve\Ast\Enum\CitationMode;
  $citation->mode === CitationMode::AuthorInText;

  // After
  use MarkupCarve\Carve\Ast\Enum\CitationForm;
  $citation->mode === CitationForm::AuthorInText;
  ```

## New

- `carve lint --llms` writes a rule-grouped summary of the findings (C2-T-062). `-h` and `-V` are `--help` and
  `--version` on every command.

- `CarveEngine` keeps validated options for repeated calls.
- `Carve::prepareLint()` prepares one document for repeated lint runs.
- `Carve::renderView()` returns the render view as a `RenderView`; `Carve::renderDiff()` renders the difference of
  two trees.
- `Carve::parse(..., positions: false)` leaves every `pos` out of the tree.
- `Carve::mergeTree()` merges three trees, and `carve merge` three files (C2-T-065). `Carve::createSourcePatch()`,
  `applySourcePatch()` and `formatSourcePatch()` give version 2 source patches.
- `Carve::createReversibleTreePatch()`, `applyReversibleTreePatch()` and `summarizeTreeChanges()` record and undo
  tree edits.
- `Carve::assessTablePreservation()` and `renderWithTablePreservation()` report the table fields a target output loses
  (C2-T-074, C2-T-075).
- `Carve::smartTypographyTree()` returns a copy of a tree with literal Unicode punctuation in its prose text
  (C2-T-061).

### ProseMirror attribute and mark reports

`MappingEntry::declared()` and `MappingEntry::custom()` now take an `ignoredAttributes` list. Declare view-only editor attributes there; duplicate names and names also kept in `attributes` are option errors. For example, before an editor's `textStyle` mark reported its `fontSize` as an undeclared attribute. Now it can declare the omission explicitly:

```php
$entry = MappingEntry::declared(Placement::Inline, 'text-style', ['color'], ignoredAttributes: ['fontSize']);
```

`ProseMirrorToCarve::ignoredAttributes()` and `ProseMirrorTree::$ignoredAttributes` return `IgnoredAttribute` objects. Change `$finding['type']` to `$finding->nodeType` and `$finding['value']` to `$finding->value->json` (JSON text). `carveTypeFor('tableHeader')` now returns `NodeType::TableCell` instead of `'table_cell'`; `proseMirrorNames()` has `NodeType` values too. The default bridge maps Tiptap `strike` and `link` marks, and it emits each mark type only once on a text range.
