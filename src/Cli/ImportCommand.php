<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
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
 * `carve import --from=html [--raw-html] [FILE]`, as the `import` command of the carve-js 0.2 command line: the canonical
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
        try {
            [$from, $options, $files, $output, $directory, $report] = self::parse($args);
            self::validatePaths($output, $report);
        } catch (CarveOptionError|UsageError $e) {
            return self::fail($err, 'usage', $e->getMessage(), 2);
        }
        if ($from === null || count($files) > 1) {
            return self::fail($err, 'usage', 'import requires --from=markdown|gfm|djot|bbcode|html and at most one file', 2);
        }
        $format = ImportFormat::tryFrom($from);
        if ($format === null) {
            return self::fail($err, 'usage', 'import requires --from=markdown|gfm|djot|bbcode|html and at most one file', 2);
        }
        if ($directory !== null) {
            if (
                $format !== ImportFormat::Gfm || $output === null || $files !== []
                || $options !== ['rawHtml' => false]
            ) {
                return self::fail($err, 'usage', 'directory import requires --from gfm --directory SOURCE --output TARGET', 2);
            }
            try {
                $counts = DirectoryImport::run($directory, $output);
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
        $file = $files[0] ?? '-';
        $html = $file === '-' ? StdinReader::read($in) : @file_get_contents($file);
        $display = $file === '-' ? '<stdin>' : $file;
        if ($html === false) {
            return self::fail($err, 'input-unreadable', $display . ': cannot be read', 2);
        }
        try {
            // carve-php#5965: the command line writes only the source, so it skips the tree check the library keeps.
            $result = self::importInput($html, $format, $options);
        } catch (CarveOptionError|UsageError $e) {
            return self::fail($err, 'usage', $e->getMessage(), 2);
        } catch (ImportInputError|ImportLimitError $e) {
            return self::fail($err, 'import-input-invalid', $display . ': ' . $e->getMessage(), 2);
        } catch (CarveTreeError $e) {
            // An engine defect: the importer built a tree the reader refuses (C2-M-001).
            return self::fail($err, 'import-tree-invalid', $display . ': ' . $e->getMessage(), 1);
        }

        return self::finish($result, $options, $display, [$format, $html], $output, $report, $out, $err);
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
        $math = self::dialectFlag($options, 'math', $from);
        $highlight = self::dialectFlag($options, 'highlight', $from);
        $superscript = self::dialectFlag($options, 'superscript', $from);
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
                math: $math,
                highlight: $highlight,
                superscript: $superscript,
                abbreviations: $abbreviations,
            );
    }

    /**
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Option\ImportFormat $from
     * @param string $name
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function dialectFlag(array &$options, string $name, ImportFormat $from): bool
    {
        $present = array_key_exists($name, $options);
        $value = $present ? $options[$name] : false;
        if (!is_bool($value)) {
            throw new UsageError('option ' . $name . ': not a boolean');
        }
        if ($present && !in_array($from, self::MARKDOWN_FORMATS, true)) {
            throw new UsageError('option ' . $name . ': Markdown or GFM only');
        }
        unset($options[$name]);

        return $value;
    }

    private static function validatePaths(?string $output, ?string $report): void
    {
        if ($output === null || $report === null || $output === '-' || $report === '-') {
            return;
        }
        $outputParent = realpath(dirname($output));
        $reportParent = realpath(dirname($report));
        if (
            $outputParent !== false && $reportParent !== false
            && $outputParent . '/' . basename($output) === $reportParent . '/' . basename($report)
        ) {
            throw new UsageError('--output shares a path with --report-losses');
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\ImportResult $result
     * @param array<string, mixed> $options
     * @param string $display
     * @param array{\MarkupCarve\Carve\Option\ImportFormat, string} $input The format and the input, for the
     *   line and column of an entry with a range.
     * @param string|null $output
     * @param string|null $report
     * @param resource $out
     * @param resource $err
     *
     * @return int
     */
    private static function finish(
        ImportResult $result,
        array $options,
        string $display,
        array $input,
        ?string $output,
        ?string $report,
        $out,
        $err,
    ): int {
        $losses = HtmlImporter::sourceRefusals($result->diagnostics);
        if (($options['strictLosses'] ?? false) && HtmlImporter::lossFlags($result)->unallowed) {
            self::fail($err, 'render-loss', $display . ': import reported a loss', 1);
            self::writeDiagnostics($result, $display, $input, $err);

            return max(1, self::writeReport($result, $display, $input, $report, $err));
        }
        if ($losses !== [] || HtmlImporter::lossFlags($result)->refusesSource) {
            $named = array_map(static fn (Diagnostic $d): string => $d->code->value . ' at ' . ($d->path ?: '/'), $losses);
            $reason = $named === [] ? 'a writer-refused loss was suppressed' : implode(', ', $named);
            self::fail($err, 'writer-refused', $display . ': ' . $reason, 1);
            self::writeDiagnostics($result, $display, $input, $err);

            return max(1, self::writeReport($result, $display, $input, $report, $err));
        }
        // C2-T-019: a diagnostic line, so `carve[...]:` stays the failure line of C2-T-039.
        self::writeDiagnostics($result, $display, $input, $err);
        $status = self::writeProduct($result->source, $output, $out, $err);

        return max($status, self::writeReport($result, $display, $input, $report, $err));
    }

    /**
     * @param \MarkupCarve\Carve\Import\ImportResult $result
     * @param string $display
     * @param array{\MarkupCarve\Carve\Option\ImportFormat, string} $input
     * @param string|null $report
     * @param resource $err
     */
    private static function writeReport(ImportResult $result, string $display, array $input, ?string $report, $err): int
    {
        if ($report === null) {
            return 0;
        }
        $entries = [];
        $position = ['offset' => 0, 'line' => 1, 'column' => 1];
        foreach ($result->diagnostics as $entry) {
            if ($entry->channel === Channel::ImportAssessment) {
                continue;
            }
            $data = $entry->jsonSerialize();
            $at = self::placed($entry, $input);
            if ($at !== null) {
                [$data['line'], $data['column']] = Command::location($input[1], $at, $position);
            }
            $entries[] = $data;
        }
        $record = ['files' => [['file' => $display, 'diagnostics' => $entries, 'suppressed' => $result->suppressedDiagnostics]]];
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if ($report === '-') {
            fwrite($err, $json);
        } elseif (@file_put_contents($report, $json) === false) {
            return self::fail($err, 'output-unwritable', $report . ': cannot be written', 2);
        }

        return 0;
    }

    /**
     * The entry's start offset where it points into the input. The hub's other offsets point into the HTML it built; an
     * entry it reports at an input line carries that line (carve#7238).
     *
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     * @param array{\MarkupCarve\Carve\Option\ImportFormat, string} $input
     */
    private static function placed(Diagnostic $entry, array $input): ?int
    {
        $placed = $input[0] === ImportFormat::Html || $input[0] === ImportFormat::Bbcode || $entry->sourceLine !== null;

        return $placed ? $entry->range?->startOffset : null;
    }

    /**
     * @param \MarkupCarve\Carve\Import\ImportResult $result
     * @param string $display
     * @param array{\MarkupCarve\Carve\Option\ImportFormat, string} $input
     * @param resource $err
     */
    private static function writeDiagnostics(ImportResult $result, string $display, array $input, $err): void
    {
        $position = ['offset' => 0, 'line' => 1, 'column' => 1];
        foreach ($result->diagnostics as $entry) {
            if ($entry->channel === Channel::ImportAssessment) {
                continue;
            }
            $where = $display;
            $at = self::placed($entry, $input);
            if ($at !== null) {
                [$line, $column] = Command::location($input[1], $at, $position);
                $where .= ':' . $line . ':' . $column;
            }
            fwrite($err, $where . ': ' . $entry->severity->value . ' ' . $entry->code->value . ' ' . $entry->message . "\n");
        }
    }

    /**
     * @param string $source
     * @param string|null $path
     * @param resource $out
     * @param resource $err
     */
    private static function writeProduct(string $source, ?string $path, $out, $err): int
    {
        if ($path === null) {
            fwrite($out, $source);

            return 0;
        }
        if (@file_put_contents($path, $source) === false) {
            return self::fail($err, 'output-unwritable', $path . ': cannot be written', 2);
        }

        return 0;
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
     * @param resource $err
     * @param string $category
     * @param string $message
     * @param int $status
     *
     * @return int
     */
    private static function fail($err, string $category, string $message, int $status): int
    {
        fwrite($err, 'carve[' . $category . ']: ' . $message . "\n");

        return $status;
    }
}
