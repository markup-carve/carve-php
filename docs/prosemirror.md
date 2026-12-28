# ProseMirror / Tiptap bridge

Carve to a ProseMirror document and back, in PHP, without a Node runtime.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;

$source = "# Notes\n\nSome *bold* text.\n";

$json = (new ProseMirrorRenderer())->renderJson(Carve::parse($source)); // editor.commands.setContent(JSON.parse(json))

$back = (new ProseMirrorToCarve())->convert($json);                    // editor.getJSON(), as JSON or decoded
assert($back === Carve::format($source));
```

The pair lets a PHP application edit documents in a Tiptap editor in the browser and store, render or convert them
on the server: in queue workers, CLI commands and request handlers where no Node runtime exists.

## The schema

The bridge writes and reads the schema of the Carve 0.2 Tiptap kit in
[carve-grammars](https://github.com/markup-carve/carve-grammars) (`tiptap/tree.js`, editor extensions in
`tiptap/extensions.js`). It is a port of that file, function for function, so a document the browser kit loads and one
this bridge renders are the same JSON, and either side reads what the other saved.

- Each ProseMirror node and mark keeps the tree fields the editor does not own in a `carve` attribute. Attributes,
  list markers, table sections, footnote keys and the rest travel there, so the way back rebuilds each node exactly.
- Inline containers become marks (`bold`, `italic`, `link`, `carveSpan`, ...) carrying an instance id and depth, so
  two abutting spans stay apart and nesting order holds.
- A node the editor content model cannot hold becomes an atom, `carveBlock` or `carveInline`, carrying the whole node.
  Nothing is dropped: `ProseMirrorToCarve::toTree()` of a rendered document gives the tree back.
- Keys of `carve` that start with `$` are the kit's own bookkeeping. No tree field starts with `$`.
- A `soft_break`, the line end inside a wrapped paragraph, is the inline leaf `carveSoftBreak`. The kit renders it
  as `<span data-carve-soft-break> </span>`, so the editor shows a space and the cursor passes it as one character,
  and the way back saves it as `soft_break`. Copy and paste inside the editor keeps it. Plain text pasted from outside
  is lossy: its line ends arrive as spaces, so the pasted paragraph saves as one line.

The text of comments, raw blocks and frontmatter is read from the node's `value` attribute or, without one, from its
text content. The image or display formula of a figure may stand in a `carveMedia` node or in a `paragraph`. The
renderer writes text content and `paragraph`, which every 0.2 kit loads.

A ProseMirror node or mark with no Carve node, such as a mark an application extension added, is an error
(`InvalidArgumentException`), not a skip, unless the `mapping` option gives it one. See
[Application nodes](#application-nodes).

`tests/fixtures/prosemirror/kit-wire.json` holds what `tree.js` produces at the commit named in its `_provenance`,
for one input per node and mark type, and `KitWireTest` checks both directions against it. Refresh it when the kit
changes, and bump the commit.

## Editor documents

Content the editor makes carries no `carve` attribute and gets the Carve defaults: a new list is tight with `-` or `.`
markers, and a new table row lands in the section of the row before it.

Saving drops paragraphs, headings, footnotes, list items, captions and definition entries that an edit left empty.
If you delete a definition term, its descriptions become ordinary blocks. A quote or list around a footnote or
reference definition moves the definition just after the enclosing block. Opening frontmatter returns to the
start of the document. Links and images keep their destinations if you delete their definitions, and abbreviations
become plain text.

The bridge trims indentation at line starts, closes line comments before following text and joins adjacent code
spans when they can share one pair of backticks. A paragraph containing only an image or display formula gets
its role in the saved tree. When an edit splits a node, only the first fragment keeps its ID.

On load, `$empty` and `$loose` distinguish existing empty blocks and unusual content from new edits. This lets
the bridge preserve trees that have no exact Carve spelling. `$placed` keeps a line comment after a list in
place. Adding a second line turns it into a block comment. In CSV and TSV tables, `$data` holds the format
(`csv` or `tsv`). It preserves spaces and tabs at cell edges, and the table is saved in that format while it can
be. If an edit such as making a header bold rules out both formats, the bridge trims single-line cells as it
does in pipe tables. Plain multiline CSV and TSV cells stay editable.

A moved definition keeps its editor pointer and its original top-level index, if it had one. A separator
comment inserted during save has no editor pointer.

```php
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;

$doc = ['type' => 'doc', 'content' => [
    ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Title']]],
    ['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'bold']]],
    ]],
]];
assert((new ProseMirrorToCarve())->convert($doc) === "== Title\n\n*bold*\n");
$written = (new ProseMirrorToCarve())->convertWithDiagnostics($doc);
assert($written->source === "== Title\n\n*bold*\n" && $written->diagnostics === []);
```

`convert()` writes with `Carve::write()` and takes its options. It throws `CarveWriteError` with
`structure-unspellable` when the tree cannot be spelled without loss, for example a table cell with two paragraphs.
`convertWithDiagnostics()` takes the same input and options and returns a `WriteResult` with the nearest source and
writer diagnostics instead of throwing on a writer loss. Its `source` and `diagnostics` fields are shown above.

`toTree()` returns the tree as a `Document`. It throws `CarveTreeError` when a host `mapping` gives a tree the reader
refuses; `convert()` still writes such a tree with what it cannot spell reported. `toTreeWithOrigins()` returns a
`ProseMirrorTree` that also says, for each top-level block, which loaded block it came from (`null` for a block the
editor added), and gives the `pointers` of [Editor positions for findings](#editor-positions-for-findings).

## Application nodes

Pass the same typed mapping table to `new ProseMirrorToCarve($mapping)` and `new ProseMirrorRenderer($mapping)`.
The PHP table has `nodes` and `marks` maps whose values are `MappingEntry` objects. An array entry, the 0.2.0
`['mapping' => $mapping]` wrapper, or an unknown top-level key throws `CarveOptionError` at construction.
The browser Tiptap kit uses its own JavaScript mapping objects; it does not read PHP `MappingEntry` objects.

A placeholder token (an inline atom) and a `textStyle` mark with a color, saved and loaded:

```php
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;

$mapping = [
    'nodes' => ['placeholderToken' => MappingEntry::declared(Placement::Inline, 'placeholder', ['name'])],
    'marks' => ['textStyle' => MappingEntry::declared(Placement::Inline, 'text-style', ['color'])],
];
$doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
    ['type' => 'text', 'text' => 'Dear '],
    ['type' => 'placeholderToken', 'attrs' => ['name' => 'first']],
    ['type' => 'text', 'text' => ', '],
    ['type' => 'text', 'text' => 'red', 'marks' => [['type' => 'textStyle', 'attrs' => ['color' => '#f00']]]],
]]]];

$source = (new ProseMirrorToCarve($mapping))->convert($doc);
assert($source === "Dear []{.placeholder name=first}, [red]{.text-style color=#f00}\n");

$loaded = (new ProseMirrorRenderer($mapping))->renderSource($source);
assert($loaded['content'][0]['content'][3]['marks'][0]['attrs']['carve'] === ['$id' => 1, '$depth' => 0]);
assert((new ProseMirrorToCarve($mapping))->convert($loaded) === $source);
```

A declared entry takes:

- `as`: `span` (inline) or `div` (block). A mark is always a `span` around the text it covers.
- `class`: the one class that names the type in Carve.
- `attributes`: the ProseMirror attributes to keep, each as a key/value pair: a string as it is, any other value as
  JSON. On load the value is a string. The list cannot contain `id` or `class` in any letter case because Carve folds
  those names into its node id or classes (C2-A-034). Use the closure route below with `data-id` for a host id.
- `ignoredAttributes`: editor attribute names intentionally excluded from Carve, such as a view-only color. The declaration is checked for duplicate names and for overlap with `attributes`. Undeclared attributes are still reported as ignored.
- `content`: `true` for a node with content (inlines in a span, blocks in a div). Without it the node is an atom.
- `marks`: `true` to give a mapped inline atom the surrounding source marks. An atom has no inherited marks by
  default, as in 0.1. A `fromTree` closure can instead return its own `marks` field; the loader preserves it.
- `carve`: for nodes, `true` when the editor's node type has a `carve` attribute (`addAttributes: () => ({ carve: { default:
  null, rendered: false } })`). The renderer then records a top-level node's place in the loaded document, so
  `toTreeWithOrigins()` reports its origin and the kit's `serializeToCarve(..., { source })` keeps its text after an
  edit elsewhere. Without it the node has no `carve` attribute, which ProseMirror's schema check would reject, and
  a top-level host node counts as new. A callback entry takes `carve` too. For marks, the flag is accepted and ignored:
  every mapped host mark records `$id` and `$depth` on load. `CarveKit` registers the `carve` schema attribute on
  mapped marks, including third-party marks. A mark's saved identity combines its `$id` with editor-owned attributes,
  so changing part of a link or styled span keeps the edit. Older JSON without metadata uses the lowest free depth
  from the marks already open, then records metadata when loaded again; its first save may rewrite mark nesting.
  A declared mark cannot list `carve` among its owned attributes because that key holds the source metadata.
  A callback mark's `fromTree` result cannot use a scalar `carve` attribute for the same reason. An object-valued
  `carve` attribute retains its application fields beside `$id` and `$depth`; changes to those fields split a mark.
  A callback's object-valued `attrs` stays an object on load, so its `toTree` callback can continue to read object properties.
  Attributes listed in `ignoredAttributes` do not affect a mark's identity on save.

Only a span or div of exactly that shape loads back as the application type: the one class, the listed keys and
nothing else. Any other span or div stays a kit node, so nothing it carries is lost. `ignoredAttributes()` lists an
attribute of a declared node that its entry does not keep. Each finding is an `IgnoredAttribute` with a JSON `value`.

For other shapes, use `MappingEntry::custom(toTree: ..., fromTree: ...)`. `toTree` gets the ProseMirror JSON node and
helpers (`position`, `blocks`, and `inlines`) and returns a typed `Ast\BlockContent` or `Ast\InlineContent` node.
The child helpers also return typed nodes. `fromTree` receives that typed node and helpers that render its typed
children to ProseMirror JSON; it returns a ProseMirror JSON node, or null when the type is not its own. For a mark,
`toTree` returns a typed inline container and `fromTree` receives one. Each class uses its own half:
`ProseMirrorToCarve` calls `toTree` and throws without it, `ProseMirrorRenderer` calls `fromTree` and without it
loads the tree node as a kit node. A type that is neither in the kit nor in `mapping` still throws.

For example, a host mention can save as a typed span and load back as the editor's mention JSON:

```php
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;

$mapping = ['nodes' => ['hostMention' => MappingEntry::custom(
    toTree: static fn (array $pm): Span => new Span(
        [new Text($pm['attrs']['label'])],
        new Attributes(classes: ['host-mention'], keyValues: [['data-id', $pm['attrs']['id']]]),
    ),
    fromTree: static fn (Node $node): ?array => $node instanceof Span
        && ($node->attrs?->classes[0] ?? null) === 'host-mention'
            ? ['type' => 'hostMention', 'attrs' => [
                'id' => $node->attrs->keyValues[0][1],
                'label' => $node->children[0]->value,
            ]] : null,
)]];
$doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
    ['type' => 'text', 'text' => 'Hi '],
    ['type' => 'hostMention', 'attrs' => ['id' => '7', 'label' => 'Ann']],
]]]];
$source = (new ProseMirrorToCarve($mapping))->convert($doc);
assert($source === "Hi [Ann]{.host-mention data-id=7}\n");
$loaded = (new ProseMirrorRenderer($mapping))->renderSource($source);
assert($loaded['content'][0]['content'][1] === $doc['content'][0]['content'][1]);
```

To find out which names the kit reads, `ProseMirrorToCarve::carveTypeFor($name)` gives the Carve `NodeType` of a
node or mark name (`'tableHeader'` gives `NodeType::TableCell`), or null for a name the kit does not map. `proseMirrorNames()`
lists them all. `carveBlock` and `carveInline` give null, since they carry a node of any type.

## Editor positions for findings

A lint or export finding carries the tree path of its node (`Diagnostic::$path`). After `toTree()` or `convert()`,
`pointerFor($path)` gives the JSON pointer of the ProseMirror node or mark that tree node came from, which the editor
turns into a position to mark:

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;

$doc = ['type' => 'doc', 'content' => [
    ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Title']]],
    ['type' => 'heading', 'attrs' => ['level' => 3], 'content' => [['type' => 'text', 'text' => 'Too deep']]],
]];
$bridge = new ProseMirrorToCarve();
[$finding] = Carve::lint($bridge->convert($doc));
assert($finding->code->value === 'heading-level-skip' && $finding->path === '/children/1');
assert($bridge->pointerFor($finding->path) === '/content/1');
```

A tree node with no ProseMirror node of its own (a span mark cell, a table section, the content of a `carveBlock`)
gets the pointer of its nearest ancestor that has one. An inline container made from a mark points at that mark on
the first text it covers (`/content/0/content/3/marks/0`). `toTreeWithOrigins()->pointers` has the whole map, tree
path => pointer; the kit returns the same map from `proseMirrorToTreeWithOrigins()` and resolves a path with
`proseMirrorPointer(pointers, path)`.

## Content from a stock Tiptap editor

The way back also reads what a Tiptap setup without the kit's own content makes:

- A cell's `colspan` and `rowspan` attributes are the Carve spans: the cell's counts and the `<` and `^` marks of the
  cells it covers. On load the counts go to those attributes, so the editor shows the merged cell. A row span stops
  at the end of its table group, and a cell that spans rows and columns keeps only its columns, since a `^` below a
  cell of more than one column joins nothing.
- A `colspan` above 1,000 is written as 1,000 columns: `convertWithDiagnostics()` reports `field-unspellable` at the
  `colspan` in the tree, and `convert()` throws `CarveWriteError` (C2-W-145). A cell loaded with more `<` cells keeps them
  until a cell or row is added to its table or a span is changed. With such a count, the tree of the table has counts
  and no `<` or `^` cells; the writer adds them.
- A short row of a loaded table gets at most 1,000 padding cells, and the last one covers the rest. A text typed into it
  is one cell.
- In a table without a head, the leading rows whose cells are all `tableHeader` are the head, as they are when the
  written source is parsed.
- A block-level `image` (Tiptap's Image default) is an image paragraph, the tree of `![alt](src)`.
- A Mention extension's `mention` node is the mention its `id` names, or its `label` when there is no `id`:
  `{"type": "mention", "attrs": {"id": "alice"}}` saves as `@alice`. A name that `@name` does not read back as one
  mention is written as text, `\@Lea Thompson`. A different `label` beside the `id` is listed by
  `ignoredAttributes()`, and a node with neither is left out.
- Text and other inline nodes directly in a cell, as older editors saved them, are the cell's paragraph.

Documents saved by the 0.1 kit also load for its inline nodes: `carveMention` and `carveTag` as above (`#name` for a
tag), and `carveLiteral` and `carveCommentInline` with their text as child content or in the older `content`
attribute.

`ignoredAttributes()` lists typed `IgnoredAttribute` records for every attribute the last save did not read, with the JSON pointer of its node or mark. `toTreeWithOrigins()` also includes these records in its `ignoredAttributes` field.
Examples are the `textAlign` of a TextAlign extension, a link's `target` and the `colwidth` of a resized column. Null
values and the defaults the kit's Link gives every link are not listed. A host that must not lose editor state can
refuse the save:

```php
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;

$doc = ['type' => 'doc', 'content' => [
    ['type' => 'paragraph', 'attrs' => ['textAlign' => 'center'], 'content' => [['type' => 'text', 'text' => 'x']]],
]];
$bridge = new ProseMirrorToCarve();
$source = $bridge->convert($doc);
assert($bridge->ignoredAttributes()[0]->path === '/content/0');
assert($bridge->ignoredAttributes()[0]->nodeType === 'paragraph');
assert($bridge->ignoredAttributes()[0]->attribute === 'textAlign');
assert($bridge->ignoredAttributes()[0]->value->json === '"center"');
```

The `Document` of `toTree()` goes to `Carve::render()` and to the Markdown, plain text and ANSI exporters as it is.

## Whitespace in destinations

A Carve destination holds no whitespace. A save removes spaces, tabs and line feeds at the edges of a link's `href` and an
image's `src` and percent-encodes them elsewhere, so a link to `my page.html` saves as `[text](my%20page.html)`. `toTree()`
gives the encoded destination too.

## Destinations the editor would resolve

The editor renders a link mark's `href` and an image's `src` into the page. A destination the URL policy denies
(`javascript:`, `data:` and the rest of the default deny list, or the host's `urlPolicy`) is `null` there and kept in
`carve`, so the editor never resolves it and the round trip still gives the same tree. `blanked()` lists the
destinations of the last `render()`:

```php
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;

$renderer = new ProseMirrorRenderer(urlPolicy: new UrlPolicy(allow: ['https']));
$renderer->renderSource('[ok](https://a.example) [no](javascript:alert(1))');
assert($renderer->blanked() === ['javascript:alert(1)']);
```

Every other field lives in the `carve` attribute, which the kit stores as data (`data-carve`) and never turns into
a live URL or HTML attribute.

## Fidelity

`RoundTripTest` checks Carve to ProseMirror JSON and back on every conformance input of the pinned spec and on 1,000
documents generated from them (nested in quotes and list items): the tree comes back the same, and `convert()` writes
the same source as `Carve::write()` of the parsed tree. `EditorDocumentsTest` does the same for every Carve input of
the 0.1 bridge tests.

## Moving from the 0.1 bridge

The class names are the same; the schema and the calls changed. See the ProseMirror section of
[the 0.1 migration guide](migration-0.1.md).
