<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Merge\CarveMergeError;
use MarkupCarve\Carve\Merge\MergeResult;
use MarkupCarve\Carve\Merge\MergeStatus;
use MarkupCarve\Carve\SourcePatch\SourcePatchStatus;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use MarkupCarve\Carve\Writer\CarveWriteError;

/**
 * C2-T-065: `carve merge [--json | --keep-layout] BASE OURS THEIRS`, a thin layer on `Carve::mergeTree()`.
 *
 * @internal
 */
final class MergeCommand
{
    /**
     * Whether the arguments name the merge command: a first operand `merge` is a file name only when such a file
     * exists and fewer than three operands follow it.
     *
     * @param array<string> $args
     */
    public function applies(array $args): bool
    {
        if (($args[0] ?? null) !== 'merge') {
            return false;
        }
        $operands = array_filter(array_slice($args, 1), static fn (string $arg): bool => !str_starts_with($arg, '-'));

        return !@is_file('merge') || count($operands) >= 3;
    }

    /**
     * @param array<string> $args The arguments after `merge`.
     * @param resource $out
     * @param resource $err
     */
    public function main(array $args, $out, $err): int
    {
        try {
            [$json, $keepLayout, $files, $help] = $this->parse($args);
            if ($help) {
                (new StandardOutput($out))->write((new CommandHelp())->text('merge'));

                return 0;
            }
            $snapshot = $keepLayout ? $this->snapshot($files[1]) : null;
            $result = Carve::mergeTree(
                $this->read($files[0]),
                $snapshot->tree ?? $this->read($files[1]),
                $this->read($files[2]),
            );
            if ($result->status === MergeStatus::Conflicted) {
                // C2-T-065: both streams are buffered until the result is known.
                if ($json) {
                    (new StandardOutput($out))->write($this->json($result) . "\n");
                }
                fwrite($err, "carve[merge-conflict]: tree changes conflict\n");

                return 1;
            }
            [$output, $warning] = $this->output($result, $json, $snapshot);
            (new StandardOutput($out))->write($output);
            if ($warning !== '') {
                fwrite($err, $warning);
            }

            return 0;
        } catch (UsageError $e) {
            return $this->fail($err, 'usage', $e->getMessage(), 2);
        } catch (InputError $e) {
            return $this->fail($err, $e->category, $e->getMessage(), 2);
        } catch (CarveMergeError $e) {
            return $this->fail($err, 'ast-json-invalid', $e->getMessage(), 2);
        } catch (CarveWriteError $e) {
            return $this->fail($err, 'writer-refused', $e->getMessage(), 1);
        }
    }

    /**
     * @param array<string> $args
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return array{bool, bool, array<string>, bool}
     */
    private function parse(array $args): array
    {
        $json = false;
        $keepLayout = false;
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
                $arg === '--keep-layout' => $keepLayout = true,
                $arg === '--no-keep-layout' => $keepLayout = false,
                $arg === '--help' || $arg === '-h' => $help = true,
                $arg === '-' => throw new InputError('merge takes three file paths, not standard input', 'usage'),
                str_starts_with($arg, '-') => throw new InputError('unknown option ' . $arg . ' for merge', 'usage'),
                default => $files[] = $arg,
            };
        }
        if (!$help && count($files) !== 3) {
            throw new InputError('merge takes three file paths', 'usage');
        }
        array_map(static fn (string $file): FilePath => new FilePath($file), $files);
        if ($json && $keepLayout) {
            throw new InputError('--keep-layout cannot be combined with --json', 'usage');
        }

        return [$json, $keepLayout, $files, $help];
    }

    /**
     * The merge result as written: the JSON value, OURS with its source patch applied under `--keep-layout`, or the
     * canonical source. An `Unresolved` patch falls back to the canonical source with one stderr line, so the whole-file
     * rewrite is never silent (C2-T-067).
     *
     * @return array{string, string}
     */
    private function output(MergeResult $result, bool $json, ?SourceSnapshot $snapshot): array
    {
        if ($json || $result->tree === null) {
            return [$this->json($result) . "\n", ''];
        }
        if ($snapshot === null) {
            return [Carve::write($result->tree), ''];
        }
        $patch = Carve::createSourcePatch($snapshot, $result->tree);
        if ($patch->status === SourcePatchStatus::Ready && $patch->patch !== null) {
            return [Carve::applySourcePatch($snapshot->source, $patch->patch), ''];
        }
        $reason = $patch->diagnostics[0] ?? null;
        $detail = $reason === null ? '' : ': ' . $reason->code->value . ' ' . $reason->message;

        return [Carve::write($result->tree), 'carve: merge --keep-layout wrote canonical output, no source patch' . $detail . "\n"];
    }

    /**
     * C2-T-065 `--keep-layout`: OURS parsed once with its layout, under the merge's parse context.
     */
    private function snapshot(string $path): SourceSnapshot
    {
        $source = $this->bytes($path);
        $parsed = Carve::parseWithLayout($source);

        return new SourceSnapshot($source, $parsed->tree, $parsed->layout);
    }

    private function read(string $path): Document
    {
        return Carve::parse($this->bytes($path));
    }

    private function bytes(string $path): string
    {
        $file = (new FilePath($path))->path;
        // A merge takes regular files only: no stream, and no pipe that would block.
        if (!@is_file($file) && !@is_dir($file)) {
            throw new InputError($path . ': cannot be read');
        }

        return (new InputFile($path))->readPath();
    }

    private function json(JsonSerializable $result): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        return (string)(new TreeNumbers())->shortest(json_encode($result, $flags, DeepJson::DEPTH));
    }

    /**
     * @param resource $err
     * @param string $category
     * @param string $message
     * @param int $status
     */
    private function fail($err, string $category, string $message, int $status): int
    {
        fwrite($err, 'carve[' . $category . ']: ' . $message . "\n");

        return $status;
    }
}
