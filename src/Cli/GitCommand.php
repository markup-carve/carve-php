<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\PatchOperation;
use MarkupCarve\Carve\Json\TreeJsonValue;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Merge\GitWraps;
use MarkupCarve\Carve\Merge\SemanticTree;
use MarkupCarve\Carve\TreeChanges;
use MarkupCarve\Carve\Utf8;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
final class GitCommand
{
    /**
     * @var string
     */
    private const USAGE = "Usage: carve git diff PATH OLD_FILE OLD_HEX OLD_MODE NEW_FILE NEW_HEX NEW_MODE\n"
        . "       carve git merge [--markers] BASE OURS THEIRS [PATH]\n";

    /**
     * @param array<string> $args
     * @param resource $out
     * @param resource $err
     */
    public function main(array $args, $out, $err): int
    {
        $args = array_values($args);
        $command = array_shift($args);
        try {
            if (!$args && in_array($command, ['--version', '-V'], true)) {
                fwrite($out, 'carve-php ' . (Carve::version() ?? 'unknown') . "\n");

                return 0;
            }
            $request = in_array($command, ['diff', 'merge'], true) ? $args : [$command, ...$args];
            // Git passes an unmerged path alone, and the path may be named `-h`. It sets this variable for a diff driver.
            $isPath = $command === 'diff' && getenv('GIT_DIFF_PATH_COUNTER') !== false;
            if (!$isPath && in_array($request, [['--help'], ['-h']], true)) {
                fwrite($out, self::USAGE);

                return 0;
            }
            if ($command === 'diff') {
                $output = $this->diffArguments($args);
                if ($output !== null) {
                    fwrite($out, $output);

                    return 0;
                }
            }
            if ($command === 'merge') {
                $operands = $this->mergeArguments($args);
                if ($operands !== null) {
                    return $this->merge(...[...$operands, 'err' => $err]);
                }
            }
            fwrite($err, self::USAGE);
        } catch (Throwable $e) {
            fwrite($err, 'carve git: ' . $this->quote('Error: ' . $e->getMessage()) . "\n");
        }

        return 2;
    }

    private function read(string $path): string
    {
        $file = (new FilePath($path))->path;
        $bytes = @is_file($file) ? @file_get_contents($file) : false;
        if ($bytes === false) {
            throw new RuntimeException($path . ': cannot be read');
        }
        if (preg_match('//u', $bytes) !== 1) {
            throw new RuntimeException('invalid UTF-8 input');
        }

        return $bytes;
    }

    private function normalized(Document $tree): Document
    {
        $value = (new SemanticTree(foldWraps: true))->of((new TreeJsonValue())->of($tree), true);

        return Carve::decodeTree((new TreeNumbers())->shortest(json_encode($value, JSON_THROW_ON_ERROR, DeepJson::DEPTH)));
    }

    private function side(string $path): Document
    {
        return $this->normalized(Carve::parse($path === '/dev/null' ? '' : $this->read($path), positions: false));
    }

    /**
     * @param list<string> $args
     *
     * @return array{base: string, ours: string, theirs: string, path: string, markers: bool}|null
     */
    private function mergeArguments(array $args): ?array
    {
        $markers = ($args[0] ?? null) === '--markers';
        if ($markers) {
            array_shift($args);
        }
        if (count($args) !== 3 && count($args) !== 4) {
            return null;
        }
        [$base, $ours, $theirs] = $args;

        return ['base' => $base, 'ours' => $ours, 'theirs' => $theirs, 'path' => $args[3] ?? $ours, 'markers' => $markers];
    }

    /**
     * @param list<string> $args
     */
    private function diffArguments(array $args): ?string
    {
        return match (count($args)) {
            1 => 'Unmerged path ' . $this->quote($args[0]) . "\n",
            7 => $this->diff($args[0], $args[1], $args[4]),
            9 => $this->diff($args[0], $args[1], $args[4], $args[7]),
            default => null,
        };
    }

    private function diff(string $path, string $old, string $new, ?string $renamed = null): string
    {
        $name = $this->quote($path);
        if ($renamed !== null) {
            $name .= ' -> ' . $this->quote($renamed);
        }
        $patch = Carve::diffTree($this->side($old), $this->side($new));

        return $patch === [] ? '' : "diff --carve $name\n" . implode('', array_map($this->change(...), $patch));
    }

    private function quote(string $text): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

        return $this->printable(json_encode($text, $flags));
    }

    private function printable(string $text): string
    {
        return (string)preg_replace_callback('/[\x{7f}-\x{9f}\x{2028}\x{2029}]/u', $this->escape(...), $text);
    }

    /**
     * @param array<string> $match
     */
    private function escape(array $match): string
    {
        return $match[0] === "\x7f" ? '\u007f' : substr(json_encode($match[0], JSON_THROW_ON_ERROR), 1, -1);
    }

    private function change(PatchOperation $operation): string
    {
        $line = $operation->op->value . ' ' . $this->quote($operation->path);
        $detail = $operation->from === null ? $this->printable($operation->value->json ?? '') : 'from ' . $this->quote($operation->from);

        return $line . ($detail === '' ? '' : ' ' . $this->preview($detail)) . "\n";
    }

    /**
     * Match the JS limit of 160 UTF-16 units, including the ellipsis on truncation.
     */
    private function preview(string $text): string
    {
        $units = 0;
        $cut = 0;
        $suffix = '';
        for ($i = 0, $length = strlen($text); $i < $length;) {
            $width = Utf8::unitLength($text, $i);
            $units += $width === 4 ? 2 : 1;
            $i += $width;
            if ($units <= 159) {
                $cut = $i;
            } elseif ($units > 160) {
                return substr($text, 0, $cut) . $suffix . '…';
            } elseif ($width === 4) {
                $suffix = "\u{fffd}";
            }
        }

        return $text;
    }

    /**
     * @param string $base
     * @param string $ours
     * @param string $theirs
     * @param string $path
     * @param bool $markers
     * @param resource $err
     *
     * @throws \RuntimeException
     */
    private function merge(string $base, string $ours, string $theirs, string $path, bool $markers, $err): int
    {
        $ancestor = Carve::parse($this->read($base), positions: false);
        $left = $this->read($ours);
        $target = (new FilePath($ours))->path;
        $right = $this->read($theirs);
        $local = Carve::parse($left, positions: false);
        $remote = Carve::parse($right, positions: false);
        $result = (new TreeChanges())->merge($ancestor, $local, $remote, null, new GitWraps());
        if ($result->tree === null) {
            foreach ($result->conflicts as $conflict) {
                fwrite($err, $this->quote($path) . ': ' . $conflict->reason->value . ' at ' . $this->quote($conflict->path) . "\n");
            }
            if ($markers) {
                $this->replace($target, "<<<<<<< ours\n" . $this->block($left) . "=======\n" . $this->block($right) . ">>>>>>> theirs\n");
            }

            return 1;
        }
        $expected = $this->normalized($result->tree);
        if (Carve::diffTree($this->normalized($local), $expected) !== []) {
            $source = Carve::write($result->tree);
            if (Carve::diffTree($this->normalized(Carve::parse($source, positions: false)), $expected) !== []) {
                throw new RuntimeException('merged source changed meaning on readback');
            }
            $this->replace($target, $source);
        }

        return 0;
    }

    private function block(string $source): string
    {
        return $source === '' || str_ends_with($source, "\n") ? $source : $source . "\n";
    }

    private function replace(string $path, string $source): void
    {
        $temp = dirname($path) . '/.carve-' . bin2hex(random_bytes(16));
        $mode = @fileperms($path);
        if ($mode === false) {
            throw new RuntimeException('cannot read merge file permissions');
        }
        $file = @fopen($temp, 'xb');
        if (!$file) {
            throw new RuntimeException('cannot create merge output');
        }
        try {
            try {
                if (!@chmod($temp, $mode & 0777) || @fwrite($file, $source) !== strlen($source) || !@fflush($file)) {
                    throw new RuntimeException('cannot write merge output');
                }
            } finally {
                fclose($file);
            }
            if (!@rename($temp, $path)) {
                throw new RuntimeException('cannot replace merge output');
            }
        } catch (Throwable $e) {
            @unlink($temp);

            throw $e;
        }
    }
}
