<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use Closure;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\Bbcode\BbcodeImporter;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Merge\JsonValue;
use MarkupCarve\Carve\Option\ImportFormat;
use RuntimeException;

/**
 * `carve import --from=html [--raw-html] [FILE...]`, as the `import` command of the carve-js 0.2 command line: the canonical
 * source on standard output, each diagnostic as `carve[CODE]: MESSAGE` on standard error. Exit 0, 1 when the writer
 * reports a refusing loss (C2-T-034), 2 on usage or input errors (C2-M-006, C2-W-101). Unlike the library, the command
 * line does not read the imported tree back (carve-php#5965).
 * Markdown, GFM and Djot go through the HTML hub; `--raw-html` applies to HTML only.
 */
/**
 * @phpstan-type ImportState array{
 *     from: string|null, options: array<string, mixed>, files: list<string>,
 *     output: string|null, directory: string|null, report: string|null
 * }
 *
 * @internal
 */
final class ImportCommand
{
    /**
     * The formats `math`, `highlight` and `abbreviations` apply to.
     *
     * @var array<\MarkupCarve\Carve\Option\ImportFormat>
     */
    private const MARKDOWN_FORMATS = [ImportFormat::Markdown, ImportFormat::Gfm];

    /**
     * The switches of `import` and the option each turns on.
     *
     * @var array<string, string>
     */
    private const NEGATED_SWITCHES = [
        'no-raw-html' => 'rawHtml',
        'no-strict-losses' => 'strictLosses',
        'no-list-table' => 'listTable',
        'no-math' => 'math',
        'no-highlight' => 'highlight',
        'no-superscript' => 'superscript',
        'no-abbreviations' => 'abbreviations',
    ];

    /**
     * @var array<string, string>
     */
    private const PATH_FLAGS = ['report-losses' => 'report', 'output' => 'output', 'directory' => 'directory'];

    /**
     * @var array<string, string>
     */
    private const FLAG_HANDLERS = [
        'from' => 'valueArgument',
        'adapter' => 'valueArgument',
        'allow-loss' => 'valueArgument',
        'max-render-losses' => 'valueArgument',
        'raw-html' => 'switchFlag',
        'math' => 'switchFlag',
        'highlight' => 'switchFlag',
        'superscript' => 'switchFlag',
        'abbreviations' => 'switchFlag',
        'strict-losses' => 'switchFlag',
        'list-table' => 'switchFlag',
        'no-list-table' => 'switchFlag',
        'no-raw-html' => 'switchFlag',
        'no-math' => 'switchFlag',
        'no-highlight' => 'switchFlag',
        'no-superscript' => 'switchFlag',
        'no-abbreviations' => 'switchFlag',
        'no-strict-losses' => 'switchFlag',
        'report-losses' => 'pathFlag',
        'output' => 'pathFlag',
        'directory' => 'pathFlag',
    ];

    /**
     * @var array<string, string>
     */
    private const SWITCHES = [
        '--raw-html' => 'rawHtml',
        '--strict-losses' => 'strictLosses',
        '--list-table' => 'listTable',
        '--math' => 'math',
        '--highlight' => 'highlight',
        '--superscript' => 'superscript',
        '--abbreviations' => 'abbreviations',
    ];

    /**
     * @param array<string> $args The arguments after `import`.
     * @param resource $in
     * @param resource $out
     * @param resource $err
     *
     * @return int
     */
    public static function main(array $args, $in, $out, $err): int
    {
        $log = new ErrorOutput($err);
        try {
            try {
                [$from, $options, $files, $output, $directory, $report] = self::parse($args);
                self::validatePaths($output, $report, $directory, $files);
                $inputs = array_map(static fn (string $file): InputFile => new InputFile($file), $files === [] ? ['-'] : $files);
            } catch (CarveOptionError|UsageError $e) {
                return self::fail($log, 'usage', $e->getMessage(), 2);
            }
            $format = ImportFormat::tryFrom($from ?? '');
            if ($format === null) {
                return self::fail($log, 'usage', 'import requires --from=markdown|gfm|djot|bbcode|html', 2);
            }
            if ($directory !== null) {
                if (
                    $format !== ImportFormat::Gfm || $output === null || $files !== []
                    || $options !== ['rawHtml' => false]
                ) {
                    return self::fail($log, 'usage', 'directory import requires --from gfm --directory SOURCE --output TARGET', 2);
                }

                return self::importDirectory($directory, $output, $report, $out, $log);
            }
            $losses = $report === null ? null : new ImportLossReport($report, $log);
            $import = static fn (InputFile $file) => self::importFile($file, $format, $options, $losses, $in, $log);

            return self::importFiles($inputs, $import, $output, $losses, $in, $out, $log);
        } finally {
            $log->flush();
        }
    }

    /**
     * C2-T-011, C2-T-017: the files in order, up to one that fails with status 2.
     *
     * @param array<\MarkupCarve\Carve\Cli\InputFile> $files
     * @param \Closure(\MarkupCarve\Carve\Cli\InputFile): array{int, string|null} $import `importFile()` with the options of the run.
     * @param string|null $output
     * @param \MarkupCarve\Carve\Cli\ImportLossReport|null $losses
     * @param resource $in
     * @param resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    private static function importFiles(
        array $files,
        Closure $import,
        ?string $output,
        ?ImportLossReport $losses,
        $in,
        $out,
        ErrorOutput $err,
    ): int {
        $target = $output === null ? null : new OutputFile($output, $files, $in);
        $status = 0;
        try {
            foreach (array_values($files) as $index => $file) {
                $target?->begin($index);
                [$code, $source] = $import($file);
                $status = max($status, $code);
                if ($source !== null) {
                    $target === null ? fwrite($out, $source) : $target->write($source);
                }
                if ($code === 2) {
                    // As the other commands: a stopped run writes no report.
                    $losses = null;

                    break;
                }
            }
            $target?->finish();
            $losses?->write();
        } catch (InputError $e) {
            return self::fail($err, $e->category, $e->getMessage(), 2);
        } catch (OutputError $e) {
            return self::fail($err, 'output-unwritable', $e->getMessage(), 2);
        }

        return $status;
    }

    /**
     * @param \MarkupCarve\Carve\Cli\InputFile $file
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Cli\ImportLossReport|null $losses
     * @param resource $in
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @return array{int, string|null} The status, and the source unless the file failed.
     */
    private static function importFile(
        InputFile $file,
        ImportFormat $format,
        array $options,
        ?ImportLossReport $losses,
        $in,
        ErrorOutput $err,
    ): array {
        $display = $file->display;
        try {
            $input = $file->read($in);
        } catch (InputError $e) {
            return [self::fail($err, $e->category, $e->getMessage(), 2), null];
        }
        try {
            // carve-php#5965: the command line writes only the source, so it skips the tree check the library keeps.
            $result = self::importInput($input, $format, $options);
        } catch (CarveOptionError|UsageError $e) {
            return [self::fail($err, 'usage', $e->getMessage(), 2), null];
        } catch (ImportInputError|ImportLimitError $e) {
            return [self::fail($err, 'import-input-invalid', $display . ': ' . $e->getMessage(), 2), null];
        } catch (CarveTreeError $e) {
            // An engine defect: the importer built a tree the reader refuses (C2-M-001).
            return [self::fail($err, 'import-tree-invalid', $display . ': ' . $e->getMessage(), 1), null];
        }
        $imported = new ImportedFile($display, $result, $format, $input);
        try {
            $losses?->add($imported);
        } catch (OutputError $e) {
            $status = self::fail($err, 'output-unwritable', $e->getMessage(), 2);
            self::writeDiagnostics($imported, $err);

            return [$status, null];
        }

        return self::finish($imported, (bool)($options['strictLosses'] ?? false), $err);
    }

    /**
     * @param string $source
     * @param string $output
     * @param string|null $report
     * @param resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    private static function importDirectory(string $source, string $output, ?string $report, $out, ErrorOutput $err): int
    {
        $losses = $report === null ? null : new ImportLossReport($report, $err);
        try {
            $counts = DirectoryImport::run($source, $output, $losses);
        } catch (OutputError $e) {
            return self::fail($err, 'output-unwritable', $e->getMessage(), 2);
        } catch (RuntimeException $e) {
            return self::fail($err, 'input-invalid', $e->getMessage(), 2);
        }
        fwrite(
            $out,
            $counts['files'] . ' file(s) converted; ' . $counts['assets'] . ' asset(s) copied; '
                . $counts['review'] . ' file(s) need review; ' . $counts['skipped'] . ' entry(s) skipped. Report: '
                . $counts['report'] . "\n",
        );

        return 0;
    }

    /**
     * @param string $input
     * @param \MarkupCarve\Carve\Option\ImportFormat $from
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     * @throws \MarkupCarve\Carve\CarveOptionError ! From the options the importer reads.
     * @throws \MarkupCarve\Carve\Import\ImportInputError ! From the format or HTML importer.
     * @throws \MarkupCarve\Carve\Import\ImportLimitError ! From the HTML node budget.
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! From the imported tree check.
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    private static function importInput(string $input, ImportFormat $from, array &$options): ImportResult
    {
        $flags = ['math' => false, 'highlight' => false, 'superscript' => false];
        foreach (array_keys($flags) as $name) {
            if (!array_key_exists($name, $options)) {
                continue;
            }
            $value = $options[$name];
            if (!is_bool($value)) {
                throw new UsageError('option ' . $name . ': not a boolean');
            }
            if (!in_array($from, self::MARKDOWN_FORMATS, true)) {
                throw new UsageError('option ' . $name . ': Markdown or GFM only');
            }
            $flags[$name] = $value;
            unset($options[$name]);
        }
        $abbreviations = $options['abbreviations'] ?? $from === ImportFormat::Gfm;
        if (!is_bool($abbreviations)) {
            throw new UsageError('option abbreviations: not a boolean');
        }
        if ($abbreviations && !in_array($from, self::MARKDOWN_FORMATS, true)) {
            throw new UsageError('option abbreviations: Markdown or GFM only');
        }
        unset($options['abbreviations']);
        if ($from === ImportFormat::Bbcode) {
            // C2-T-076: a BBCode import takes the loss options only.
            foreach (['rawHtml', 'listTable', 'adapter'] as $name) {
                if (($options[$name] ?? false) !== false) {
                    throw new UsageError('option ' . $name . ': HTML only');
                }
            }

            $losses = array_filter(array_intersect_key($options, BbcodeImporter::LOSS_OPTIONS), (new JsonValue())->isJson(...));

            return (new BbcodeImporter())->import($input, $losses, checksTree: false);
        }

        return $from === ImportFormat::Html
            ? HtmlImporter::import($input, $options, checksTree: false)
            : HubImporter::import(
                $input,
                $from,
                $options,
                checksTree: false,
                math: $flags['math'],
                highlight: $flags['highlight'],
                superscript: $flags['superscript'],
                abbreviations: $abbreviations,
            );
    }

    /**
     * @param string|null $output
     * @param string|null $report
     * @param string|null $directory
     * @param array<string> $files
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function validatePaths(?string $output, ?string $report, ?string $directory, array $files): void
    {
        if ($directory !== null) {
            // Folders: no standard stream can stand for them.
            array_map(static fn (string $path): FilePath => new FilePath($path), array_filter([$directory, $output], is_string(...)));
        }
        $file = static fn (?string $path): ?FilePath => $path === null || $path === '-' ? null : new FilePath($path, 'php://stdout');
        $product = $file($output);
        $losses = $file($report);
        if ($report !== null) {
            $folder = $directory === null ? null : (new FilePath($directory))->path;
            (new ReportPaths())->check(['report-losses' => $report], $output, $folder === null ? $files : [...$files, $folder]);
            if ($folder !== null) {
                (new ReportPaths())->checkFolder($report, $folder);
            }
        }
        if ($product !== null && $losses !== null && $product->collidesWith($losses)) {
            throw new UsageError('--output shares a path with --report-losses');
        }
    }

    /**
     * @param \MarkupCarve\Carve\Cli\ImportedFile $file
     * @param bool $strict
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @return array{int, string|null} The status, and the source unless the losses refuse it.
     */
    private static function finish(ImportedFile $file, bool $strict, ErrorOutput $err): array
    {
        $result = $file->result;
        $losses = HtmlImporter::sourceRefusals($result->diagnostics);
        if ($strict && HtmlImporter::lossFlags($result)->unallowed) {
            self::fail($err, 'render-loss', $file->name . ': import reported a loss', 1);
            self::writeDiagnostics($file, $err);

            return [1, null];
        }
        if ($losses !== [] || HtmlImporter::lossFlags($result)->refusesSource) {
            $named = array_map(static fn (Diagnostic $d): string => $d->code->value . ' at ' . ($d->path ?: '/'), $losses);
            $reason = $named === [] ? 'a writer-refused loss was suppressed' : implode(', ', $named);
            self::fail($err, 'writer-refused', $file->name . ': ' . $reason, 1);
            self::writeDiagnostics($file, $err);

            return [1, null];
        }
        // C2-T-019: a diagnostic line, so `carve[...]:` stays the failure line of C2-T-039.
        self::writeDiagnostics($file, $err);

        return [0, $result->source];
    }

    /**
     * @param \MarkupCarve\Carve\Cli\ImportedFile $file
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    private static function writeDiagnostics(ImportedFile $file, ErrorOutput $err): void
    {
        foreach ($file->losses() as [$entry, $at]) {
            $where = $file->name . ($at === null ? '' : ':' . $at[0] . ':' . $at[1]);
            $err->write($where . ': ' . $entry->severity->value . ' ' . $entry->code->value . ' ' . $entry->message . "\n");
        }
    }

    /**
     * @param array<string> $args
     *
     * @return array{0: string|null, 1: array<string, mixed>, 2: array<string>, 3: string|null, 4: string|null, 5: string|null}
     */
    private static function parse(array $args): array
    {
        /** @var ImportState $state */
        $state = [
            'from' => null,
            'options' => ['rawHtml' => false],
            'files' => [],
            'output' => null,
            'directory' => null,
            'report' => null,
        ];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            if ($args[$i] === '--') {
                array_push($state['files'], ...array_slice($args, $i + 1));

                break;
            }
            if (!self::parseArgument($args, $i, $state)) {
                return [null, [], [], null, null, null];
            }
        }

        return [$state['from'], $state['options'], $state['files'], $state['output'], $state['directory'], $state['report']];
    }

    /**
     * @phpstan-param array<mixed> $args
     * @phpstan-param array<mixed> $state
     */

    /**
     * @phpstan-param array<string> $args
     * @phpstan-param ImportState $state
     */
    private static function parseArgument(array $args, int &$i, array &$state): bool
    {
        $arg = $args[$i];
        if ($arg === '-o') {
            self::pathFlag('output', null, $args, $i, $state);

            return true;
        }
        if ($arg === '-' || !str_starts_with($arg, '-')) {
            $state['files'][] = $arg;

            return true;
        }
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $arg, $match) !== 1) {
            return false;
        }
        $name = $match[1];
        $handler = self::FLAG_HANDLERS[$name] ?? null;
        if ($handler === null || ($handler === 'switchFlag' && $arg !== '--' . $name)) {
            return false;
        }
        self::{$handler}($name, $match[2] ?? null, $args, $i, $state);

        return true;
    }

    /**
     * @phpstan-param array<mixed> $args
     * @phpstan-param array<mixed> $state
     */

    /**
     * @phpstan-param array<string> $args
     * @phpstan-param ImportState $state
     */
    private static function valueArgument(string $name, ?string $embedded, array $args, int &$i, array &$state): void
    {
        $state['from'] = self::valueFlag($name, $embedded ?? ($args[++$i] ?? null), $state['from'], $state['options']);
    }

    /**
     * @phpstan-param array<mixed> $args
     * @phpstan-param array<mixed> $state
     */

    /**
     * @phpstan-param array<string> $args
     * @phpstan-param ImportState $state
     */
    private static function switchFlag(string $name, ?string $embedded, array $args, int &$i, array &$state): void
    {
        $option = self::SWITCHES['--' . $name] ?? self::NEGATED_SWITCHES[$name];
        if (in_array($name, ['no-list-table', 'no-math', 'no-highlight', 'no-superscript'], true)) {
            // These options are refused for some formats even when off.
            unset($state['options'][$option]);

            return;
        }
        $state['options'][$option] = !isset(self::NEGATED_SWITCHES[$name]);
    }

    /**
     * @phpstan-param array<mixed> $args
     * @phpstan-param array<mixed> $state
     */

    /**
     * @phpstan-param array<string> $args
     * @phpstan-param ImportState $state
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function pathFlag(string $name, ?string $embedded, array $args, int &$i, array &$state): void
    {
        $value = $embedded ?? ($args[++$i] ?? null);
        if ($value === null) {
            throw new UsageError('missing value for --' . $name);
        }
        $state[self::PATH_FLAGS[$name]] = $value;
    }

    /**
     * A flag with a value: `--from`, `--adapter` (C2-M-102), and `--allow-loss` and `--max-render-losses`, which the
     * importer reads as allowLosses and maxLosses (C2-T-027, C2-T-029, C2-H-204, C2-H-205).
     *
     * @param string $name
     * @param string|null $value
     * @param string|null $from
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError ! From `Command::optionFlag()`.
     *
     * @return string|null The input format.
     */
    private static function valueFlag(string $name, ?string $value, ?string $from, array &$options): ?string
    {
        if ($name === 'from') {
            return $value ?? '';
        }
        if ($name === 'adapter') {
            $options['adapter'] = $value ?? '';
        } else {
            Command::optionFlag($name, $value, $options);
        }

        return $from;
    }

    /**
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     * @param string $category
     * @param string $message
     * @param int $status
     *
     * @return int
     */
    private static function fail(ErrorOutput $err, string $category, string $message, int $status): int
    {
        $err->fail($category, $message);

        return $status;
    }
}
