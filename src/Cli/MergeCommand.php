<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Merge\MergeError;
use MarkupCarve\Carve\Merge\MergeStatus;
use MarkupCarve\Carve\Writer\CarveWriteError;

/**
 * C2-T-065: `carve merge [--json] BASE OURS THEIRS`, a thin layer on `Carve::mergeTree()`.
 *
 * @internal
 */
final class MergeCommand
{
    /**
     * @var string
     */
    private const USAGE = "Usage: carve merge [--json] BASE OURS THEIRS\nAll three files are required.\nFlags: --help, --json, --version\n";

    /**
     * Whether the arguments name the merge command: a first operand `merge` is a file name only when such a file
     * exists and fewer than three operands follow it.
     *
     * @param array<string> $args
     */
    public static function applies(array $args): bool
    {
        if (($args[0] ?? null) !== 'merge') {
            return false;
        }
        $operands = array_filter(array_slice($args, 1), static fn (string $arg): bool => !str_starts_with($arg, '-'));

        return !is_file('merge') || count($operands) >= 3;
    }

    /**
     * @param array<string> $args The arguments after `merge`.
     * @param resource $out
     * @param resource $err
     */
    public static function main(array $args, $out, $err): int
    {
        try {
            [$json, $files, $help] = self::parse($args);
            if ($help) {
                fwrite($out, self::USAGE);

                return 0;
            }
            [$base, $ours, $theirs] = array_map(self::read(...), $files);
            $result = Carve::mergeTree($base, $ours, $theirs);
            if ($result->status === MergeStatus::Conflicted) {
                // C2-T-065: both streams are buffered until the result is known.
                if ($json) {
                    fwrite($out, self::json($result) . "\n");
                }
                fwrite($err, "carve[merge-conflict]: tree changes conflict\n");

                return 1;
            }
            fwrite($out, $json || $result->tree === null ? self::json($result) . "\n" : Carve::write($result->tree));

            return 0;
        } catch (InputError $e) {
            return self::fail($err, $e->category, $e->getMessage(), 2);
        } catch (MergeError $e) {
            return self::fail($err, 'ast-json-invalid', $e->getMessage(), 2);
        } catch (CarveWriteError $e) {
            return self::fail($err, 'writer-refused', $e->getMessage(), 1);
        }
    }

    /**
     * @param array<string> $args
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return array{bool, array<string>, bool}
     */
    private static function parse(array $args): array
    {
        $json = false;
        $help = false;
        $files = [];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '--') {
                array_push($files, ...array_slice($args, $i + 1));

                break;
            }
            match (true) {
                $arg === '--json' => $json = true,
                $arg === '--no-json' => $json = false,
                $arg === '--help' || $arg === '-h' => $help = true,
                $arg === '-' => throw new InputError('merge takes three file paths, not standard input', 'usage'),
                str_starts_with($arg, '-') => throw new InputError('unknown option ' . $arg . ' for merge', 'usage'),
                default => $files[] = $arg,
            };
        }
        if (!$help && count($files) !== 3) {
            throw new InputError('merge takes three file paths', 'usage');
        }

        return [$json, $files, $help];
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    private static function read(string $path): Document
    {
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        if ($bytes === false) {
            throw new InputError($path . ': cannot be read');
        }

        return Carve::parse($bytes);
    }

    private static function json(JsonSerializable $result): string
    {
        return (string)json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param resource $err
     * @param string $category
     * @param string $message
     * @param int $status
     */
    private static function fail($err, string $category, string $message, int $status): int
    {
        fwrite($err, 'carve[' . $category . ']: ' . $message . "\n");

        return $status;
    }
}
