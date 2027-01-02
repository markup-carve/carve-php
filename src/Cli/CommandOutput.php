<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use JsonException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\EngineReplay;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\RenderFacts;
use MarkupCarve\Carve\Html\SourceRoute;
use MarkupCarve\Carve\Html\Typed\DiagnosedRender;
use MarkupCarve\Carve\Include\ArrayFileResolver;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\StrictLosses;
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
     *
     * @phpstan-return array{int, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param bool $hasParseEntries
     * @param \MarkupCarve\Carve\Export\ExportResult $export
     * @param \MarkupCarve\Carve\Cli\OutputFile|resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @return array<mixed>
     */
    private static function exportResult(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        bool $hasParseEntries,
        ExportResult $export,
        $out,
        ErrorOutput $err,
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
            $err->fail('render-loss', (new StrictLossGate($options))->message($display, count($losses)));
            $retained = (new StrictLosses(new EngineOptions()))->asErrors($retained);
        } else {
            self::product($export->output, $out);
        }
        self::report([$display, $source, self::root($parsed, $file)], $retained, false, $err);
        $record = self::report([$display, $source, self::root($parsed, $file)], $retained, true, $err)
            ?? ['file' => $display, 'diagnostics' => [], 'suppressed' => 0];
        $record['suppressed'] = $suppressed;

        return [
            $strictLoss || (($parsed['values']['strict'] ?? false) && ($hasParseEntries || $losses !== [])) ? 1 : 0, $record,
        ];
    }

    /**
     * @phpstan-param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @phpstan-return array{int, array<string, mixed>|null}
     *
     * @param array<string, mixed> $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param \MarkupCarve\Carve\Cli\OutputFile|resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @return array<mixed>
     */
    private static function oneHtml(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        Document|string $input,
        $out,
        ErrorOutput $err,
    ): array {
        $transforms = [];
        $extensions = $options['extensions'] ?? [];
        foreach (is_array($extensions) ? $extensions : [] as $extension) {
            if ($extension instanceof Bundle) {
                array_push($transforms, ...$extension->transforms());
            }
        }
        $strict = (bool)($parsed['values']['strict'] ?? false);
        $gate = new StrictLossGate($options);
        $options = $gate->renderOptions();
        $result = null;
        $facts = new RenderFacts();
        if (
            is_string($input) && (new SourceRoute())->cliAllowed(
                $input,
                array_keys($options),
                array_key_exists('includes', $parsed['options']),
                $file,
                array_key_exists('include-root', $parsed['values']),
            )
        ) {
            $plain = (new SourceRoute())->cliPlain($input, $strict);
            $result = $plain === null
                ? Engine::renderWithDiagnostics($input, $options, parseEntries: $strict, replay: new EngineReplay(facts: $facts))
                : new RenderResult($plain, []);
        }
        if ($result === null) {
            $typed = new CliOptions($options, CliOptions::RENDER);
            // Without bundle transforms this is the same render; that entry also reads includes on the readonly path.
            $render = new DiagnosedRender($facts);
            $result = $transforms === []
                ? $render->result($input, $typed->options, $typed->host)
                : $render->transformed($input, $transforms, $typed->options, $typed->host);
        }
        $losses = array_values(array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss));
        $strictLoss = $gate->refuses($losses);
        if ($strictLoss) {
            $err->fail('render-loss', $gate->message($display, count($losses)));
        } else {
            self::product($result->html . "\n", $out);
            if ($facts->escapedRawHtml) {
                $err->noteRawHtml();
            }
        }
        $kept = $gate->kept($losses);
        self::report([$display, $source, self::root($parsed, $file)], $kept, false, $err);
        $record = self::report([$display, $source, self::root($parsed, $file)], $kept, true, $err)
            ?? ['file' => $display, 'diagnostics' => [], 'suppressed' => 0];
        $record['suppressed'] = $result->suppressedDiagnostics + count($losses) - count($kept);

        return [
            $strictLoss || ($strict && $result->diagnostics !== []) ? 1 : 0, $record,
        ];
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param string $file
     * @param string $display
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Cli\OutputFile|resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    private static function lintFile(
        array $parsed,
        string $file,
        string $display,
        string $source,
        array $options,
        $out,
        ErrorOutput $err,
    ): array {
        $fix = $parsed['values']['fix'] ?? false;
        if ($fix) {
            $counts = [];
            $fixed = Fixer::fix($source, $options, $counts);
            $fixed = Utf8::repair($fixed);
            if ($parsed['values']['write'] ?? false) {
                if ($fixed !== $source && @file_put_contents($file, $fixed) === false) {
                    throw new InputError($display . ': cannot be written', 'output-unwritable');
                }
            } else {
                self::product($fixed, $out);
            }
            self::writeFixedCounts($counts, $display, $err);
            $source = $fixed;
        }
        $ignore = (array)($parsed['values']['ignore'] ?? []);
        $result = (new CarveEngine((new CliOptions($options, CliOptions::LINT))->options))->lintWithDiagnostics($source);
        $entries = array_values(array_filter(
            $result->diagnostics,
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
            $result->suppressedDiagnostics,
        );

        return [$failed ? 1 : 0, $report];
    }

    /**
     * @param array<string, int> $counts
     * @param string $display
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    private static function writeFixedCounts(array $counts, string $display, ErrorOutput $err): void
    {
        foreach ($counts as $code => $count) {
            $err->write($display . ': fixed ' . $code . ' ' . $count . "\n");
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
     * @param \MarkupCarve\Carve\Cli\OutputFile|resource $out
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return int
     */
    private static function format(array $parsed, string $file, string $display, string $source, $out): int
    {
        $values = $parsed['values'];
        $output = ($values['from-ast'] ?? false) === true
            ? self::writtenTree($source, $parsed['options'])
            : Carve::format($source, (new CliOptions($parsed['options'], CliOptions::FORMAT))->options);
        $changed = $output !== $source;
        $check = ($values['check'] ?? false) === true;
        $diff = ($values['diff'] ?? false) === true;
        $write = ($values['write'] ?? false) === true;
        if ($check && $changed && !$diff) {
            self::product(self::firstChange($display, $source, $output), $out);
        }
        if ($diff && $changed) {
            self::product(self::unified($display, $source, $output), $out);
        }
        if ($write && $changed && @file_put_contents($file, $output) === false) {
            throw new InputError($display . ': cannot be written');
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
            || (($parsed['options']['normalize'] ?? false) && ($v['from-ast'] ?? false))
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
        if (
            isset($v['output']) && $parsed['command'] === 'fmt'
            && (($v['write'] ?? false) || ($v['check'] ?? false) || ($v['diff'] ?? false))
        ) {
            throw new UsageError('--output conflicts with fmt write, check or diff');
        }
        $flags = ['report-losses' => true, 'report-includes' => true, 'output' => true];
        $given = array_filter(array_intersect_key(array_replace($flags, $v), $flags), is_string(...));
        // A stream wrapper is refused here, before `ReportPaths` asks for the files behind the paths.
        $files = array_map(
            static fn (string $path): FilePath => new FilePath($path, 'php://stdout'),
            array_filter($given, static fn (string $path): bool => $path !== '-'),
        );
        $reports = array_diff_key($given, ['output' => true]);
        if ($reports !== []) {
            (new ReportPaths())->check($reports, $given['output'] ?? null, $parsed['files']);
        }
        $paths = [];
        foreach ($files as $flag => $file) {
            foreach ($paths as $other => $taken) {
                if ($file->collidesWith($taken)) {
                    throw new UsageError('--' . $flag . ' shares a path with --' . $other);
                }
            }
            $paths[$flag] = $file;
        }
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Cli\OutputFile|\MarkupCarve\Carve\Cli\ErrorOutput|resource $out
     */
    private static function product(string $source, $out): void
    {
        if ($out instanceof OutputFile || $out instanceof ErrorOutput) {
            $out->write($source);
        } else {
            (new StandardOutput($out))->write($source);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param string $source
     * @param string $display
     * @param string|null $root The include root.
     * @param \MarkupCarve\Carve\Cli\OutputFile|resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    private static function flatten(string $source, array $options, string $display, ?string $root, $out, ErrorOutput $err): int
    {
        $given = (new CliOptions($options, CliOptions::RENDER))->options;
        // A claimed block records its source with the directive, so the blocks are written as the source has them.
        $unclaimed = ['extensions' => []] + $options;
        $result = Carve::parseWithDiagnostics($source, (new CliOptions($unclaimed, CliOptions::PARSE))->options);
        $unresolved = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => isset(Tables::INCLUDE_CAUSE_CODES[$d->code->value]),
        ));
        if ($unresolved !== []) {
            $err->fail('include-unresolved', "{$display}: include did not expand");
            self::report([$display, $source, $root], $unresolved, false, $err);

            return 1;
        }
        $sources = TypedSources::origin($result->tree)->includeSources ?? [];
        $flat = Carve::write((new IncludeSplice($sources))->document($result->tree));
        // C2-T-048: an extension may leave out what the plain render shows, and the other way round.
        $renders = [(new CliOptions($unclaimed, CliOptions::RENDER))->options];
        if (($options['extensions'] ?? []) !== []) {
            $renders[] = $given;
        }
        foreach ($renders as $render) {
            if (Carve::render($flat, $render) !== Carve::render($source, $render)) {
                $err->fail('flatten-changed', "{$display}: flattened source renders differently");

                return 1;
            }
        }
        self::product($flat, $out);

        return 0;
    }

    /**
     * C2-A-188: `fmt --from-ast` refuses the trees `render --from-ast` refuses, then writes the tree as read.
     *
     * @param string $json
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return string
     */
    private static function writtenTree(string $json, array $options): string
    {
        try {
            $tree = DeepJson::decode($json, true);
        } catch (JsonException) {
            $tree = null;
        }
        if (!is_array($tree) || ($tree['type'] ?? null) !== 'document') {
            throw new InputError('the input is not AST JSON', 'ast-json-invalid');
        }
        // The arrays take several times the memory of the typed tree the write reads.
        unset($tree);

        $typed = (new CliOptions($options, CliOptions::FORMAT))->options;

        return Carve::write(self::typedTree($json, $options), new TypedOptions(alignTables: $typed->alignTables));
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
        $canonical = realpath(is_string($root) ? (new FilePath($root))->path : dirname((string)$input));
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
     * @param \MarkupCarve\Carve\Cli\OutputFile|\MarkupCarve\Carve\Cli\ErrorOutput|resource $out
     * @param int $suppressed The entries a cap held back (C2-T-021).
     *
     * @return array<string, mixed>|null
     */
    private static function report(array $entry, array $entries, bool $json, $out, int $suppressed = 0): ?array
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
            $line = $where . $finding->severity->value . ' ' . $finding->code->value . ' ' . $finding->message . $suffix . "
";
            self::product($line, $out);
        }

        return $json ? ['file' => $display, 'diagnostics' => $rows, 'suppressed' => $suppressed] : null;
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
