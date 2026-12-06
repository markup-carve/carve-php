# Moving from the 0.2 PHP API to the typed API

The typed API is developed on the `typed-api` integration branch. It requires PHP 8.2 or newer. The existing generic `Node` class and array option arguments are removed. A parsed tree consists of readonly classes under `MarkupCarve\Carve\Ast\Generated`; change a tree with `with...()` copies and pass typed `MarkupCarve\Carve\Generated\Options` to operations.

The everyday return values keep their 0.2 meaning: `parse()` returns a document, `render()` returns HTML, `write()` and `format()` return Carve source, and `lint()` returns diagnostics. Use the `...WithDiagnostics()` variants when the result object and all diagnostic channels are needed. JSON tree output and diagnostic codes remain the same.

The examples below use `Carve` from `MarkupCarve\Carve`, `Options` from `MarkupCarve\Carve\Generated`, and option enums from `MarkupCarve\Carve\Generated\Option`.

## Ten common call changes

### 1. Parse

```php
// Before
$document = Carve::parse($source, ['headingIds' => 'lower']);
// After
$document = Carve::parse($source, new Options(headingIds: HeadingIds::Lower));
```

Pass `positions: false` to omit every `pos` from a parsed tree while retaining its other fields and output:

```php
$document = Carve::parse($source, new Options(), positions: false);
```

### 2. Render HTML

```php
// Before
$html = Carve::render($source, ['profile' => 'article']);
// After
$html = Carve::render($source, new Options(profile: RenderProfile::Article));
```

PHP-only rendering switches live in the `PhpRender` companion, not in the normative options object:

```php
$html = Carve::render($source, new Options(), new PhpRender(xhtml: true));
```

### 3. Walk every node slot

```php
// Before: a children-only walk misses captions, footnotes, and other named slots.
foreach ($document->children ?? [] as $child) { /* ... */ }
// After: schema slot order, including named slots.
foreach ((new NodeWalker($document))->walk() as $node) { /* ... */ }
```

`NodeWalker::filter(NodeType::Heading)` and `filter(Heading::class)` select nodes by enum kind or PHP class.

### 4. Read attributes

```php
// Before
$id = $node->f['attrs']['id'] ?? null;
// After
$id = $node->attrs?->id;
```

### 5. Find headings

```php
// Before
if ($node->type === 'heading') { $level = $node->f['level']; }
// After
if ($node instanceof Heading) { $level = $node->level; }
```

### 6. Write a changed tree

```php
// Before: the old node was mutable.
$document->children[0]->f['level'] = 2;
$source = Carve::write($document);
// After: copy the heading and the path to the root.
$changed = $document->withChild(0, $heading->withLevel(2));
$source = Carve::write($changed);
```

`withChild()` validates the child's slot type and index. Other `with...()` methods preserve fields not changed by the call.

### 7. Lint

```php
// Before
$diagnostics = Carve::lint($source, ['rules' => ['unresolved-reference-link' => false]]);
// After
$diagnostics = Carve::lint($source, new Options(rules: ['unresolved-reference-link' => RuleState::Off]));
```

For repeated lint calls over one document, prepare it once:

```php
$prepared = Carve::prepareLint($source, new Options());
$diagnostics = Carve::lint($prepared);
```

### 8. Import HTML

```php
// Before
$source = Carve::importDocument($html, ['from' => 'html', 'adapter' => 'tiptap'])->source;
// After
$source = Carve::importDocument(
    $html,
    new Options(adapter: Adapter::Tiptap),
    new PhpImport(from: ImportFormat::Html),
)->source;
```

The import result retains its source, document, diagnostics, and suppressed diagnostic count. `PhpImport` also holds PHP-specific depth and foreign-format switches.

### 9. Export a tree

```php
// Before
$markdown = Carve::writeTo('markdown', $document);
// After
$markdown = Carve::writeTo('markdown', $document, new Options());
```

### 10. JSON tree round trip

```php
// Before
$json = Carve::encodeTree($document);
$document = Carve::decodeTree($json); // generic Node
// After
$json = Carve::encodeTree($document);
$document = Carve::decodeTree($json); // typed readonly Document
```

## Other changed calls

- `renderView()` returns a `RenderView` with the view's JSON in `$json`; its transient fields, such as a snippet copy's `origin`, are no interchange fields, so the view is not a `Document`.
- `decodeTree()` and `validateTree()` take `Options` (only `extensions` is read) and the annotation-range sidecar as a separate argument. `validateTree()` takes a `Document` or the tree's JSON text.
- `applyPatch($tree, $patch, $fingerprint, $options)` takes the fingerprint as its own argument.
- `headingId($text, HeadingIds::Lower)` takes the mode as an enum; `migrateTree($json, $source)` takes JSON text and the optional original source.
- `positionOf()` takes an integer offset.
- `tableGrid()` returns the readonly rows and cells of a `Table`.
- The exporters take `export(Document, ?Options)`; ANSI colors are a constructor switch: `new AnsiExporter(useColors: false)`.
- An `OutputWriter` implements `write(Document $tree, ?Options $options = null): string`.
- `ProseMirrorRenderer` takes `($mapping, $urlPolicy)` and renders a `Document`; `ProseMirrorToCarve` takes `($mapping)` and its `convert()` takes `Options`.
- `Options(extensions: ...)` accepts bundles (`ExtensionProvider`) as well as single registrations.
- Extension callbacks receive readonly nodes, typed or untyped: a renderer `(BlockExtension $node, RenderHost $host)`, an exporter, a document transform `(Document $view): Document` and the `codeBlockRenderer` option. A transform may return a readonly node; it reads the claimed node with `Claim::typedNode()`, and the claimed nodes it keeps retain their source positions. A document transform that returns nodes of the view it received keeps their snippet and layout facts. The `RenderHost` helpers take the readonly nodes the callback received.

## Diagnostics and errors

Use `parseWithDiagnostics()`, `renderWithDiagnostics()`, `writeWithDiagnostics()`, and `formatWithDiagnostics()` when you need the typed result object and diagnostic channels. Ordinary calls retain the direct values shown above. Option refusal throws `OptionError`; invalid patches throw `PatchError` with the failing tree path in `$path` instead of `$pointer`. A region-mode refusal is an `OptionError` like other option refusals.

Existing diagnostic code strings and AST JSON fields are stable. The typed node classes expose those fields as named properties. The public `NodeWalker` visits normative slots, while readonly `with...()` methods make edits without changing a tree a caller may still hold.
