<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Writer\CarveWriteError;

/**
 * The `carve` command: `render` (the default), `ast`, `diagnostics`, `lint`, `fmt` and `import` (`ImportCommand`),
 * with the option names, output and exit codes of the carve-js 0.2 command line.
 *
 * @internal
 */
final class Command
{
    use CommandOperations;
    use CommandOutput;

    /**
     * @var array<string, true>
     */
    private const COMMANDS = [
        'render' => true,
        'ast' => true,
        'diagnostics' => true,
        'lint' => true,
        'fix' => true,
        'flatten' => true,
        'fmt' => true,
        'migrate-ast' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const VALUED = [
        'include-root' => true,
        'rules' => true,
        'platforms' => true,
        'to' => true,
        'heading-ids' => true,
        'id-prefix' => true,
        'ignore' => true,
        'output' => true,
        'profile' => true,
        'url-policy' => true,
        'mode' => true,
        'labels' => true,
        'social' => true,
        'symbols' => true,
        'report-losses' => true,
        'report-includes' => true,
        'extensions' => true,
        'extension-options' => true,
        'view' => true,
    ];

    /**
     * The output formats of `render --to`.
     *
     * @var array<string, string>
     */
    private const ONE_HANDLERS = [
        'migrate-ast' => 'oneMigrateAst',
        'ast' => 'oneAst',
        'diagnostics' => 'oneDiagnostics',
        'fmt' => 'oneFormat',
        'flatten' => 'oneFlatten',
        'lint' => 'oneLint',
    ];

    /**
     * @var array<string>
     */
    private const RENDER_TARGETS = ['html', 'markdown', 'plain', 'ansi'];

    /**
     * @var array<string, true>
     */
    private const REPORTS = ['report-losses' => true, 'report-includes' => true];

    /**
     * Flags that set one option: `softBreak` and the count `headingShift` (C2-T-010), `allowLosses` one code per instance
     * (C2-T-027) and `maxLosses` (C2-T-029).
     *
     * @var array<string, string>
     */
    private const OPTION_FLAGS = [
        'soft-break' => 'softBreak',
        'heading-shift' => 'headingShift',
        'allow-loss' => 'allowLosses',
        'max-render-losses' => 'maxLosses',
        'id-prefix' => 'idPrefix',
    ];

    /**
     * @var array<string, true>
     */
    private const SWITCHES = [
        'json' => true,
        'llms' => true,
        'includes' => true,
        'strict' => true,
        'strict-losses' => true,
        'envelope' => true,
        'fix' => true,
        'from-ast' => true,
        'positions' => true,
        'raw-html' => true,
        'roundtrip' => true,
        'sections' => true,
        'smart-typography' => true,
        'source-lines' => true,
        'xhtml' => true,
        'color' => true,
        'strip-authored-style' => true,
        'upgrade' => true,
        'check' => true,
        'diff' => true,
        'normalize' => true,
        'align-tables' => true,
        'write' => true,
        'keep-layout' => true,
    ];

    /**
     * Flags refused with a wording of their own.
     *
     * @var array<string, string>
     */
    private const SCOPE_MESSAGES = ['--check' => 'unknown option --check', '--upgrade' => '--upgrade is for lint'];

    /**
     * @param array<string> $args
     * @param resource $in
     * @param resource $out
     * @param resource $err
     *
     * @return int 0 done, 1 a lint finding, a file `fmt --check` would change or a write loss, 2 a usage or input error.
     */
    public static function main(array $args, $in, $out, $err): int
    {
        // Git paths are opaque, even when they look like CLI switches.
        if (($args[0] ?? null) === 'git') {
            return (new GitCommand())->main(array_slice($args, 1), $out, $err);
        }
        if (self::hasFlag($args, '--version', '-V')) {
            return (new StandardOutput($out))->finish($err, 'carve-php ' . (Carve::version() ?? 'unknown') . "\n");
        }
        if ((new MergeCommand())->applies($args)) {
            return (new MergeCommand())->main(array_slice($args, 1), $out, $err);
        }
        if (self::hasFlag($args, '--help', '-h')) {
            $help = self::commandHelp($args[0] ?? null) ?? <<<'HELP'
Carve 0.2 command line

Usage: carve [command] [flags] [file ...]
       carve import --from FORMAT [flags] [file ...]
       carve merge [--json | --keep-layout] BASE OURS THEIRS
       carve git diff|merge ... (drivers that Git calls)

Commands: render (default), ast, diagnostics, lint, fix, flatten, fmt, import, merge, migrate-ast
Input: a file path or - for standard input; no file reads standard input.

Every command: --help (-h), --version (-V); every switch --NAME also has --no-NAME
Render: --to html|markdown|plain|ansi, --heading-ids MODE, --heading-shift N, --id-prefix PREFIX,
  --labels JSON, --mode interactive|static, --profile PROFILE,
  --raw-html, --roundtrip, --sections, --smart-typography, --xhtml (-x),
  --no-color (ANSI), --strip-authored-style (HTML),
  --social JSON, --soft-break newline|space|br, --source-lines,
  --symbols JSON, --url-policy JSON, --strict-losses,
  --allow-loss CODE, --max-render-losses N, --report-losses FILE
Render, AST, lint and fmt: --extensions JSON (standard extension names),
  --extension-options JSON (their renderer options by name)
AST: --view parsed|render, --positions, --no-positions, --envelope
Lint and fix: --rules JSON, --platforms JSON, --upgrade, --ignore FILE-ID,
  --strict, --json, --llms, --fix, --write
Fmt: --check, --diff, --write, --normalize, --align-tables, --from-ast
Import: --from markdown|gfm|djot|bbcode|html, --math --highlight --superscript --abbreviations (Markdown/GFM),
  --raw-html, --list-table, --adapter NAME,
  --strict-losses, --directory SOURCE --output TARGET (Markdown tree import)
Common file options: --output FILE (-o), --include-root DIR,
  --includes, --no-includes, --report-includes FILE
Other command options: --option NAME=JSON (except import and merge)

HELP;

            return (new StandardOutput($out))->finish($err, $help);
        }
        if (($args[0] ?? null) === 'import') {
            return ImportCommand::main(array_slice($args, 1), $in, $out, $err);
        }
        $log = new ErrorOutput($err);
        try {
            $status = self::execute($args, $in, $out, $log);
        } catch (CarveOptionError|UsageError|InputError|CarveInputError|CarveWriteError $e) {
            $status = $log->failWith($e);
        } finally {
            $log->flush();
        }

        return $log->close($status);
    }

    /**
     * @param array<string> $args
     * @param resource $in
     * @param resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     * @throws \MarkupCarve\Carve\CarveOptionError ! From the options the command passes on.
     * @throws \MarkupCarve\Carve\Cli\InputError ! From file and output handling.
     * @throws \MarkupCarve\Carve\CarveInputError ! From tree decoding.
     * @throws \MarkupCarve\Carve\Writer\CarveWriteError ! From checked writing.
     *
     * @return int
     */
    private static function execute(array $args, $in, $out, ErrorOutput $err): int
    {
        $parsed = self::parse($args);
        $files = array_map(
            static fn (string $file): InputFile => new InputFile($file),
            $parsed['files'] === [] ? ['-'] : $parsed['files'],
        );
        self::validateCombination($parsed);
        if (($parsed['values']['write'] ?? false) && in_array('-', array_column($files, 'path'), true)) {
            throw new UsageError('cannot write standard input in place');
        }
        $reports = array_map(
            static fn (string $path): ?WriteTarget => $path === '-' ? null : (new WriteTarget($path))->orStandardError(),
            array_filter(array_intersect_key($parsed['values'], self::REPORTS), is_string(...)),
        );
        [$status, $records, $includeRecords] = self::runFiles($parsed, $files, $in, $out, $err);
        if (($parsed['values']['llms'] ?? false) === true) {
            (new StandardOutput($out))->write((new LintSummary())->ofRecords($records, count($files)) . "\n");
        }
        if ($parsed['values']['json'] ?? false) {
            $json = (new ReportJson())->encode(['files' => $records], pretty: true);
            // The carve-js command line indents by two spaces.
            $halve = static fn (array $m): string => substr($m[0], 0, intdiv(strlen($m[0]), 2));
            (new StandardOutput($out))->write((string)preg_replace_callback('/^ +/m', $halve, $json) . "\n");
        }
        self::writeReports($reports, $records, $includeRecords, $err);

        return $status;
    }

    private static function commandHelp(?string $command): ?string
    {
        return $command === 'import' || isset(self::COMMANDS[$command ?? '']) ? (new CommandHelp())->text($command) : null;
    }

    /**
     * C2-T-008: `-h` and `-V` before `--` are `--help` and `--version`.
     *
     * @param array<string> $args
     * @param string $short
     * @param string $long
     */
    private static function hasFlag(array $args, string $long, string $short): bool
    {
        foreach ($args as $arg) {
            if ($arg === '--') {
                return false;
            }
            if ($arg === $long || $arg === $short) {
                return true;
            }
        }

        return false;
    }

    /**
     * The flags a command takes.
     *
     * @return array<string>
     */
    private static function commandFlags(string $command): array
    {
        return CliCatalog::get()->flagsOf($command);
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Cli\WriteTarget|null> $targets By flag in the order of the command line, null
     *   for standard error.
     * @param array<array<string, mixed>> $records
     * @param array<array<string, mixed>> $includeRecords
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    private static function writeReports(array $targets, array $records, array $includeRecords, ErrorOutput $err): void
    {
        foreach ($targets as $flag => $target) {
            $entries = $flag === 'report-includes' ? $includeRecords : $records;
            $report = (new ReportJson())->encode(['files' => $entries]) . "\n";
            if ($target === null) {
                $err->product($report);
            } elseif (!$target->write($report)) {
                throw new InputError($target->given . ': cannot be written', 'output-unwritable');
            }
        }
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param array<\MarkupCarve\Carve\Cli\InputFile> $files
     * @param resource $in
     * @param resource $out
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return array{int, array<array<string, mixed>>, array<array<string, mixed>>}
     */
    private static function runFiles(array $parsed, array $files, $in, $out, ErrorOutput $err): array
    {
        $path = $parsed['values']['output'] ?? null;
        $target = is_string($path) ? new OutputFile($path, $files, $in, $err) : null;
        $status = 0;
        $records = [];
        $includeRecords = [];
        try {
            foreach (array_values($files) as $index => $file) {
                $target?->begin($index);
                [$code, $record, $includeRecord] = self::one($parsed, $file, $in, $target ?? $out, $err);
                $status = max($status, $code);
                if ($record !== null) {
                    $records[] = $record;
                }
                if ($includeRecord !== null) {
                    $includeRecords[] = $includeRecord;
                }
            }
        } catch (InputError $e) {
            // C2-T-062, as carve-js: a run stopped by a failing file still summarizes the files before it. That failure is
            // the one to report, also where the summary cannot be written.
            if (($parsed['values']['llms'] ?? false) === true && $records !== []) {
                @fwrite($out, (new LintSummary())->ofRecords($records, count($files)) . "\n");
            }

            throw $e;
        } finally {
            $target?->finish();
        }

        return [$status, $records, $includeRecords];
    }

    /**
     * @param array<string> $args
     *
     * @return array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>}
     */
    private static function parse(array $args): array
    {
        // C2-T-049: `fix` is `lint --fix`.
        $first = isset($args[0], self::COMMANDS[$args[0]]) ? $args[0] : 'render';
        $parsed = [
            'command' => $first === 'fix' ? 'lint' : $first,
            'files' => [],
            'values' => $first === 'fix' ? ['fix' => true] : [],
            'options' => [],
        ];
        $given = [];
        $count = count($args);
        for ($i = isset($args[0], self::COMMANDS[$args[0]]) ? 1 : 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '--') {
                array_push($parsed['files'], ...array_slice($args, $i + 1));

                break;
            }
            if ($arg === '-' || !str_starts_with($arg, '-')) {
                $parsed['files'][] = $arg;

                continue;
            }
            $given[] = $arg;
            $i = self::option($args, $i, $parsed);
        }
        self::assertFlagScope($given, $parsed['command']);
        self::extensionFlags($parsed);

        return $parsed;
    }

    /**
     * @param array<string> $args
     * @param int $i
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return int The index of the last argument read.
     */
    private static function option(array $args, int $i, array &$parsed): int
    {
        $arg = $args[$i];
        if ($arg === '--option' || str_starts_with($arg, '--option=')) {
            self::namedOption($arg === '--option' ? ($args[$i + 1] ?? null) : substr($arg, 9), $parsed);

            return $arg === '--option' ? $i + 1 : $i;
        }
        $equals = strpos($arg, '=');
        [$name, $on] = self::flagName($arg);
        if ($on && (isset(self::VALUED[$name]) || isset(self::OPTION_FLAGS[$name]))) {
            self::valued($name, $equals !== false ? substr($arg, $equals + 1) : ($args[$i + 1] ?? null), $parsed);

            return $equals !== false ? $i : $i + 1;
        }
        if (!isset(self::SWITCHES[$name]) || $equals !== false) {
            throw new UsageError('unknown option ' . $arg);
        }
        self::applySwitch($parsed, $name, $on);

        return $i;
    }

    /**
     * C2-T-008: `--no-name` turns the switch `--name` off.
     *
     * @return array{string, bool} The name, and false for the `--no-` form; an empty name for an unknown short flag.
     */
    private static function flagName(string $arg): array
    {
        if (!str_starts_with($arg, '--')) {
            return [CliCatalog::get()->longName($arg) ?? '', true];
        }
        $name = explode('=', substr($arg, 2), 2)[0];

        return str_starts_with($name, 'no-') ? [substr($name, 3), false] : [$name, true];
    }

    /**
     * C2-T-008: a flag that the command does not list is refused.
     *
     * @param array<string> $given The flags as written.
     * @param string $command
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function assertFlagScope(array $given, string $command): void
    {
        if ($given === []) {
            return;
        }
        $flags = self::commandFlags($command);
        foreach ($given as $arg) {
            if (!in_array(self::flagName($arg)[0], $flags, true)) {
                throw new UsageError(self::SCOPE_MESSAGES[$arg] ?? 'unknown flag ' . explode('=', $arg, 2)[0] . ' for ' . $command);
            }
        }
    }

    /**
     * @param string|null $setting
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    private static function namedOption(?string $setting, array &$parsed): void
    {
        if ($setting === null || !str_contains($setting, '=')) {
            throw new UsageError('--option takes NAME=JSON');
        }
        [$key, $value] = explode('=', $setting, 2);
        if ($key === '') {
            throw new UsageError('--option takes NAME=JSON');
        }
        $parsed['options'][$key] = self::json('option', $value, $key);
        $parsed['values']['option'] = [...(array)($parsed['values']['option'] ?? []), $key];
    }

    /**
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     * @param bool $on
     * @param string $name
     */
    private static function applySwitch(array &$parsed, string $name, bool $on): void
    {
        if ($name === 'strict-losses') {
            $parsed['options']['strictLosses'] = $on;
        } elseif ($name === 'strip-authored-style') {
            $parsed['options']['stripAuthoredStyle'] = $on;
        } elseif ($name === 'align-tables') {
            $parsed['options']['alignTables'] = $on;
        } elseif ($name === 'normalize' || $name === 'upgrade') {
            $parsed['options'][$name] = $on;
        } elseif ($name === 'color') {
            $parsed['values']['color'] = $on;
        } elseif (in_array($name, ['raw-html', 'roundtrip', 'sections', 'smart-typography', 'source-lines', 'xhtml'], true)) {
            $key = str_replace('-', '', ucwords($name, '-'));
            $parsed['options'][lcfirst($key)] = $on;
        } else {
            $parsed['values'][$name] = $on;
        }
    }

    /**
     * The output format of `render --to`.
     *
     * @param string $value
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError For an unknown format.
     *
     * @return string
     */
    private static function renderTarget(string $value): string
    {
        if (!in_array($value, self::RENDER_TARGETS, true)) {
            throw new UsageError('unknown output format ' . $value . ' for --to; known formats: ' . implode(', ', self::RENDER_TARGETS));
        }

        return $value;
    }

    /**
     * @param string $name
     * @param string|null $value
     * @param array{command: string, files: array<string>, values: array<string, mixed>, options: array<string, mixed>} $parsed
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return void
     */
    private static function valued(string $name, ?string $value, array &$parsed): void
    {
        if (isset(self::OPTION_FLAGS[$name])) {
            self::optionFlag($name, $value, $parsed['options']);

            return;
        }
        if ($value === null) {
            throw new UsageError('missing value for --' . $name);
        }
        if ($name === 'heading-ids') {
            $parsed['options']['headingIds'] = $value;

            return;
        }
        if ($name === 'ignore') {
            $ignore = $parsed['values']['ignore'] ?? [];
            $parsed['values']['ignore'] = is_array($ignore) ? [...$ignore, $value] : [$value];

            return;
        }
        if ($name === 'output') {
            $parsed['values']['output'] = $value;

            return;
        }
        if ($name === 'profile') {
            $parsed['options']['profile'] = $value;

            return;
        }
        if ($name === 'mode') {
            $parsed['options']['mode'] = $value;

            return;
        }
        if (in_array($name, ['labels', 'platforms', 'rules', 'social', 'symbols'], true)) {
            $parsed['options'][$name] = self::json($name, $value);

            return;
        }
        if ($name === 'url-policy') {
            $parsed['options']['urlPolicy'] = self::json($name, $value);

            return;
        }
        if (in_array($name, ['report-losses', 'report-includes', 'extensions', 'extension-options', 'view'], true)) {
            // The reports keep the order of the flags, and only the last of two equal flags counts (C2-T-009, C2-T-015).
            unset($parsed['values'][$name]);
            $parsed['values'][$name] = $value;

            return;
        }
        $parsed['values'][$name] = $name === 'to' ? self::renderTarget($value)
            : ($name === 'include-root' ? $value : self::json($name, $value));
    }

    /**
     * @internal Shared with `ImportCommand`.
     *
     * @param string $name A key of `OPTION_FLAGS`.
     * @param string|null $value
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     *
     * @return void
     */
    public static function optionFlag(string $name, ?string $value, array &$options): void
    {
        if ($value === null) {
            throw new UsageError('missing value for --' . $name);
        }
        $option = self::OPTION_FLAGS[$name];
        if ($option === 'allowLosses') {
            $list = $options[$option] ?? [];
            $list = is_array($list) ? $list : [];
            $list[] = $value;
            $options[$option] = $list;
        } elseif ($option === 'maxLosses' || $option === 'headingShift') {
            if (preg_match('/^(0|[1-9][0-9]*)$/', $value) !== 1) {
                throw new UsageError('--' . $name . ' takes a count');
            }
            $options[$option] = (int)$value;
        } else {
            $options[$option] = $value;
        }
    }
}
