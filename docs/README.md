# Carve 0.2 for PHP: library guide

carve-php (`markup-carve/carve-php`) implements Carve 0.2 under the namespace `MarkupCarve\Carve`. Its one entry point is the static class `MarkupCarve\Carve\Carve`; every class it names in a
signature is listed in the [API reference](api.md). Everything else under `MarkupCarve\Carve` is internal. Hosts
moving from 0.2.0 start with the [migration guide](migration.md); hosts moving from 0.1 read the [0.1 guide](migration-0.1.md) first.

PHP 8.2 or later with `ext-ctype` and `ext-mbstring`. HTML import needs `ext-dom`.

Each example below runs in the test suite (`tests/PublicApi/DocsExamplesTest.php`).

## Render and parse

A host can build a readonly document from blocks without supplying an AST version. The `Document` constructor
defaults to the engine's current version and still validates a version supplied explicitly:

```php
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;

$document = new Document([new Paragraph([new Text('Hello')])]);
```

`render()` takes Carve source or a tree. Options are one readonly `Options` object, validated against the option
table of the specification when it is built; a bad value throws `CarveOptionError`.

```php
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;

$options = new Options(sections: false);
$html = Carve::render("# Title\n\nSome *strong* text.\n", $options);
assert($html === "<h1 id=\"Title\">Title</h1>\n<p>Some <strong>strong</strong> text.</p>");

$tree = Carve::parse("# Title\n");
assert($tree->children[0] instanceof Heading && $tree->children[0]->level === 1);
assert(Carve::render($tree, $options) === '<h1 id="Title">Title</h1>');
```

## Diagnostics

The `...WithDiagnostics` calls return the result and a list of `Diagnostic` entries (`code`, `severity`, `channel`,
`message`, `path`, `range`, a `ByteRange` or null, `file`; optional `includedBy` is a list of `IncludeSite` objects
from the outermost include inward). `severity` is a `Severity` enum and `channel` a `Channel` enum; `knownCode()`
gives the `DiagnosticCode` of a catalog code, and `json_encode()` gives the JSON shape.

```php
use MarkupCarve\Carve\Carve;

$result = Carve::renderWithDiagnostics('{{ part.crv }}');
assert($result->codes() === ['include-no-resolver', 'include-unresolved']);

$findings = Carve::lint("{#a}\nx\n\n{#a}\ny\n");
assert($findings[0]->code->value === 'duplicate-id');
```

## Errors

Every error a call throws implements `MarkupCarve\Carve\CarveException`. The errors carry the fields and reason
codes of the spec error table (`data/errors.json`, C2-T-006, C2-T-080); the message is engine text, so a host
branches on the class and its fields, never on the message.

| Error | Fields |
|---|---|
| `CarveInputError` | `profile` (`RenderProfile`), `limit` (bytes) |
| `CarveOptionError` | `option`, `path`, `reason` (`OptionErrorReason`) |
| `CarveRenderError`, `Writer\CarveWriteError` | `diagnostics` |
| `Export\CarveExportError` | `diagnostics`, `suppressedDiagnostics` |
| `Json\CarveTreeError` | `path`, `reason` (`Json\TreeErrorReason`) |
| `Json\CarvePatchError` | `path`, `reason` (`Json\PatchErrorReason`) |
| `Layout\CarveLayoutError` | `path`, `reason` (`Layout\LayoutErrorReason`) |
| `Merge\CarveMergeError` | `reason` (`Merge\MergeErrorReason`) |
| `SourcePatch\CarveSourcePatchError` | `path`, `reason` (`SourcePatch\SourcePatchErrorReason`) |
| `ReversiblePatch\CarveReversiblePatchError` | `path`, `reason` (`ReversiblePatch\ReversiblePatchReason`) |
| `Preservation\CarvePreservationError` | `report` |
| `Import\ImportInputError` | `from` (`ImportFormat`), `reason` (`Import\ImportInputReason`) |
| `Import\ImportLimitError` | `from`, `option` (`Import\ImportLimitOption`), `limit` |

`path` is an RFC 6901 pointer, empty for the whole value. Each `reason` is a backed enum whose values are the codes
of the table. A later contract version may add a code, so a `match` on a reason keeps a default arm.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\CarveOptionError;

try {
    Carve::render('a', new Options(headingShift: -1));
} catch (CarveException $e) {
    assert($e instanceof CarveOptionError);
    // $e->option === 'headingShift', $e->path === '/headingShift', $e->reason === OptionErrorReason::InvalidValue
}
```

## Format, write and import

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;

assert(Carve::format("a  \nb\n") === "a\nb\n");
assert(Carve::write(Carve::parse("Some *x*\n")) === "Some *x*\n");
assert(Carve::importDocument('<p>Hi <em>there</em></p>')->source === "Hi /there/\n");
assert(Carve::importDocument("# Hello *world*\n", null, new PhpImport(ImportFormat::Gfm))->source === "= Hello /world/\n");
assert(Carve::importDocument("_hi_ *there*\n", null, new PhpImport(ImportFormat::Djot))->source === "/hi/ *there*\n");
```

Markdown (`markdown`, CommonMark 0.31), GFM (`gfm`) and Djot (`djot`) are imported through the HTML importer, as in
carve-js: `league/commonmark` or `php-collective/djot` renders HTML and the HTML importer reads it, so every format
follows the same tree rules. Both libraries are optional Composer suggestions: install `league/commonmark` for
`markdown` and `gfm`, `php-collective/djot` for `djot`. A format whose library is missing throws `ImportInputError`
with the `composer require` command, and HTML import keeps working. The step in between keeps what the library HTML cannot carry: raw HTML and Djot raw
content stay raw nodes, a tight list stays tight when an item holds a second block, Markdown frontmatter (YAML or
TOML), container directives (`:::note[Title]`) and GitHub alerts (`> [!NOTE]`) become
frontmatter, admonitions and divs, and a Djot list keeps a start of `0`. Dollar math (`$x$` or a `$$` block) is
literal by default for Markdown and GFM; pass `new PhpImport(ImportFormat::Gfm, math: true)` (or `ImportFormat::Markdown`) to import it as math.
The command-line equivalent is `carve import --from gfm --math`. Generated Djot heading ids are left to the Carve
renderer. Known losses of the 0.2 language: a loose list of one item is tight, an empty heading is dropped
(reported as `import-structure-repaired`, or `structure-unspellable` at the root of a Djot document), a Djot list delimiter `(1)` becomes `.` (reported as
`import-element-mapped`), Djot reference links become inline links, a code fence keeps only its language, and Djot
smart punctuation keeps its glyph. A finding names its byte range in the input where the importer can locate it.

A GFM table row with more cells than its header drops the rest and reports `import-structure-repaired` (C2-T-085), often
because of a bare `|` in a code span. It is the one loss for which a GFM `importDocument()` with `strictLosses` throws
`CarveRenderError`; other losses stay in `diagnostics` with the severity `error`.

`Carve::importDocument($bbcode, null, new PhpImport(ImportFormat::Bbcode))` imports BBCode (C2-T-076 to C2-T-079) with no extra
package. Tags pair by name, case-insensitive; an unclosed tag or a stray closer stays literal text, and the content
of `[code]`, `[c]`, `[icode]` and `[noparse]` is never read as tags. `[color]`, `[size]` and `[font]` keep their
content and report `import-attribute-dropped`, as does a quote field the `name (date) #id` caption leaves out; these
findings carry the byte range of the tag in the input. An unknown tag keeps its content and reports
`import-element-mapped`. Every list is tight, as in 0.1. Inputs over 262,144 bytes throw
`Import\ImportInputError` with `reason` `ImportInputReason::InputTooLong`. Only the loss options (`strictLosses`, `allowLosses`, `maxLosses`) apply; the
HTML and Markdown options are refused. The command line is `carve import --from bbcode FILE`.

A GFM import also returns one `import-assessment` entry for each source construct, as the 0.1 Markdown importer's
fidelity report did: its `foreignType` (the micromark name, such as `paragraph`, `atxHeading` or `link`),
`sourceLine`, `fidelity` (a `Fidelity` case: `Preserved`, `Normalized`, `Degraded` or `Dropped`), `severity`
(`Severity::Info`) and `confidence` (`Confidence::Exact` or `Confidence::Inferred`). These entries come before the losses. They are no losses: `maxLosses`, `allowLosses` and
`strictLosses` leave them alone, the command line does not print them or write them to `--report-losses`, and a
directory import lists them in `migration-report.json` without putting the file under review.

A Markdown or GFM import refuses with `Import\ImportInputError` (`import-input-invalid` on the command line) when one
inline block (a paragraph across all its lines, a heading or a table row) holds more than 16,384 inline candidate
positions, the places an inline parser of `league/commonmark` could start: brackets, `*`, `_`, a backtick, a
backslash, `$`, `~`, an autolink, an entity, a tag or a line break between two lines. `league/commonmark` keeps up to
about 0.9 KB for each one, so without the limit one long paragraph of punctuation passes a 128 MB `memory_limit`; at the
limit it stays under about 40 MB. Code blocks do not count, and each block counts on its own.

## Tree JSON

`encodeTree()` gives the bare tree, `encodeEnvelope()` the envelope for storage, and `decodeTree()` reads either one
back, refusing a tree the reader checks refuse with `Json\CarveTreeError`. Reading an envelope appends the extension
declarations its root lacks to the root `extensions` (C2-A-013), so the decoded tree is valid on its own.

```php
use MarkupCarve\Carve\Carve;

$json = Carve::encodeEnvelope(Carve::parse("a\n"));
Carve::validateTree($json);
$tree = Carve::decodeTree($json);
assert(Carve::render($tree) === '<p>a</p>');
```

Trees are AST contract 3.0 (`"astVersion": "3.0"`). Any node may carry a host `id`, a nonempty string unique in
its tree (C2-A-224, C2-A-225); no parse creates one, an editor session carries it to the matched node (C2-A-227),
and the HTML renderer and the Carve writer ignore it (C2-A-228). It is not the authored `attrs.id`. The reader
refuses a tree of another major version and any `carve.identity` declaration. `migrateTree()` upgrades a 2.x tree:
a version 1 `data["carve.identity"].id` moves to `id`, the declarations go, and a value under another version is
dropped with a `migration-loss` entry (C2-A-229). A 3.0 tree comes back unchanged (C2-A-230).

```php
use MarkupCarve\Carve\Carve;

$stored = '{"type":"document","astVersion":"2.0","extensions":[{"name":"carve.identity","version":"1",'
    . '"required":false,"slots":[]}],"children":[{"type":"paragraph","data":{"carve.identity":{"id":"p-17"}},'
    . '"children":[{"type":"text","value":"First."}]}]}';
$tree = Carve::migrateTree($stored)->tree;
assert($tree->children[0]->id === 'p-17');
```

Both calls take an `annotations` argument, the annotation-range sidecar `{ranges}` of C2-A-214 as a
`Json\AnnotationRanges` record. Each `AnnotationRange` has `id`, `start` and `end` (`AnnotationEndpoint`: a node
pointer and a UTF-8 byte offset), and may carry `data` whose keys are qualified names declared on the tree's root or
envelope (C2-A-029). `AnnotationRangesReader::fromJson()` reads stored sidecar JSON and `json_encode()` writes it back. The
reader checks the sidecar against the tree and leaves it unchanged.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\AnnotationRangesReader;

$ranges = (new AnnotationRangesReader())->fromJson('{"ranges":[{"id":"note","start":{"path":"/children/0/children/0","offset":0},'
    . '"end":{"path":"/children/0/children/0","offset":1}}]}');
Carve::validateTree(Carve::parse("ab\n", positions: false), annotations: $ranges);
```

### Smart typography on an editor tree (staged)

Text typed in an editor reaches the tree as literal text, so parse-time smart typography never sees it.
`CarveEngine::smartTypographyTree()` (C2-T-061, staged) returns a fresh tree whose prose text nodes carry literal quote, dash and
ellipsis glyphs for a locale (`en` by default, then the language of the locale, as `SmartQuotes::bundle()` picks it).
The caller's tree stays unchanged. Code, raw content, math, autolinks, URLs, link destinations and attributes keep
their text, and `45 kW` stays as typed. The writer and every export then read the glyphs, even with
`smartTypography` off.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveEngine;

$tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":'
    . '[{"type":"text","value":"\\"Hallo\\" -- sagte er..."}]}]}');
$typed = (new CarveEngine())->smartTypographyTree($tree, 'de');
assert(Carve::write($typed) === "„Hallo“ – sagte er…\n");
```

## Building trees

A host that generates documents builds the common shapes with an `Ast\TreeBuilder` (C2-T-082), the same builders carve-js and
carve-rs offer. They return ordinary typed nodes; a string stands for a text node in inline children and for a paragraph
in a list item.

```php
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\TreeBuilder;
use MarkupCarve\Carve\Carve;

$b = new TreeBuilder();
$tree = new Document([
    $b->heading(1, 'Report'),
    $b->paragraph(['Totals for ', $b->strong('November'), ', see ', $b->link('https://example.com/r', 'details'), '.']),
    $b->bulletList([$b->listItem('Revenue up'), $b->listItem('Costs flat')]),
    $b->table([['Region', 'Sales'], ['North', '12']], header: true),
]);
assert(Carve::write($tree) === "= Report\n\nTotals for *November*, see [details](https://example.com/r).\n\n"
    . "- Revenue up\n- Costs flat\n\n|= Region |= Sales |\n| North | 12 |\n");
```

## Includes

Pass a resolver in the `includes` option: `Include\FileResolver::forRoot()` reads files under an absolute root
(C2-N-012). Its `allowAbsolute` argument defaults to `true`; set it to `false` to reject absolute include paths
before reading. Or implement `Include\IncludeResolver` to read from anywhere else: it gets an `IncludeRequest`
(`path`, `options`, `section`, `from`, `budget`) and returns an `IncludeResponse` with the text and a stable file id,
or with an `IncludeFailure`. A closure of the same shape works too. Without a resolver an include stays unexpanded
and is reported.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;

$resolver = new class implements IncludeResolver {
    public function resolve(IncludeRequest $request): IncludeResponse
    {
        return new IncludeResponse("Included *text*.\n", 'db:' . $request->path);
    }
};
$options = new Options(includes: new Includes($resolver));
assert(Carve::render('{{ intro.crv }}', $options) === '<p>Included <strong>text</strong>.</p>');
assert(Carve::includeDependencies('{{ intro.crv }}', $options)[0]->file === 'db:intro.crv');
```

`Includes` also takes limits a host can lower and not raise: `depth` (16 levels), `bytes` (8,388,608 bytes of included
text) and `count` (1,000 includes per expansion, refused ones too). Past `bytes` or `count` an include stays unexpanded
and reports `include-budget`.

## Exports: Markdown, plain text and ANSI

`Export\MarkdownExporter`, `Export\PlainTextExporter` and `Export\AnsiExporter` write a tree as Markdown (CommonMark
with the GFM tables, task lists, strikethrough and footnotes), as plain text, or as text styled with ANSI escape
sequences for a terminal. Each `export($tree, $options)` returns an `Export\ExportResult`: the text in `output` and the
losses of the run in `diagnostics`. The tree is not changed. The behavior follows the carve-js exports
(`docs/export.md` in carve-js).

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;

$tree = Carve::parse("= Notes\n\nSee *this* and </#Notes>.\n");
assert((new MarkdownExporter())->export($tree)->output === "# Notes\n\nSee **this** and [Notes](#notes).\n");
assert((new PlainTextExporter())->export($tree)->output === "Notes\n\nSee this and Notes.\n");
assert(str_contains((new AnsiExporter())->export($tree)->output, "\e[1mthis\e[0m"));
assert((new MarkdownExporter())->export(Carve::parse("::: x\nz\n:::\n"))->codes() === ['markdown-container-flattened']);
```

Options: `smartTypography` (default `true`: the glyph of smart punctuation; `false`: the characters as typed),
`strictLosses` (throw `Export\CarveExportError` with the `diagnostics` instead of returning a result that lost
something) and `urlPolicy` (`new UrlPolicy(deny: [...])` or `new UrlPolicy(allow: [...])`; a denied destination is written empty and
reported). `extensions` accepts the same registrations and bundles as `parse`. A registration can use
`withExporter(ExportTarget::Markdown, $callback)`, `ExportTarget::Plain` or `ExportTarget::Ansi` (the
`Export\ExportTarget` enum). The callback receives the resolved readonly extension node and an `Export\ExportHost`;
`$host->target` is the `ExportTarget` being written and `$host->fallback()` writes the node's core fallback through that target. An object implementing
`Extension\NodeExporter` (`export(Node $node, ExportHost $host): string`) works in place of the closure. Its returned text replaces
the fallback for that target. A target without a callback still writes the core fallback. An unknown option
throws `CarveOptionError`.

`profile` (`full`, `article`, `comment`, or `minimal`) applies the same degradation policy to Markdown, plain text, and ANSI export.
For ANSI, `new AnsiExporter(useColors: false)` retains terminal layout without SGR codes:

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;

$tree = Carve::parse("= Notes\n\nSee *this* and </#Notes>.\n");
$plainLayout = (new AnsiExporter(useColors: false))->export($tree)->output;
$colored = Carve::writeTo('ansi', $tree);
```

The CLI spelling is `carve render --to ansi --no-color`.

HTML rendering accepts `new PhpRender(stripAuthoredStyle: true)` to omit authored `style` attributes while retaining
safe `data-*` attributes. The render calls take it as their `PhpRender` argument; `Carve::writeTo('html', ...)` has none:

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\PhpRender;

assert(Carve::render('{style="color:red" data-ok="1"}' . "\n" . ':::' . "\n" . 'Content.' . "\n" . ':::',
    null, new PhpRender(stripAuthoredStyle: true)) === "<div data-ok=\"1\">\n  <p>Content.</p>\n</div>");
```

The CLI spelling is `carve render --strip-authored-style`.

The losses are `render-loss` entries with the pointer of their node: `markdown-container-flattened`,
`markdown-caption-flattened`, `markdown-attributes-dropped`, `markdown-abbreviation-dropped`, `markdown-metadata-dropped`,
`fence-title-dropped`, `raw-html-escaped`, `table-header-row-demoted`, `table-header-cell-demoted` and
`list-style-dropped` (Markdown); `ruby-flattened` and `editorial-comment-flattened` (plain, ANSI); and
`table-span-flattened`, `raw-format-dropped`, `destination-denied`, `include-unresolved` and `derived-text-budget` (all
three). Under `strictLosses` their severity is `error`. The command line writes them with
`carve render --to markdown|plain|ansi`.

Markdown has no abbreviation definitions, so its export writes none (C2-T-084). Each use carries the expansion instead:
`*[CPU]: central processing unit` with the text `CPU` gives `<abbr title="central processing unit">CPU</abbr>`. A
definition that no `<abbr>` carries is reported as `markdown-abbreviation-dropped`, and `strictLosses` fails on it. The
cost: Markdown that is read back into Carve no longer has the definition, so a later use of the word that is added to the
Markdown file gets no expansion.

A leading frontmatter, the first child of the document, becomes the frontmatter of the Markdown file. Every other
metadata block, those of an included file too, is left out and reported as `markdown-metadata-dropped` (C2-T-086), and
`strictLosses` fails on it.

## Table preservation

`assessTablePreservation($tree, $target)` reports which table fields a target loses (C2-T-074). The targets are the
cases of `Preservation\TableTarget`: `Html`, `Markdown`, `Plain` and `Ansi`. Each `TableFinding` has a JSON pointer, a
`TableField` and a `TableReason`. `totalDiagnostics` counts every finding even when `maxDiagnostics` (default 100)
keeps fewer, and `complete` stays `false`, since the matrix covers table structure only. The `Options` are those of the
target renderer; `maxDiagnostics`, `strictPreservation`, `useColors` (ANSI) and the `PhpRender` switches (HTML) go in
a `Preservation\TablePreservationOptions`.

`renderWithTablePreservation($sourceOrTree, $target, $options, $run)` assesses and renders one input (C2-T-075):
`output` and `diagnostics` are those of `renderWithDiagnostics()` or the export, and `preservation` is the report.
With `strictPreservation` a report with findings throws `CarvePreservationError`, which carries the report, even when
`maxDiagnostics` is 0.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Preservation\TableField;
use MarkupCarve\Carve\Preservation\TableTarget;

$tree = Carve::parse("|= Name |= Qty |\n| Apples | 3 |\n^ Inventory\n");
$report = Carve::assessTablePreservation($tree, TableTarget::Markdown);
assert($report->totalDiagnostics === 3);
assert($report->diagnostics[0]->field === TableField::CaptionAssociation);
assert($report->diagnostics[0]->path === '/children/0/caption');

$rendered = Carve::renderWithTablePreservation($tree, TableTarget::Html);
assert($rendered->output === Carve::render($tree));
assert($rendered->preservation->totalDiagnostics === 0);
```

## Tree patches

`diffTree($a, $b)` returns the RFC 6902 operations that turn the encoded tree `$a` into `$b`, as
`Json\PatchOperation` objects; a value is a `Json\PatchValue` holding its JSON text. `json_encode()` of the list
gives the patch, and `PatchOperationReader::fromJson()` reads a stored one back. `applyPatch($tree, $patch,
$fingerprint)` replays the operations on a copy and refuses with a `Json\CarvePatchError` whose `path` points into the
patch or the result (C2-T-044, C2-T-045).

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\PatchOp;
use MarkupCarve\Carve\Json\PatchOperation;
use MarkupCarve\Carve\Json\PatchOperationReader;
use MarkupCarve\Carve\Json\PatchValue;

$before = Carve::parse("a\n", positions: false);
$stored = json_encode(Carve::diffTree($before, Carve::parse("b\n", positions: false)));
$after = Carve::applyPatch($before, (new PatchOperationReader())->fromJson($stored), Carve::treeFingerprint($before));
$edit = new PatchOperation(PatchOp::Replace, '/children/0/children/0/value', new PatchValue(json_encode('c')));
assert(Carve::write(Carve::applyPatch($after, [$edit])) === "c\n");
```

## Reversible tree patches

`createReversibleTreePatch($before, $after)` returns a `ReversiblePatch\ReversibleTreePatch` (C2-T-070): the `forward`
and `inverse` JSON Patch lists and the `treeFingerprint` of both complete trees, so a host can undo after it has
dropped the old tree. `json_encode()` serializes it and `ReversibleTreePatchReader::fromJson()` reads it back.
`applyReversibleTreePatch($tree, $patch, $direction)` replays `PatchDirection::Forward` on the before tree or
`PatchDirection::Inverse` on the after tree; the direction has no default. A stale input, a malformed patch, a refused operation or a wrong result throws
`CarveReversiblePatchError` with a JSON pointer `path` and a `ReversiblePatchReason`, and no tree is returned
(C2-T-071, C2-T-072).

`summarizeTreeChanges($before, $after)` lists `TreeChange` records of kind `added`, `removed`, `moved` or `changed`
with paths into the encoded trees, in later-tree document order (C2-T-073). Positions alone give no record. A move
needs a shared node `id` or an unambiguous match; swapped duplicate siblings are not guessed.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatchReader;

$before = Carve::parse("a\n");
$after = Carve::parse("b\n");
$patch = (new ReversibleTreePatchReader())->fromJson(json_encode(Carve::createReversibleTreePatch($before, $after)));
assert(Carve::encodeTree(Carve::applyReversibleTreePatch($after, $patch, PatchDirection::Inverse)) === Carve::encodeTree($before));
$change = Carve::summarizeTreeChanges($before, $after)[0];
assert($change->path === '/children/0/children/0' && $change->field === 'value');
```

## Output writers

`Carve::writers()` returns a registry with the `html` and `carve` targets and the exports under the reserved targets
`markdown`, `plain` and `ansi`, which no other writer may take. A host adds its own `OutputWriter`. An unknown target
throws `CarveOptionError`, whose message lists the known targets.

```php
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\OutputWriter;

$registry = Carve::writers()->register(new class implements OutputWriter {
    public function target(): string
    {
        return 'count';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return (string)count($tree->children);
    }
});
$tree = Carve::parse("a\n\nb\n");
assert(Carve::writeTo('html', $tree, null, $registry) === "<p>a</p>\n<p>b</p>");
assert(Carve::writeTo('count', $tree, null, $registry) === '2');
```

The `target` of `writeTo()` and of a registry stays a string, since a host may register its own targets; the
built-in export targets are the values of `Export\ExportTarget`, which only the engine's exporters may register.

The Carve writer writes a `colspan` of a supplied tree that no `<` cell gives as at most 1,000 columns. For a higher count
`Carve::writeWithDiagnostics()` reports `field-unspellable` at the `colspan`, and `Carve::write()` throws `CarveWriteError`
(C2-W-145). A `colspan` that `<` cells give has no limit, and HTML output keeps every count.

## Host helpers

`Carve::plainText()` gives the plain text of a node or a node list of a tree (C2-H-143), the same text an extension
renderer gets from `RenderHost::$plainText`, so a host can read element text before rendering. `Carve::tableGrid()`
expands a `Table` node for an output without rowspan and colspan: per row a `TableGridRow` with the row, its group
and, per column, the cell that occupies the slot (null where no cell reaches). `Carve::safeCodeFence()` gives the shortest fence, three at least,
that no line of the content can close; its second argument is a `Export\FenceMarker` (`Backtick` by default, or
`Tilde`).

```php
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Carve;

$tree = Carve::parse("Ask :product[#SKU-1] now.\n\n| a | < | b |\n| c | d | ^ |\n");
assert(Carve::plainText($tree->children[0]) === 'Ask #SKU-1 now.');
$table = $tree->children[1];
assert($table instanceof Table);
$grid = Carve::tableGrid($table);
assert($grid[0]->cells[0] === $grid[0]->cells[1] && $grid[1]->cells[2] === $grid[0]->cells[2]);
assert(Carve::safeCodeFence("```\ncode\n```\n") === '````');
```

## Extensions

The extension host follows `extensions.md` of the specification and is frozen as of 0.2.1. An extension is an
`ExtensionDefinition`: a qualified name, a version, its slots, a matcher (`div`, `fence`, `inline` or `leaf`) with a
transform that turns the claimed core node into an extension node, and an optional renderer, which is host code. A
package ships its definitions through `ExtensionProvider` and the host passes it in the `extensions` option. The
same option goes to `parse`, `render`, `lint`, `format`, `write` and `decodeTree`.

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;

$embed = new class implements ExtensionProvider {
    public function definitions(): array
    {
        return [new ExtensionDefinition(
            'media.embed',
            '1',
            ['caption'],
            matcher: new Matcher(BlockExtensionForm::Fence, 'embed'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [],
                name: 'media.embed',
                version: '1',
                props: new JsonValue((string)json_encode(['url' => trim($claim->source->body)])),
                slots: new NodeSlots(['caption' => []]),
                fallback: [$claim->typedNode()],
            ),
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element(
                'a',
                [new Attribute('class', 'embed'), new Attribute('href', (string)(json_decode($node->props->json ?? '{}', true)['url'] ?? ''))],
                [new Text('Watch the video')],
            ),
        )];
    }
};
$source = "```embed\nhttps://example.com/v/1\n```\n";
$options = new Options(extensions: [$embed]);
assert(Carve::render($source, $options) === '<a class="embed" href="https://example.com/v/1">Watch the video</a>');
assert(Carve::format($source, $options) === $source);
```

The transform and the renderers may also be objects: a transform implements `ClaimTransform`
(`transform(Claim $claim): ?Node`) and a renderer `NodeRenderer` (`render(Node $node, RenderHost $host): OutputNode`),
the same contracts the closures above follow. Both work on readonly nodes only; a transform returns null to leave the
core node in place.

A transform may keep the claimed node in the node it makes, as a child or in a slot: that node stays core, while the
nodes in it are claimed as usual. An inline extension, a leaf extension or a code block that a transform builds is
claimed too. If that never ends, the claimed node stays core and the parse reports `extension-transform-failed` with
the name of the extension; the limit is 32 claims, one in the result of the other.

A transform that throws does not end the call: the claimed node stays core, the nodes in it are claimed as usual, and
the parse reports `extension-transform-failed` with the name of the extension and the message of the exception. The same
holds for an error of PHP, such as a `TypeError`.

A renderer returns structured output, never HTML (C2-X-034, C2-X-083). The classes are in `Extension\Output`:
`Element` (a name, a list of `Attribute` pairs whose value is a string or `true`, and children), `Text`, `Fragment`,
`Content` (tree nodes the core renders) and `Raw`. The host checks the whole output before it writes any of it
(C2-X-084): an invalid element or attribute name, a duplicate attribute, children on a void element, a refused element
such as `script`, `style` or `iframe`, nesting deeper than 256, or a `Raw` node from a renderer not registered with
`trustedRaw` makes the renderer fail, and the fallback is written with `extension-renderer-failed`. The host then
escapes every text and value, drops event handler attributes, applies the URL policy to `href`, `src` and the other
URL attributes, tests `style`, and maps `id`, id references and `name` under `idPrefix` (C2-X-085), so a renderer
writes unprefixed ids. `Raw` HTML is written unchanged only for a definition built with `trustedRaw: true` or a
renderer wrapped in `TrustedRawRenderer` (C2-X-086).

A renderer receives a `RenderHost` with exactly the members of C2-X-033: `blocks($nodes, $depth)` and `inlines($nodes)`
return a `Content` node (`blocks()` takes a list of `BlockContent`, `inlines()` of `InlineContent`; a node of the
other kind throws `CarveOptionError`), `plainText($nodes)` the plain text, `attributes($node, AttributeMode::Block)` the filtered authored
attributes of a node as `Attribute` pairs, `nextId($prefix, $writtenSuffixes)` a collision-free generated id, and the
values `labels` (an `Option\Labels` with the defaults filled in: `$host->labels->tabsGroup`, and an extension's own
labels under its qualified name in `$host->labels->extensions`), `profile`, `urlPolicy`, `mode`, `sourceLines`,
`blockDepth` and `captioned`. The engine builds the host; a host never constructs one. In
`mode: static` the engine uses the definition's `buildTimeRenderer`, and writes the fallback when there is none
(C2-X-052). Document transforms (C2-X-053) run in order on a copy of the resolved tree: those of the registered
definitions (`documentTransform`) in every render, then the `DocumentTransform` objects passed to
`Carve::renderWithDocumentTransforms()`. A transform implements `ViewTransform` (`transform(Document $view):
Document`) or is a closure of that shape; it returns the view it got, or a `with...()` copy of it.

### Standard extensions

The standard extensions are bundles (`Extension\Bundle`, an `ExtensionProvider`) of definitions with
their renderers, and of document transforms where the extension needs one. Pass a bundle in `extensions` and its
`transforms()` to `renderWithDocumentTransforms()`; `Bundle::merge()` combines several. The catalog is in
[extensions.md](extensions.md).

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Options;

$bundle = Bundle::merge(FencedRender::mermaid(), CodeCallouts::bundle());
$source = "```mermaid\ngraph TD; A-->B\n```\n";
$html = Carve::renderWithDocumentTransforms($source, $bundle->transforms(), new Options(extensions: [$bundle]))->html;
assert($html === '<pre class="mermaid" role="img" aria-label="mermaid">graph TD; A-->B</pre>');
```

## Command line

The package installs `carve` (`vendor/bin/carve`). See the [command line guide](cli.md) for commands and flags.

## Further reading

- [Options and import dependencies](options.md)
- [Command line guide](cli.md)
- [Development and verification](development.md)
