<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use Composer\InstalledVersions;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Cli\CliOptions;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\CodeFence;
use MarkupCarve\Carve\Export\ExportHeadingIds;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\ResolverBridge;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\Envelope;
use MarkupCarve\Carve\Json\PatchEntryReader;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeMigration;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Json\TreePatch;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Output\CarveWriter;
use MarkupCarve\Carve\Output\HtmlWriter;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;
use MarkupCarve\Carve\Resolve\TableGrid;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function strlen;

/**
 * Operations extracted from the facade without changing their call contract.
 *
 * @internal
 */
trait TreeOperations
{
/**
 * The HTML-only caller budgets, which a hub import refuses.
 *
 * @param array<string, mixed> $options
 *
 * @throws \MarkupCarve\Carve\CarveOptionError
 */
    private static function refuseHtmlBudgets(array $options): void
    {
        if (array_key_exists('maxNodes', $options)) {
            throw new CarveOptionError('maxNodes', 'HTML only', OptionErrorReason::UnreadOption);
        }
        if (array_key_exists('maxDepth', $options)) {
            $depth = $options['maxDepth'];

            if (!is_int($depth) || $depth < 0) {
                throw new CarveOptionError('maxDepth', 'not a count');
            }

            throw new CarveOptionError('maxDepth', 'HTML only', OptionErrorReason::UnreadOption);
        }
    }

    /**
     * A Markdown and GFM switch of the hub import (`math`, `highlight`), taken out of the options.
     *
     * @param array<string, mixed> $options
     * @param string $name
     * @param \MarkupCarve\Carve\Option\ImportFormat $from
     * @param bool $default Value when the flag is absent.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private static function hubFlag(array &$options, string $name, ImportFormat $from, bool $default = false): bool
    {
        if (!array_key_exists($name, $options)) {
            return $default;
        }
        $value = $options[$name];
        if (!is_bool($value)) {
            throw new CarveOptionError($name, 'not a boolean');
        }
        if ($from !== ImportFormat::Markdown && $from !== ImportFormat::Gfm) {
            throw new CarveOptionError($name, 'Markdown or GFM only', OptionErrorReason::UnreadOption);
        }
        unset($options[$name]);

        return $value;
    }

    /**
     * C2-T-041: the line and column of C2-T-019 for a range that starts at the UTF-8 byte offset `$offset` of `$source`.
     *
     * @param string $source The source bytes, as `parse` takes them.
     * @param mixed $offset
     *
     * @throws \MarkupCarve\Carve\CarveOptionError An offset outside the source, or inside one code point or one ill-formed
     *   sequence that a U+FFFD replaces (C2-B-218).
     *
     * @return array{line: int, column: int}
     */
    public static function positionOf(string $source, mixed $offset): array
    {
        $length = strlen($source);
        if (!is_int($offset) || $offset < 0 || $offset > $length) {
            throw new CarveOptionError('offset', json_encode($offset) . ' is no offset into ' . $length . ' bytes');
        }
        $line = 1;
        $column = 1;
        $at = $offset >= 3 && str_starts_with($source, "\xEF\xBB\xBF") ? 3 : 0;
        while ($at < $offset) {
            if ($source[$at] === "\n") {
                $line++;
                $column = 1;
            } else {
                $column++;
            }
            $at += Utf8::unitLength($source, $at);
        }
        if ($at !== $offset) {
            throw new CarveOptionError('offset', $offset . ' is inside the bytes of one code point');
        }

        return ['line' => $line, 'column' => $column];
    }

    /**
     * The version of this package as Composer installed it, or null outside a Composer install.
     *
     * @return string|null
     */
    public static function version(): ?string
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled('markup-carve/carve-php')) {
            return null;
        }

        return InstalledVersions::getPrettyVersion('markup-carve/carve-php');
    }

    /**
     * The id the `headingIds` option generates for a heading with the plain text `$text` (C2-H-022, C2-H-143 to
     * C2-H-148), or null under `off`. Each call stands alone: no `-2` suffix of a repeated id (C2-H-024).
     *
     * @param string $text
     * @param array<string, mixed> $options `headingIds`, `keep-case` unless given.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return string|null
     */
    public static function headingId(string $text, array $options = []): ?string
    {
        foreach (array_keys($options) as $name) {
            if ($name !== 'headingIds') {
                throw new CarveOptionError($name, 'not an option of headingId', OptionErrorReason::UnreadOption);
            }
        }
        $mode = EngineOptions::from($options)->headingIds;

        return $mode === HeadingIds::Off ? null : Slug::of($text, $mode);
    }

    /**
     * The fingerprint of a source: `sha256:` and the SHA-256 of its bytes.
     *
     * @param string $source
     *
     * @return string
     */
    public static function sourceFingerprint(string $source): string
    {
        return TreePatch::fingerprint($source);
    }

    /**
     * The fingerprint of a tree: `sha256:` and the SHA-256 of `encodeTree($tree)`.
     *
     * @param \MarkupCarve\Carve\Node $tree
     *
     * @return string
     */
    public static function treeFingerprint(Node $tree): string
    {
        return TreePatch::fingerprint(self::encodeTree($tree));
    }

    /**
     * The JSON Patch (RFC 6902) that turns the encoded tree `$a` into the encoded tree `$b`, with RFC 6901 paths.
     * Object values are `stdClass`, as `json_decode()` gives them.
     *
     * @param \MarkupCarve\Carve\Node $a
     * @param \MarkupCarve\Carve\Node $b
     *
     * @return array<array<string, mixed>>
     */
    public static function diffTree(Node $a, Node $b): array
    {
        return TreePatch::diff(self::encodeTree($a), self::encodeTree($b));
    }

    /**
     * Applies a JSON Patch to the encoded tree and decodes the result; `$tree` is not changed. The carve readiness
     * harness drives this call with the operations of a clause case as decoded arrays.
     *
     * @param \MarkupCarve\Carve\Node|string $tree A tree, or its canonical JSON (`encodeTree()`).
     * @param array<mixed> $patch The operations, as arrays or `stdClass` objects.
     * @param array<string, mixed> $options `fingerprint`, the `treeFingerprint` of the tree the patch was made against,
     *   and `extensions` as for `decodeTree`.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function applyPatch(Node|string $tree, array $patch, array $options = []): Node
    {
        $fingerprint = $options['fingerprint'] ?? null;
        if ($fingerprint !== null && !is_string($fingerprint)) {
            throw new CarveOptionError('fingerprint', 'not a string');
        }
        unset($options['fingerprint']);
        $reader = self::readerOptions($options);
        $json = (new TreeNumbers())->encode($patch, JSON_PRESERVE_ZERO_FRACTION, DeepJson::DEPTH);
        $entries = $json === false ? null : DeepJson::decode($json);

        return TreePatch::apply(
            is_string($tree) ? $tree : self::encodeTree($tree),
            (new PatchEntryReader())->operations($entries),
            $fingerprint,
            static fn (string $json): Node => TreeReader::read($json, $reader),
        );
    }

    /**
     * C2-A-012: the bare tree as JSON, without positions where the tree came from JSON without them.
     *
     * @param \MarkupCarve\Carve\Node $tree
     *
     * @return string
     */
    public static function encodeTree(Node $tree): string
    {
        return TreeEncoder::json($tree, self::sourceOf($tree));
    }

    /**
     * C2-A-012, C2-A-013: the tree in its envelope, for a storage or process boundary.
     *
     * @param \MarkupCarve\Carve\Node $tree
     *
     * @return string
     */
    public static function encodeEnvelope(Node $tree): string
    {
        return (new Envelope())->json((new TreeEncoder())->encode($tree, self::sourceOf($tree)));
    }

    /**
     * C2-A-188: reads the JSON of a 2.0 tree or envelope.
     *
     * @param string $json
     * @param array<string, mixed> $options `extensions` and optional `annotations`, the annotation-range sidecar (C2-T-005).
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function decodeTree(string $json, array $options = []): Node
    {
        return TreeReader::read($json, self::readerOptions($options));
    }

    /**
     * C2-A-176 to C2-A-180: migrate a stored 1.x or retired draft tree. The result has `document`, `layout` and
     * `diagnostics` keys, and `envelope` for an envelope; `Carve::migrateTree()` gives it as a `MigrationResult`.
     *
     * @param array<string, mixed>|string $tree A bare document or envelope, or its JSON spelling.
     * @param array<string, mixed> $options Optional original source for the source-layout record.
     *
     * @return array<string, mixed>
     */
    public static function migrateTree(array|string $tree, array $options = []): array
    {
        $result = (new TreeMigration())->arrays($tree, $options);
        $diagnostics = [];
        foreach ($result['diagnostics'] as $d) {
            $diagnostics[] = [
                'code' => $d->code->value,
                'severity' => $d->severity->value,
                'channel' => $d->channel->value,
                'path' => $d->path,
                'message' => $d->message,
            ];
        }
        $out = ['document' => $result['document'], 'layout' => $result['layout'], 'diagnostics' => $diagnostics];
        if ($result['envelope'] !== null) {
            $out['envelope'] = $result['envelope'];
        }

        return $out;
    }

    /**
     * C2-A-188: returns when the tree passes the schema and the reader checks, and throws the refusal otherwise.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param array<string, mixed> $options `extensions` and optional `annotations`, the annotation-range sidecar (C2-T-005).
     *
     * @return void
     */
    public static function validateTree(Node|array $tree, array $options = []): void
    {
        self::readTree($tree, self::readerOptions($options));
    }

    /**
     * C2-H-143: the plain text of a node or a node list of a tree, the text `RenderHost::plainText()` gives a renderer.
     * A block node gives the plain text of its children.
     *
     * @param \MarkupCarve\Carve\Node|array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return string
     */
    public static function plainText(Node|array $nodes): string
    {
        $nodes = $nodes instanceof Node ? [$nodes] : PlainText::nodes($nodes);
        foreach ($nodes as $node) {
            $node->syncKinds();
        }

        return PlainText::of($nodes);
    }

    /**
     * The cell grid of a `table` node with its spans filled in, for an output that cannot express rowspan and colspan:
     * per row in order (head, body, foot), the row, its group and, per column, the cell that occupies the slot. A cell
     * spanning columns or rows fills every slot it covers and a slot no cell reaches is null; every row has as many
     * columns as the widest.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @throws \MarkupCarve\Carve\CarveOptionError For a node that is not a table.
     *
     * @return array<int, array{
     *     row: \MarkupCarve\Carve\Node,
     *     group: \MarkupCarve\Carve\Node,
     *     cells: array<int, \MarkupCarve\Carve\Node|null>,
     * }>
     */
    public static function tableGrid(Node $table): array
    {
        $table->syncKinds();
        if ($table->kind !== NodeType::Table) {
            throw new CarveOptionError('table', 'not a table node but ' . $table->type);
        }

        return TableGrid::expand($table);
    }

    /**
     * The shortest code fence of `$marker` (three at least) that is longer than every run of it opening a line of
     * `$content`, so the content cannot close the fence.
     *
     * @param string $content
     * @param string $marker A backtick or a tilde.
     *
     * @return string
     */
    public static function safeCodeFence(string $content, string $marker = '`'): string
    {
        return CodeFence::safe($content, $marker);
    }

    /**
     * A writer registry with the `html` and `carve` targets and the exports `markdown`, `plain` and `ansi`; register
     * further `OutputWriter`s on it.
     *
     * @return \MarkupCarve\Carve\Output\WriterRegistry
     */
    public static function writers(): WriterRegistry
    {
        return new WriterRegistry([
            new HtmlWriter(),
            new CarveWriter(),
            new MarkdownExporter(),
            new PlainTextExporter(),
            new AnsiExporter(),
        ]);
    }

    /**
     * @internal The output of a built-in target for an engine tree.
     *
     * @param string $target
     * @param \MarkupCarve\Carve\Node $tree
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function writeTo(string $target, Node $tree, array $options = []): string
    {
        if (!in_array($target, ['html', 'carve', 'markdown', 'plain', 'ansi'], true)) {
            throw new CarveOptionError('target', 'unknown output target ' . $target);
        }
        // The tree may have changed since its parse, so it is read as a tree without one (C2-A-188); its source still
        // gives the positions.
        $typed = TypedTree::fromInternal($tree, self::sourceOf($tree));
        $resolved = Resolver::resolvedHeadingIds($tree);
        if ($resolved !== null) {
            TypedSources::rememberResolvedHeadingIds($typed, $resolved);
        }
        $registry = null;
        if ($target === 'ansi' && array_key_exists('useColors', $options)) {
            if (!is_bool($options['useColors'])) {
                throw new CarveOptionError('useColors', 'not a boolean');
            }
            $registry = new WriterRegistry([new AnsiExporter($options['useColors'])]);
            unset($options['useColors']);
        }
        $cli = $options === [] ? null : new CliOptions(self::normalize($options), null);
        if ($target === 'html') {
            return Carve::render($typed, $cli?->options, $cli?->host);
        }

        return Carve::writeTo($target, $typed, $cli?->options, $registry);
    }

    /**
     * Expands `ExtensionProvider` items of `extensions` and wraps an `IncludeResolver` in `includes`.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $options): array
    {
        if (isset($options['extensions']) && is_array($options['extensions'])) {
            $list = [];
            $cite = self::citeMode($options['renderers'] ?? null);
            $configured = is_array($options['renderers'] ?? null) ? array_keys(array_filter($options['renderers'], is_array(...))) : [];
            foreach ($options['extensions'] as $item) {
                if ($item === Citations::CITE && $cite !== null) {
                    array_push($list, ...Citations::standardDefinitions($cite));

                    continue;
                }
                if ($item instanceof ExtensionProvider) {
                    // A renderer option for the bundle's row: its catalog name expands to the configured bundle.
                    $names = array_map(
                        static fn (ExtensionDefinition $definition): string => $definition->name,
                        array_values($item->definitions()),
                    );
                    $named = array_values(array_intersect($names, $configured))[0] ?? null;
                    array_push($list, ...($named !== null ? [$named] : array_values($item->definitions())));

                    continue;
                }
                $list[] = $item;
            }
            $options['extensions'] = $list;
        }
        $includes = $options['includes'] ?? null;
        if ($includes instanceof IncludeResolver) {
            $options['includes'] = (new ResolverBridge())->arrayClosure($includes);
        } elseif (is_array($includes) && ($includes['resolver'] ?? null) instanceof IncludeResolver) {
            $includes['resolver'] = (new ResolverBridge())->arrayClosure($includes['resolver']);
            $options['includes'] = $includes;
        }

        return $options;
    }

    // C2-X-058: the standard cite renderer needs the bundle's references directive and its transform.

    private static function citeMode(mixed $renderers): ?CitationMode
    {
        $renderer = is_array($renderers) ? $renderers[Citations::CITE] ?? null : null;
        if ($renderer === 'standard') {
            return CitationMode::Numbered;
        }
        $mode = is_array($renderer) && array_keys($renderer) === ['standard'] && is_array($renderer['standard'])
            && array_keys($renderer['standard']) === ['mode'] ? $renderer['standard']['mode'] : null;

        return is_string($mode) ? CitationMode::tryFrom($mode) : null;
    }

    /**
     * The options of the tree reader: the definitions and versions of `extensions`, and `annotations`.
     *
     * @param array<string, mixed> $options
     *
     * @return array{extensions?: array<\MarkupCarve\Carve\Extension\ExtensionDefinition|string>}
     */
    public static function readerOptions(array $options): array
    {
        $hasAnnotations = array_key_exists('annotations', $options);
        $annotations = $options['annotations'] ?? null;
        unset($options['annotations']);
        $reader = self::readerExtensions(EngineOptions::from(self::normalize($options), ['tree'])->extensions);
        if ($hasAnnotations) {
            $reader['annotations'] = $annotations;
        }

        return $reader;
    }

    /**
     * The tree reader takes the definitions (for the standard tabs) and their versions by name (C2-X-003) in one list.
     *
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     *
     * @return array{extensions?: array<\MarkupCarve\Carve\Extension\ExtensionDefinition|string>}
     */
    private static function readerExtensions(array $definitions): array
    {
        if ($definitions === []) {
            return [];
        }
        $list = $definitions;
        foreach ($definitions as $definition) {
            $list[$definition->name] = $definition->version;
        }

        return ['extensions' => $list];
    }

    /**
     * @internal Keeps the source of an engine tree the typed facade built, as `parse()` does.
     */
    public static function rememberSource(Node $doc, string $source): Node
    {
        return self::remember($doc, $source);
    }

    private static function remember(Node $doc, string $source): Node
    {
        $doc->layout['parsedSource'] = new ParsedSource($doc, $source);

        return $doc;
    }

    /**
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Json\TreeDepth|null $depth For a tree in array form.
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function readTree(Node|array $tree, array $options, ?TreeDepth $depth = null): Node
    {
        if ($tree instanceof Node && self::sourceOf($tree) === null) {
            return TreeReader::readNode($tree, $options);
        }
        $json = $tree instanceof Node ? TreeEncoder::json($tree, self::sourceOf($tree))
            : (new TreeNumbers())->encode(
                $tree,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                DeepJson::DEPTH,
            );

        return TreeReader::read($json === false ? '' : $json, $options, $depth);
    }

    /**
     * A copy of a tree, resolved for `$opts`: a `Node` of `parse()` is copied with its source; any other tree is read
     * and checked first.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $expand Run the snippet expansion (C2-N-091); the editor bridge keeps the authored uses.
     * @param bool $exportIds Resolve with the heading ids of the tree's parse, as an export does (C2-H-022, C2-H-131).
     * @param bool $origins
     *
     * @return array{0: \MarkupCarve\Carve\Node, 1: string|null, 2: \MarkupCarve\Carve\Resolve\Facts|null}
     */
    private static function resolvedTree(
        Node|array $tree,
        EngineOptions $opts,
        bool $expand = true,
        bool $exportIds = false,
        bool $origins = false,
    ): array {
        $source = $tree instanceof Node ? self::sourceOf($tree) : null;
        // A diff fragment is a part of a resolved view.
        $depth = $opts->fragmentTargets === null ? null : new TreeDepth(ownView: true);
        $doc = $source !== null ? Extensions::copy($tree) : self::readTree($tree, self::readerExtensions($opts->extensions), $depth);
        $opts->fragmentTargets?->captureNumbers($doc);
        if ($source !== null) {
            self::checkRenderInput($source, $opts);
        }
        if ($exportIds) {
            $opts = clone $opts;
            $ids = ExportHeadingIds::of($doc, $tree instanceof Node ? $tree : null, $opts->textQuotes());
            $opts->parseIds = $ids === null;
            $opts->headingIds = $ids ?? $opts->headingIds;
        }
        $gc = self::collectorOff();
        try {
            // A tree may have changed since its parse, so its source tells nothing about its uses.
            if ($expand) {
                SnippetExpander::expand($doc, $opts->roundtrip, $opts->semanticKeys, false, $origins);
            }
            $facts = Resolver::resolve($doc, $source, $opts, true)->facts;
            $opts->fragmentTargets?->restoreNumbers($doc);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }

        return [$doc, $source, $facts];
    }

    private static function sourceOf(Node $tree): ?string
    {
        $holder = $tree->layout['parsedSource'] ?? null;

        return $holder instanceof ParsedSource ? $holder->for($tree) : null;
    }
}
