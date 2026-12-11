<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Html\SmallSource;
use MarkupCarve\Carve\Html\SourceRoute;
use MarkupCarve\Carve\Include\ArrayFileResolver;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Utf8;

/**
 * A cohesive part of the CLI command.
 *
 * @internal
 */
trait CommandOutput
{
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
     * @param bool $hasParseEntries
     * @param \MarkupCarve\Carve\Export\ExportResult $export
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function exportResult(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        array $dependencies,
        bool $hasParseEntries,
        ExportResult $export,
        $out,
        $err,
    ): array {
        $allowed = $options['allowLosses'] ?? [];
        $losses = array_values(array_filter(
            $export->diagnostics,
            static fn (Diagnostic $d): bool => !in_array($d->code->value, is_array($allowed) ? $allowed : [], true),
        ));
        $strictLoss = ($options['strictLosses'] ?? false) && $losses !== [];
        $limit = $options['maxLosses'] ?? 100;
        $suppressed = max(0, count($losses) - (is_int($limit) ? $limit : 100));
        $retained = array_slice($losses, 0, is_int($limit) ? $limit : 100);
        if ($strictLoss) {
            fwrite($err, "carve[render-loss]: rendering lost content\n");
        } else {
            self::product($export->output, $out);
        }
        self::report([$display, $source, self::root($parsed, $file)], $retained, false, $err);
        $record = self::report([$display, $source, self::root($parsed, $file)], $retained, true, $err)
            ?? ['file' => $display, 'diagnostics' => [], 'suppressed' => 0];
        $record['suppressed'] = $suppressed;

        return [
            $strictLoss || (($parsed['values']['strict'] ?? false) && ($hasParseEntries || $losses !== [])) ? 1 : 0, $record,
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
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param resource $out
     * @param resource $err
     *
     * @return array<mixed>
     */
    private static function oneHtml(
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
        $transforms = [];
        $extensions = $options['extensions'] ?? [];
        foreach (is_array($extensions) ? $extensions : [] as $extension) {
            if ($extension instanceof Bundle) {
                array_push($transforms, ...$extension->transforms());
            }
        }
        $strict = (bool)($parsed['values']['strict'] ?? false);
        $result = is_string($input)
            ? self::sourceResult($input, $options, $strict, array_key_exists('includes', $parsed['options'])) : null;
        if ($result === null) {
            $typed = new CliOptions($options, CliOptions::RENDER);
            // Without bundle transforms this is the same render; that entry also reads includes on the readonly path.
            $result = $transforms === []
                ? Carve::renderWithDiagnostics($input, $typed->options, $typed->host)
                : Carve::renderWithDocumentTransforms($input, $transforms, $typed->options, $typed->host);
        }
        $losses = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss,
        ));
        $strictLoss = ($options['strictLosses'] ?? false)
            && ($losses !== [] || ($result->suppressedDiagnostics > 0 && $result->html === ''));
        if ($strictLoss) {
            fwrite($err, "carve[render-loss]: rendering lost content\n");
        } else {
            self::product($result->html . "\n", $out);
        }
        self::report([$display, $source, self::root($parsed, $file)], $losses, false, $err);
        $record = self::report([$display, $source, self::root($parsed, $file)], $losses, true, $err)
            ?? ['file' => $display, 'diagnostics' => [], 'suppressed' => 0];
        $record['suppressed'] = $result->suppressedDiagnostics;

        return [
            $strictLoss || ($strict && $result->diagnostics !== []) ? 1 : 0, $record,
            isset($parsed['values']['report-includes']) ? ['file' => $display, 'dependencies' => $dependencies] : null,
        ];
    }

    /**
     * The implicit file resolver changes nothing until an include opener appears. Default source render can therefore
     * use the internal source route without first constructing readonly nodes.
     *
     * @param string $input
     * @param array<string, mixed> $options The validated CLI render options.
     * @param bool $strict
     * @param bool $explicitIncludes
     */
    private static function sourceResult(string $input, array $options, bool $strict, bool $explicitIncludes): ?RenderResult
    {
        if (
            $explicitIncludes || ($options !== [] && array_keys($options) !== ['includes'])
            || (str_contains($input, '+') && !SourceRoute::internal($input))
        ) {
            return null;
        }
        $hasInclude = str_contains($input, '{{') && str_contains($input, '}}');
        $plain = $hasInclude ? null : (new SmallSource())->render($input, $strict);

        return $plain === null ? Engine::renderWithDiagnostics($input, $hasInclude ? $options : [], parseEntries: $strict)
            : new RenderResult($plain, []);
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param resource $out
     * @param resource $err
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    private static function lintFile(array $parsed, string $file, string $display, string $source, array $options, $out, $err): array
    {
        $lint = array_filter(
            ['includes' => $options['includes'] ?? null] + self::lintOptions($parsed),
            static fn (mixed $v): bool => $v !== null,
        );
        $fix = $parsed['values']['fix'] ?? false;
        if ($fix) {
            $counts = [];
            $fixed = Fixer::fix($source, $lint, $counts);
            $fixed = Utf8::repair($fixed);
            if ($parsed['values']['write'] ?? false) {
                if ($fixed !== $source && @file_put_contents($file, $fixed) === false) {
                    throw new InputError($file . ': cannot be written', 'output-unwritable');
                }
            } else {
                self::product($fixed, $out);
            }
            self::writeFixedCounts($counts, $display, $err);
            $source = $fixed;
        }
        $ignore = (array)($parsed['values']['ignore'] ?? []);
        $entries = array_values(array_filter(
            Carve::lint($source, (new CliOptions($lint, CliOptions::LINT))->options),
            static fn (Diagnostic $d): bool => !in_array($d->file ?? $display, $ignore, true) && !in_array($display, $ignore, true),
        ));
        $failed = array_filter(
            $entries,
            static fn (Diagnostic $d): bool => ($parsed['values']['strict'] ?? false) || $d->severity !== Severity::Hint,
        ) !== [];
        // C2-T-062: `--llms` keeps the record for the run summary and writes no lines.
        $report = self::report(
            [$display, $source, self::root($parsed, $file)],
            $entries,
            (bool)($parsed['values']['json'] ?? false) || (bool)($parsed['values']['llms'] ?? false),
            $fix && !($parsed['values']['write'] ?? false) ? $err : $out,
        );

        return [$failed ? 1 : 0, $report];
    }

    /**
     * @param array<string, int> $counts
     * @param string $display
     * @param resource $err
     */
    private static function writeFixedCounts(array $counts, string $display, $err): void
    {
        foreach ($counts as $code => $count) {
            fwrite($err, $display . ': fixed ' . $code . ' ' . $count . "\n");
        }
    }

    /**
     * C2-W-100: the canonical form to standard output, in place with `--write`, or the first changed line with `--check`
     * and a unified diff with `--diff`, both with status 1 when a file would change.
     *
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param resource $out
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return int
     */
    private static function format(array $parsed, string $file, string $display, string $source, $out): int
    {
        $values = $parsed['values'];
        $options = ['normalize' => ($values['normalize'] ?? false) === true, 'alignTables' => ($values['align-tables'] ?? false) === true];
        $output = ($values['from-ast'] ?? false) === true
            ? self::writtenTree($source, $parsed['options'], $options['alignTables'])
            : Carve::format($source, (new CliOptions($options + $parsed['options'], CliOptions::FORMAT))->options);
        $changed = $output !== $source;
        $check = ($values['check'] ?? false) === true;
        $diff = ($values['diff'] ?? false) === true;
        $write = ($values['write'] ?? false) === true;
        if ($check && $changed && !$diff) {
            fwrite($out, self::firstChange($display, $source, $output));
        }
        if ($diff && $changed) {
            fwrite($out, self::unified($display, $source, $output));
        }
        if ($write && $changed && @file_put_contents($file, $output) === false) {
            throw new InputError($file . ': cannot be written');
        }
        if (!$check && !$diff && !$write) {
            self::product($output, $out);
        }

        return ($check || $diff) && $changed ? 1 : 0;
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function validateCombination(array $parsed): void
    {
        $v = $parsed['values'];
        $fix = $v['fix'] ?? false;
        if (($v['write'] ?? false) && $parsed['command'] === 'lint' && !$fix) {
            throw new UsageError('--write requires --fix');
        }
        if ($fix && ($v['json'] ?? false) && !($v['write'] ?? false)) {
            throw new UsageError('--json with --fix requires --write');
        }
        if (($v['llms'] ?? false) && (($v['json'] ?? false) || $fix)) {
            throw new UsageError('--llms cannot be combined with --json or --fix');
        }
        self::validateReportFormat($parsed);
        self::validateOutputCombination($parsed);
        $root = $v['include-root'] ?? null;
        if (is_string($root)) {
            (new IncludeRoot($root))->check();
        }
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function validateReportFormat(array $parsed): void
    {
        $v = $parsed['values'];
        if (
            $parsed['command'] === 'fmt' && (
            (($v['write'] ?? false) && (($v['check'] ?? false) || ($v['diff'] ?? false)))
            || (($v['check'] ?? false) && ($v['diff'] ?? false))
            || (($v['normalize'] ?? false) && ($v['from-ast'] ?? false))
            )
        ) {
            throw new UsageError('conflicting fmt flags');
        }
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function validateOutputCombination(array $parsed): void
    {
        $v = $parsed['values'];
        $destinations = [];
        foreach (['output', 'report-losses', 'report-includes'] as $flag) {
            $path = $v[$flag] ?? null;
            if (!is_string($path) || $path === '-') {
                continue;
            }
            $parent = realpath(dirname($path));
            $destination = ($parent === false ? dirname($path) : $parent) . '/' . basename($path);
            if (isset($destinations[$destination])) {
                throw new UsageError('output and report paths must differ');
            }
            $destinations[$destination] = true;
        }
        if (
            isset($v['output']) && $parsed['command'] === 'fmt'
            && (($v['write'] ?? false) || ($v['check'] ?? false) || ($v['diff'] ?? false))
        ) {
            throw new UsageError('--output conflicts with fmt write, check or diff');
        }
        $paths = [];
        foreach (['report-losses', 'report-includes', 'output'] as $flag) {
            $path = $v[$flag] ?? null;
            if (is_string($path) && $path !== '-') {
                $absolute = self::absoluteOutputPath($path);
                if (isset($paths[$absolute])) {
                    throw new UsageError('--' . $flag . ' shares a path with --' . $paths[$absolute]);
                }
                $paths[$absolute] = $flag;
            }
        }
    }

    private static function absoluteOutputPath(string $path): string
    {
        $cwd = getcwd();
        $absolute = str_starts_with($path, '/') ? $path : ($cwd === false ? '' : $cwd) . '/' . $path;
        $parts = [];
        foreach (explode('/', $absolute) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts);
    }

    /**
     * @param string $source
     * @param resource $out
     */
    private static function product(string $source, $out): void
    {
        fwrite($out, $source);
    }

    /**
     * @param array<string, mixed> $options
     * @param string $source
     * @param string $display
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param resource $out
     * @param resource $err
     */
    private static function flatten(string $source, array $options, string $display, array $parsed, $out, $err): int
    {
        $parseOptions = (new CliOptions($options, CliOptions::PARSE))->options;
        $result = Carve::parseWithDiagnostics($source, $parseOptions);
        $unresolved = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => str_starts_with($d->code->value, 'include-'),
        ));
        if ($unresolved !== []) {
            fwrite($err, "carve[include-unresolved]: {$display}: include did not expand\n");
            self::report([$display, $source, null], $unresolved, false, $err);

            return 1;
        }
        $sources = TypedSources::origin($result->tree)->includeSources ?? [];
        $flat = Carve::write((new IncludeSplice($sources))->document($result->tree));
        if (Carve::render($flat) !== Carve::render($source, (new CliOptions($options, CliOptions::RENDER))->options)) {
            fwrite($err, "carve[flatten-changed]: {$display}: flattened source renders differently\n");

            return 1;
        }
        self::product($flat, $out);

        return 0;
    }

    /**
     * C2-A-188: `fmt --from-ast` refuses the trees `render --from-ast` refuses, then writes the tree as read.
     *
     * @param string $json
     * @param array<string, mixed> $options
     * @param bool $alignTables
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return string
     */
    private static function writtenTree(string $json, array $options, bool $alignTables): string
    {
        $tree = json_decode($json, true, 100000);
        if (!is_array($tree) || ($tree['type'] ?? null) !== 'document') {
            throw new InputError('the input is not AST JSON', 'ast-json-invalid');
        }

        return Carve::write(self::typedTree($json, $options), new TypedOptions(alignTables: $alignTables));
    }

    /**
     * C2-X-003: a required extension that `--extensions` registers is known to the reader.
     *
     * @param string $json
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return \MarkupCarve\Carve\Ast\Node\Document
     */
    private static function typedTree(string $json, array $options): Document
    {
        try {
            return Carve::decodeTree($json, (new CliOptions(array_intersect_key($options, ['extensions' => true]), ['tree']))->options);
        } catch (CarveTreeError $error) {
            throw new InputError($error->getMessage(), 'ast-json-invalid');
        }
    }

    /**
     * @param array<string|int, mixed> $node
     */
    private static function removePositions(array &$node): void
    {
        unset($node['pos']);
        foreach ($node as &$value) {
            if (is_array($value)) {
                self::removePositions($value);
            }
        }
    }

    private static function firstChange(string $display, string $before, string $after): string
    {
        $old = explode("\n", $before);
        $new = explode("\n", $after);
        $at = 0;
        $lines = count($old);
        while ($at < $lines && $old[$at] === ($new[$at] ?? null)) {
            $at++;
        }
        $shown = $at >= min(count($old), count($new)) ? max(0, min(count($old), count($new)) - 1) : $at;
        $beforeLine = rtrim($old[$shown] ?? '', "\r");
        $afterLine = rtrim($new[$shown] ?? '', "\r");
        $plus = $at >= count($new) ? '+' : '+ ' . $afterLine;

        return $display . ':' . ($shown + 1) . "\n- " . $beforeLine . "\n" . $plus . "\n";
    }

    private static function unified(string $display, string $before, string $after): string
    {
        $left = explode("\n", $before);
        $right = explode("\n", $after);
        if (str_ends_with($before, "\n")) {
            array_pop($left);
        }
        if (str_ends_with($after, "\n")) {
            array_pop($right);
        }
        $lines = ['--- a/' . $display, '+++ b/' . $display, '@@ -1,' . count($left) . ' +1,' . count($right) . ' @@'];
        foreach ($left as $line) {
            $lines[] = '-' . $line;
        }
        foreach ($right as $line) {
            $lines[] = '+' . $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @return array<string, mixed>
     */
    private static function lintOptions(array $parsed): array
    {
        $out = [];
        foreach (['rules', 'platforms'] as $name) {
            if (array_key_exists($name, $parsed['values'])) {
                $out[$name] = $parsed['values'][$name];
            }
        }
        if ($parsed['values']['upgrade'] ?? false) {
            $out['upgrade'] = true;
        }
        if (isset($parsed['options']['headingIds'])) {
            $out['headingIds'] = $parsed['options']['headingIds'];
        }
        if (isset($parsed['options']['extensions'])) {
            $out['extensions'] = $parsed['options']['extensions'];
        }

        return $out;
    }

    /**
     * C2-N-004: a file entry expands includes under the directory of the file unless they are turned off; standard input
     * expands them only under a named root.
     *
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param string $file
     *
     * @return array<string, mixed>
     */
    private static function includes(array $parsed, string $file): array
    {
        $canonical = self::root($parsed, $file);
        if ($canonical === null) {
            return [];
        }
        $input = $file === '-' ? null : $file;
        $entry = $input === null ? false : realpath($input);
        $inside = $entry !== false && ($entry === $canonical || str_starts_with($entry, $canonical . '/'));
        $id = $entry === false ? null : ($inside ? ltrim(substr($entry, strlen($canonical)), '/') : $entry);

        return ['includes' => ['resolver' => ArrayFileResolver::closure($canonical), 'file' => $id]];
    }

    /**
     * The canonical include root of an entry, or null when includes are not expanded.
     *
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param string $file
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return string|null
     */
    private static function root(array $parsed, string $file): ?string
    {
        $root = $parsed['values']['include-root'] ?? null;
        $input = $file === '-' ? null : $file;
        if (($parsed['values']['includes'] ?? true) === false || ($root === null && $input === null)) {
            return null;
        }
        $canonical = realpath(is_string($root) ? $root : dirname((string)$input));
        if ($canonical === false) {
            throw new UsageError('include root is unavailable');
        }

        return $canonical;
    }

    /**
     * `FILE:LINE:COLUMN: SEVERITY CODE MESSAGE` per entry, or the JSON record of the file. A finding in an included file
     * (C2-N-087) is placed in that file and named by its id.
     *
     * @param array{0: string, 1: string, 2: string|null} $entry The display name, the source and the include root.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param bool $json
     * @param resource $out
     *
     * @return array<string, mixed>|null
     */
    private static function report(array $entry, array $entries, bool $json, $out): ?array
    {
        [$display, $source, $root] = $entry;
        $rows = [];
        $sources = [$display => $source];
        $positions = [];
        foreach ($entries as $finding) {
            [$name, $included] = self::reportSourceName($finding, $display, $root, $sources);
            $range = $finding->range;
            if ($range !== null) {
                $positions[$name] ??= ['offset' => 0, 'line' => 1, 'column' => 1];
                [$line, $column] = self::location($sources[$name], $range->startOffset, $positions[$name]);
            }
            if ($json) {
                // C2-T-020: `file` only names an included file; the command line places each include site in its file.
                $row = $finding->jsonSerialize();
                if ($included) {
                    $row['file'] = $name;
                } else {
                    unset($row['file']);
                }
                if ($range !== null) {
                    $row += ['line' => $line, 'column' => $column];
                }
                if ($finding->includedBy !== null) {
                    $row['includedBy'] = self::reportIncludeSites($finding->includedBy, $display, $root, $sources, $positions);
                }
                $rows[] = $row;

                continue;
            }
            $where = $name . ($range !== null ? ':' . $line . ':' . $column : '') . ': ';
            // C2-T-019: the include sites, from the top-level document inward.
            $chain = [];
            foreach (self::reportIncludeSites($finding->includedBy ?? [], $display, $root, $sources, $positions) as $site) {
                $at = isset($site['line'], $site['column']) ? ':' . $site['line'] . ':' . $site['column'] : '';
                $chain[] = ($site['file'] ?? $display) . $at;
            }
            $suffix = $chain === [] ? '' : ' (included from ' . implode(' > ', $chain) . ')';
            fwrite($out, $where . $finding->severity->value . ' ' . $finding->code->value . ' ' . $finding->message . $suffix . "
");
        }

        return $json ? ['file' => $display, 'diagnostics' => $rows, 'suppressed' => 0] : null;
    }

    /**
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $finding
     * @param string $display
     * @param string|null $root
     * @param array<string, string> $sources
     *
     * @return array{string, bool}
     */
    private static function reportSourceName(Diagnostic $finding, string $display, ?string $root, array &$sources): array
    {
        $included = $finding->file !== null && $root !== null && !str_starts_with($finding->file, '/');
        if (!$included) {
            return [$display, false];
        }
        $name = $finding->file;
        $sources[$name] ??= (string)@file_get_contents($root . '/' . $name);

        return [$name, true];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $sites
     * @param string|null $root
     * @param string $display
     * @param array<string> $sources
     * @param array<array{offset: int, line: int, column: int}> $positions
     *
     * @return array<array{file?: string, range?: array{startOffset: int, endOffset: int}, line?: int, column?: int}>
     */
    private static function reportIncludeSites(array $sites, string $display, ?string $root, array &$sources, array &$positions): array
    {
        $rows = [];
        foreach ($sites as $site) {
            $row = $site->jsonSerialize();
            if ($site->range !== null) {
                $siteName = $site->file ?? $display;
                $sources[$siteName] ??= (string)@file_get_contents($root . '/' . $siteName);
                $positions[$siteName] ??= ['offset' => 0, 'line' => 1, 'column' => 1];
                $at = self::location($sources[$siteName], $site->range->startOffset, $positions[$siteName]);
                $row += ['line' => $at[0], 'column' => $at[1]];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param string $source
     * @param int $offset
     * @param array{offset: int, line: int, column: int} $position
     * @param int $work Adds the source bytes read to place this offset.
     *
     * @return array{0: int, 1: int} The line, and the column in characters.
     */
    public static function location(string $source, int $offset, array &$position, int &$work = 0): array
    {
        $offset = max(0, min($offset, strlen($source)));
        if ($offset < $position['offset']) {
            $position = ['offset' => 0, 'line' => 1, 'column' => 1];
        }
        $work += $offset - $position['offset'];
        $chunk = substr($source, $position['offset'], $offset - $position['offset']);
        $breaks = substr_count($chunk, "\n");
        if ($breaks > 0) {
            $position['line'] += $breaks;
            $position['column'] = mb_strlen(mb_scrub(substr($chunk, (int)strrpos($chunk, "\n") + 1), 'UTF-8'), 'UTF-8') + 1;
        } else {
            $position['column'] += mb_strlen(mb_scrub($chunk, 'UTF-8'), 'UTF-8');
            if ($position['offset'] < 3 && $offset >= 3 && str_starts_with($source, "\xEF\xBB\xBF")) {
                $position['column']--;
            }
        }
        $position['offset'] = $offset;

        return [$position['line'], $position['column']];
    }
}
