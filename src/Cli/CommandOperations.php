<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use JsonException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\ExportAllowList;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeMigration;
use MarkupCarve\Carve\Option\RenderMode;
use stdClass;

/**
 * A cohesive part of the CLI command.
 *
 * @internal
 */
trait CommandOperations
{
    /**
     * Snippet copies nest deeper than any source may, past the 512 levels PHP reads and writes by default.
     *
     * @var int
     */
    private const AST_DEPTH = 100000;

    /**
     * C2-T-010: `--extensions` registers standard extensions by name, each with its standard renderer on `render`, and
     * `--extension-options` gives those renderers their options. A name outside the catalog is a usage error, and so is
     * an options entry for an extension the list does not register.
     *
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @return void
     */
    private static function extensionFlags(array &$parsed): void
    {
        $list = $parsed['values']['extensions'] ?? null;
        $settings = $parsed['values']['extension-options'] ?? null;
        unset($parsed['values']['extensions'], $parsed['values']['extension-options']);
        if (!is_string($list) && !is_string($settings)) {
            return;
        }
        self::assertNoNamedExtensions($parsed['options']);
        $names = array_values(array_unique(self::extensionNames(is_string($list) ? $list : '[]')));
        $byName = is_string($settings) ? self::extensionSettings($settings, $names) : [];
        $parsed['options']['extensions'] = $names;
        if ($parsed['command'] !== 'render') {
            return;
        }
        $renderers = [];
        foreach ($names as $i => $name) {
            if ($name === Citations::CITE) {
                $bundle = Citations::bundle(self::citeMode($byName[$name] ?? []));
                // C2-X-058: the citation renderer needs the bundle's references directive and its transform. A text
                // export has no renderer and reads names only.
                if (($parsed['values']['to'] ?? 'html') === 'html') {
                    $parsed['options']['extensions'][$i] = $bundle;
                }
            } elseif (($byName[$name] ?? []) !== []) {
                $renderers[$name] = ['standard' => $byName[$name]];
            }
            $renderers += self::standardRenderers($name);
        }
        if ($renderers !== []) {
            $parsed['options']['renderers'] = $renderers;
        }
    }

    /**
     * `--extensions` and `--extension-options` build these options themselves, so a named one would be dropped.
     *
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function assertNoNamedExtensions(array $options): void
    {
        foreach (array_intersect(['extensions', 'renderers'], array_keys($options)) as $name) {
            throw new UsageError('--option ' . $name . ' cannot be combined with --extensions or --extension-options');
        }
    }

    /**
     * C2-X-072: a row that registers others, as `carve.glossary` does `carve.term`, gives each its standard renderer.
     *
     * @return array<string, string>
     */
    private static function standardRenderers(string $name): array
    {
        $renderers = [];
        foreach (Standard::definitions($name) ?? [] as $definition) {
            if (Standard::renderer($definition->name, RenderMode::Interactive) !== null) {
                $renderers[$definition->name] = 'standard';
            }
        }

        return $renderers;
    }

    /**
     * C2-X-068: the cite renderer's one option, `mode`, is `numbered` (the default) or `author-date`.
     *
     * @param array<string, mixed> $settings
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return \MarkupCarve\Carve\Extension\CitationMode
     */
    private static function citeMode(array $settings): CitationMode
    {
        foreach (array_keys($settings) as $option) {
            if ($option !== 'mode') {
                throw new UsageError('--extension-options: ' . Citations::CITE . ' has no option ' . $option);
            }
        }
        $mode = array_key_exists('mode', $settings) ? $settings['mode'] : CitationMode::Numbered->value;
        $case = is_string($mode) ? CitationMode::tryFrom($mode) : null;
        if ($case === null) {
            $values = array_map(static fn (CitationMode $case): string => $case->value, CitationMode::cases());

            throw new UsageError('--extension-options: ' . Citations::CITE . ' mode is ' . implode(' or ', $values));
        }

        return $case;
    }

    /**
     * @param string $value
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return array<string>
     */
    private static function extensionNames(string $value): array
    {
        $names = self::json('extensions', $value);
        if (!is_array($names) || !array_is_list($names)) {
            throw new UsageError('--extensions takes a JSON list of standard extension names');
        }
        foreach ($names as $name) {
            if (!is_string($name) || Standard::definitions($name) === null) {
                $shown = json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                throw new UsageError('--extensions: ' . $shown . ' is no standard extension');
            }
        }

        return $names;
    }

    /**
     * @param string $value
     * @param array<string> $names The names `--extensions` lists.
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return array<string, array<string, mixed>>
     */
    private static function extensionSettings(string $value, array $names): array
    {
        $decoded = json_decode($value);
        if (!$decoded instanceof stdClass) {
            throw new UsageError('--extension-options takes a JSON object keyed by extension name');
        }
        $byName = [];
        foreach (get_object_vars($decoded) as $name => $settings) {
            $name = (string)$name;
            if (Standard::definitions($name) === null) {
                throw new UsageError('--extension-options: ' . $name . ' is no standard extension');
            }
            if (!in_array($name, $names, true)) {
                throw new UsageError('--extension-options: ' . $name . ' is not in --extensions');
            }
            if (!$settings instanceof stdClass) {
                throw new UsageError('--extension-options: the options of ' . $name . ' are not an object');
            }
            $byName[$name] = get_object_vars($settings);
        }

        return $byName;
    }

    private static function json(string $name, string $value, ?string $option = null): mixed
    {
        $decoded = json_decode($value, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new UsageError('bad JSON for --' . $name);
        }

        // Associative decoding loses the distinction between [] and {}, and a null
        // lint value otherwise looks like an option that was not supplied.
        $option ??= $name;
        $shape = match ($option) {
            'rules', 'labels', 'symbols', 'urlPolicy', 'url-policy', 'renderers' => 'map',
            'platforms', 'extensions', 'allowLosses' => 'list',
            'social' => $decoded === null ? null : 'object',
            default => null,
        };
        $first = substr(ltrim($value), 0, 1);
        if ($shape === 'map' && $first !== '{') {
            throw new UsageError('option ' . $option . ': not a map');
        }
        if ($shape === 'object' && $first !== '{') {
            throw new UsageError('option ' . $option . ': not an object');
        }
        if ($shape === 'list' && $first !== '[') {
            throw new UsageError('option ' . $option . ': not a list');
        }
        if ($option === 'urlPolicy' || $option === 'url-policy') {
            (new UrlPolicyShape())->validate($value);
        }

        return $option === 'symbols' ? json_decode($value) : $decoded;
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param string $file
     * @param resource $in
     * @param resource $out
     * @param resource $err
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return array{0: int, 1: array<string, mixed>|null, 2: array<string, mixed>|null}
     */
    private static function one(array $parsed, string $file, $in, $out, $err): array
    {
        $source = $file === '-' ? StdinReader::read($in) : @file_get_contents($file);
        $display = $file === '-' ? '<stdin>' : $file;
        if ($source === false) {
            throw new InputError($display . ': cannot be read');
        }
        if ((($parsed['values']['from-ast'] ?? false) || $parsed['command'] === 'migrate-ast') && !mb_check_encoding($source, 'UTF-8')) {
            throw new InputError($display . ': not UTF-8', 'input-unreadable');
        }
        $options = $parsed['options'] + self::includes($parsed, $file);
        $dependencies = [];
        $includeOptions = $options['includes'] ?? null;
        if (
            isset($parsed['values']['report-includes']) && is_array($includeOptions)
            && is_callable($includeOptions['resolver'] ?? null)
        ) {
            $resolver = $includeOptions['resolver'];
            $topFile = $includeOptions['file'] ?? null;
            $includeOptions['resolver'] = static function (array $request) use ($resolver, $topFile, &$dependencies): array {
                $result = $resolver($request);
                $entry = ['path' => $request['path']];
                if (isset($request['from']) && $request['from'] !== $topFile) {
                    $entry['from'] = $request['from'];
                }
                if (isset($result['text'])) {
                    $entry['file'] = $result['id'] ?? $request['path'];
                }
                $entry['read'] = isset($result['text']);
                $dependencies[] = $entry;

                return $result;
            };
            $options['includes'] = $includeOptions;
        }
        $json = (bool)($parsed['values']['json'] ?? false);
        $handler = self::ONE_HANDLERS[$parsed['command']] ?? 'oneRender';

        return self::{$handler}($parsed, $file, $display, $source, $options, $dependencies, $json, $out, $err);
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function oneMigrateAst(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        // The migration reads no option, so each one given is refused (C2-T-005).
        Options::from($parsed['options'], []);
        try {
            $migrated = (new TreeMigration())->arrays($source);
        } catch (JsonException|CarveTreeError $error) {
            throw new InputError($display . ': ' . $error->getMessage(), 'ast-json-invalid');
        }
        // C2-A-217: the bare tree is JCS bytes; carve-js writes the envelope in insertion order.
        $written = $migrated['envelope'] !== null
            ? json_encode($migrated['envelope'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : TreeEncoder::canonical($migrated['document']);
        fwrite($out, $written . "\n");
        foreach ($migrated['diagnostics'] as $diagnostic) {
            fwrite($err, 'carve[' . $diagnostic->code->value . ']: ' . $diagnostic->message . "\n");
        }

        return [0, null, null];
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return array<mixed>
     */
    private static function oneAst(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        $view = $parsed['values']['view'] ?? 'parsed';
        if ($view !== 'parsed' && $view !== 'render') {
            throw new UsageError('--view must be parsed or render');
        }
        if ($view === 'render' && ($parsed['values']['envelope'] ?? false)) {
            throw new UsageError('--envelope needs --view parsed');
        }
        $typed = new CliOptions($options, $view === 'render' ? CliOptions::RENDER : CliOptions::PARSE);
        $encoded = $view === 'render'
            ? Carve::renderView($source, $typed->options, $typed->host)->json()
            : Carve::encodeTree(Carve::parse($source, $typed->options));
        $positions = (bool)($parsed['values']['positions'] ?? true);
        if ($view !== 'render' || !$positions) {
            $encoded = self::editedAst($encoded, $positions, (bool)($parsed['values']['envelope'] ?? false));
        }
        fwrite($out, $encoded . "\n");

        return [
            0, null, isset($parsed['values']['report-includes'])
            ? ['file' => $display, 'dependencies' => $dependencies] : null,
        ];
    }

    /**
     * The tree without its positions or in an envelope, as the flags ask.
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    private static function editedAst(string $encoded, bool $positions, bool $envelope): string
    {
        $tree = json_decode($encoded, true, self::AST_DEPTH, JSON_THROW_ON_ERROR);
        if (!is_array($tree)) {
            throw new InputError('the AST is not a document', 'ast-json-invalid');
        }
        if (!$positions) {
            self::removePositions($tree);
        }
        if ($envelope) {
            $wrapped = ['astVersion' => $tree['astVersion'] ?? AstVersion::CURRENT, 'document' => $tree];
            if (isset($tree['extensions'])) {
                $wrapped['extensions'] = $tree['extensions'];
            }
            $tree = $wrapped;
        }

        return json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, self::AST_DEPTH);
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function oneDiagnostics(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        $entries = array_values(array_filter(
            Carve::parseWithDiagnostics($source, (new CliOptions($options, CliOptions::PARSE))->options)->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::Parse,
        ));

        return [
            0, self::report([$display, $source, self::root($parsed, $file)], $entries, $json, $out),
            isset($parsed['values']['report-includes']) ? ['file' => $display, 'dependencies' => $dependencies] : null,
        ];
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function oneFormat(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        return [self::format($parsed, $file, $display, $source, $out), null, null];
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function oneFlatten(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        return [self::flatten($source, $options, $display, $parsed, $out, $err), null, null];
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function oneLint(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        return [...self::lintFile($parsed, $file, $display, $source, $options, $out, $err), null];
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param bool $json
     * @param resource $out
     * @param resource $err
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return array<mixed>
     */
    private static function oneRender(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        bool $json,
        $out,
        $err,
    ): array {
        $to = $parsed['values']['to'] ?? 'html';
        if (isset($parsed['values']['color']) && $to !== 'ansi') {
            throw new UsageError('option --color is only read by ANSI export');
        }
        if (isset($options['stripAuthoredStyle']) && $to !== 'html') {
            throw new UsageError('option --strip-authored-style is only read by HTML rendering');
        }
        if (isset($options['idPrefix']) && $to !== 'html') {
            throw new UsageError('option --id-prefix is only read by HTML rendering');
        }
        $input = ($parsed['values']['from-ast'] ?? false) ? self::typedTree($source, $options) : $source;

        return $to !== 'html'
            ? self::oneExport($parsed, $file, $display, $source, $options, $dependencies, $input, $out, $err)
            : self::oneHtml($parsed, $file, $display, $source, $options, $dependencies, $input, $out, $err);
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @phpstan-param list<array<string, mixed>> $dependencies
     *
     * @phpstan-return array{int, array<string, mixed>|null, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, mixed> $dependencies
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param resource $out
     * @param resource $err
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<mixed>
     */
    private static function oneExport(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array &$dependencies,
        Document|string $input,
        $out,
        $err,
    ): array {
        // An export's allow list also takes its own loss codes (carve-php#7425); the command applies it itself.
        $allow = $options['allowLosses'] ?? [];
        foreach (is_array($allow) ? $allow : [$allow] as $code) {
            if (!is_string($code) || !(new ExportAllowList())->allows($code)) {
                throw new CarveOptionError('allowLosses', json_encode($code) . ' is no loss code of an export');
            }
        }
        Options::from(array_diff_key($options, ['allowLosses' => true]), CliOptions::RENDER);
        // The export resolves with the heading ids of this parse (C2-H-022), as `render` does.
        $parseOptions = array_intersect_key($options, ['includes' => true, 'extensions' => true, 'headingIds' => true]);
        [$tree, $hasParseEntries] = self::exportInput($input, $parseOptions);
        /** @var string $exportTarget */
        $exportTarget = $parsed['values']['to'] ?? 'html';
        $exporter = match ($exportTarget) {
            'markdown' => new MarkdownExporter(),
            'plain' => new PlainTextExporter(),
            'ansi' => new AnsiExporter(($parsed['values']['color'] ?? true) !== false),
            default => throw new UsageError('bad value for --to'),
        };
        $exportKeys = ['smartTypography', 'urlPolicy', 'headingShift', 'extensions', 'profile'];
        if ($exportTarget === 'markdown') {
            $exportKeys[] = 'social';
        }
        $exportOptions = array_intersect_key($options, array_flip($exportKeys));
        // The command caps the losses itself, after its allow list.
        $exportOptions['maxLosses'] = PHP_INT_MAX;
        if ($exportTarget === 'markdown' && isset($options['roundtrip'])) {
            $exportOptions['roundtrip'] = $options['roundtrip'];
        }
        $export = $exporter->export($tree, (new CliOptions($exportOptions, null))->options);

        return self::exportResult(
            $parsed,
            $file,
            $display,
            $source,
            $options,
            $dependencies,
            $hasParseEntries,
            $export,
            $out,
            $err,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param array<string, mixed> $parseOptions
     *
     * @return array{\MarkupCarve\Carve\Ast\Node\Document, bool}
     */
    private static function exportInput(Document|string $input, array $parseOptions): array
    {
        if (!is_string($input)) {
            return [$input, false];
        }
        $result = Carve::parseWithDiagnostics($input, (new CliOptions($parseOptions, CliOptions::PARSE))->options);

        return [$result->tree, $result->diagnostics !== []];
    }
}
