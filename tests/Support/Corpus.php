<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Generated\Tables;
use RuntimeException;

/**
 * The pinned conformance corpus (`spec/conformance/`) and tree fixtures (`spec/trees/`).
 */
final class Corpus
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private static array $files = [];

    /**
     * @param string $path Relative to `spec/`.
     *
     * @throws \RuntimeException
     *
     * @return array<string, mixed>
     */
    public static function file(string $path): array
    {
        if (!isset(self::$files[$path])) {
            $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/' . $path), true, 4096, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new RuntimeException('Not a JSON object: ' . $path);
            }
            self::$files[$path] = $data;
        }

        return self::$files[$path];
    }

    /**
     * @param string|null $kind
     *
     * @return array<string, array<string, mixed>> By id.
     */
    public static function examples(?string $kind = null): array
    {
        $out = [];
        foreach (self::file('conformance/examples.json')['examples'] as $example) {
            if ($kind === null || $example['kind'] === $kind) {
                $out[$example['id']] = $example;
            }
        }

        return $out;
    }

    /**
     * @return array<string, array<string, mixed>> By id.
     */
    public static function clauseCases(): array
    {
        $out = [];
        foreach (self::file('conformance/clause-cases.json')['cases'] as $case) {
            $out[$case['id']] = $case;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     * @param bool $recordedRender
     *
     * @return array<string, mixed>
     */
    public static function caseOptions(array $case, bool $recordedRender = false): array
    {
        $options = $case['options'];
        // Replay the original render options. These lint-only selections postdate the recorded HTML.
        if ($recordedRender && isset($options['rules'])) {
            foreach (
                [
                    'fence-closer-indented', 'figure-group-single-panel', 'heading-marker-mixed', 'table-column-arity',
                    'block-opener-overindented', 'list-item-block-overindented', 'slash-emphasis-across-lines', 'plus-attach',
                ] as $rule
            ) {
                if (($options['rules'][$rule] ?? null) === 'on') {
                    unset($options['rules'][$rule]);
                }
            }
            if ($options['rules'] === []) {
                unset($options['rules']);
            }
        }
        if (isset($case['files'])) {
            $files = $case['files'];
            $includes = $options['includes'] ?? [];
            $includes['resolver'] = static function (array $request) use ($files): array {
                $file = $files[$request['path']] ?? null;
                if ($file === null) {
                    return ['error' => 'not-found'];
                }
                if (isset($file['error'])) {
                    return ['error' => $file['error']];
                }

                return [
                    'text' => $file['text'] ?? hex2bin(str_replace(' ', '', $file['bytes'] ?? '')),
                    'id' => $request['path'],
                ];
            };
            $options['includes'] = $includes;
        }
        if (is_array($options['codeBlockRenderer'] ?? null)) {
            $options['codeBlockRenderer'] = self::codeBlockRenderer($options['codeBlockRenderer']);
        }

        return $options;
    }

    /**
     * The runner function of conformance/README.md ("Options") for a `codeBlockRenderer` object.
     *
     * @param array<string, mixed> $spec
     *
     * @return \Closure(\MarkupCarve\Carve\Ast\Node\CodeBlock, string): mixed
     */
    private static function codeBlockRenderer(array $spec): Closure
    {
        return static function (CodeBlock $node, string $default) use ($spec): mixed {
            $syntax = $node->syntax;
            if ((array_key_exists('syntax', $spec) && $syntax !== $spec['syntax']) || $spec['result'] === null) {
                return null;
            }
            if (!is_string($spec['result'])) {
                return $spec['result'];
            }

            return preg_replace_callback(
                '/\{default\}|\{syntax\}/',
                static fn (array $m): string => $m[0] === '{default}' ? $default : (is_string($syntax) ? $syntax : ''),
                $spec['result'],
            );
        };
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function parseOptions(array $options): array
    {
        return array_filter(
            $options,
            static fn (string $name): bool => array_intersect(
                (array)(Tables::OPTIONS[$name]['readBy'] ?? []),
                ['parse', 'resolve'],
            ) !== [],
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return array<string, array<string, mixed>> By id.
     */
    public static function refusedTrees(): array
    {
        $out = [];
        foreach (self::file('conformance/refused-trees.json')['trees'] as $tree) {
            $out[$tree['id']] = $tree;
        }

        return $out;
    }

    /**
     * Keys sorted at every level, so that two trees compare with `assertSame`.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /**
     * The tree without `pos` and `segments`, for the equality of C2-A-162.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function withoutPositions(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos'], $value['segments']);

        return array_map(self::withoutPositions(...), $value);
    }

    /**
     * `$actual` with a `pos` kept only on the nodes whose `$expected` counterpart names one (carve#7376).
     */
    public static function positionsAsExpected(mixed $expected, mixed $actual): mixed
    {
        if (!is_array($actual)) {
            return $actual;
        }
        $expected = is_array($expected) ? $expected : [];
        $out = [];
        foreach ($actual as $key => $child) {
            if ($key === 'pos' && !isset($expected['pos'])) {
                continue;
            }
            $out[$key] = self::positionsAsExpected($expected[$key] ?? null, $child);
        }

        return $out;
    }

    public static function hasPositions(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if (isset($value['pos'])) {
            return true;
        }
        foreach ($value as $child) {
            if (self::hasPositions($child)) {
                return true;
            }
        }

        return false;
    }
}
