<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\OptionError;

/**
 * Work split from the engine class without changing its call contract.
 *
 * @internal
 */
trait LintTail
{
/**
 * A leaf block starts its first line's text, and each break ends where the next line's text starts.
 *
 * @param string $type
 * @param \MarkupCarve\Carve\Ast\Value\Position $pos
 * @param \MarkupCarve\Carve\Lint\Context $c
 *
 * @return void
 */
    private static function markContent(string $type, Position $pos, Context $c): void
    {
        $break = $type === 'soft_break' || $type === 'hard_break';
        if (!$break && !isset(self::CONTENT_TYPES[$type])) {
            return;
        }
        $line = $c->lines[($break ? $pos->endLine : $pos->startLine) - 1] ?? null;
        $at = $break ? $pos->endOffset : $pos->startOffset;
        // A caption's paragraph starts behind the caption's own marker, which stays part of the line's text.
        if ($line !== null && ($line->content === null || $at < $line->content)) {
            $line->content = $at;
        }
    }

    /**
     * C2-B-216: the findings no control comment suppresses.
     *
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<int, array<array{0: string, 1: array<string>}>> $controls
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function filter(Context $c, array $controls): array
    {
        $byLine = [];
        foreach ($c->diagnostics as $i => $diagnostic) {
            $byLine[$c->findingLines[$i]][] = $diagnostic;
        }
        $state = [];
        $out = [];
        $count = count($c->lines);
        for ($line = 1; $line <= $count; $line++) {
            foreach ($controls[$line] ?? [] as [$kind, $ids]) {
                if ($kind === 'disable' || $kind === 'enable') {
                    foreach ($ids === [] ? array_keys(self::catalog()) : $ids as $id) {
                        $state[$id] = $kind === 'disable';
                    }
                }
            }
            foreach ($byLine[$line] ?? [] as $diagnostic) {
                if (!self::suppressed($diagnostic->code, $line, $controls, $state)) {
                    $out[] = $diagnostic;
                }
            }
        }

        return $out;
    }

    /**
     * @param string $id
     * @param int $line
     * @param array<int, array<array{0: string, 1: array<string>}>> $controls
     * @param array<string, bool> $state
     *
     * @return bool
     */
    private static function suppressed(string $id, int $line, array $controls, array $state): bool
    {
        foreach ($controls[$line] ?? [] as [$kind, $ids]) {
            if ($kind === 'disable-line' && ($ids === [] || in_array($id, $ids, true))) {
                return true;
            }
        }
        foreach ($controls[$line - 1] ?? [] as [$kind, $ids]) {
            if ($kind === 'disable-next-line' && ($ids === [] || in_array($id, $ids, true))) {
                return true;
            }
        }

        return ($state[$id] ?? false) === true;
    }

    /**
     * In position order, findings at one offset in the order they were made, except that the node findings among them
     * follow the visit order of their node, as carve-js orders them.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array<string, string> $nodeTypes
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function ordered(array $diagnostics, array $nodeTypes = []): array
    {
        $keys = array_keys($diagnostics);
        usort($keys, static fn (int $a, int $b): int => [$diagnostics[$a]->startOffset, $a] <=> [$diagnostics[$b]->startOffset, $b]);
        $out = array_map(static fn (int $k) => $diagnostics[$k], $keys);
        if ($nodeTypes === []) {
            return $out;
        }
        $lineIds = DataRulePlan::lineIds();
        $visit = null;
        $count = count($out);
        for ($from = 0; $from < $count; $from = $to) {
            $to = $from + 1;
            while ($to < $count && $out[$to]->startOffset === $out[$from]->startOffset) {
                $to++;
            }
            if ($to - $from < 2) {
                continue;
            }
            $slots = [];
            $nodes = [];
            for ($i = $from; $i < $to; $i++) {
                if ($out[$i]->channel === Channel::Lint->value && !isset($lineIds[$out[$i]->code])) {
                    $visit ??= array_flip(array_map('strval', array_keys($nodeTypes)));
                    $slots[] = $i;
                    $nodes[] = [$visit[self::origin($out[$i])] ?? 0, $i, $out[$i]];
                }
            }
            if (count($nodes) < 2) {
                continue;
            }
            sort($nodes);
            foreach ($slots as $n => $slot) {
                $out[$slot] = $nodes[$n][2];
            }
        }

        return $out;
    }

    /**
     * The node a finding sorts by: its own, or for `table-row-cell-count` the table that holds its row.
     */
    private static function origin(Diagnostic $diagnostic): string
    {
        $path = $diagnostic->path ?? '';
        if ($diagnostic->code !== 'table-row-cell-count') {
            return $path;
        }
        $row = strrpos($path, '/children/');
        $group = $row === false || $row === 0 ? false : strrpos($path, '/children/', $row - strlen($path) - 1);

        return $group === false ? $path : substr($path, 0, $group);
    }

    /**
     * @param string $type
     *
     * @return array<array{0: string, 1: \Closure}>
     */
    private static function rulesFor(string $type): array
    {
        if (self::$byType === null) {
            self::$byType = [];
            foreach (NodeRules::all() as [$id, $types, $check]) {
                foreach ($types as $t) {
                    self::$byType[$t][] = [$id, $check];
                }
            }
        }

        return self::$byType[$type] ?? [];
    }

    /**
     * C2-A-025: the slots of a node type, `title` first, without the metadata slots a parsed tree does not hold.
     *
     * @param string $type
     *
     * @return array<array{0: array<string>|null, 1: string}>
     */
    private static function slotsOf(string $type): array
    {
        if (self::$slots === null) {
            $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/node-slots.json'), true);
            self::$slots = [];
            foreach (is_array($data) && is_array($data['nodes'] ?? null) ? $data['nodes'] : [] as $name => $paths) {
                $core = [];
                foreach (is_array($paths) ? $paths : [] as $slot) {
                    if (is_string($slot) && !str_starts_with($slot, 'metadata.')) {
                        $core[] = $slot;
                    }
                }
                if (in_array('title', $core, true)) {
                    $core = array_merge(['title'], array_values(array_diff($core, ['title'])));
                }
                self::$slots[(string)$name] = array_map(static fn (string $slot): array => $slot === 'slots.*'
                    ? [null, '']
                    : [explode('.', $slot), '/' . str_replace('.', '/', $slot)], $core);
            }
        }

        return self::$slots[$type] ?? [];
    }

    /**
     * @return array<string, array{severity: string, default: string|null, status: string|null}>
     */
    public static function catalog(): array
    {
        if (self::$catalog === null) {
            $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/lint-rules.json'), true);
            self::$catalog = [];
            foreach (is_array($data) && is_array($data['rules'] ?? null) ? $data['rules'] : [] as $rule) {
                if (is_array($rule) && ($rule['channel'] ?? null) === Channel::Lint->value && is_string($rule['id'] ?? null)) {
                    self::$catalog[$rule['id']] = [
                        'severity' => is_string($rule['severity'] ?? null) ? $rule['severity'] : 'warning',
                        'default' => is_string($rule['default'] ?? null) ? $rule['default'] : null,
                        'status' => is_string($rule['status'] ?? null) ? $rule['status'] : null,
                    ];
                }
            }
        }

        return self::$catalog;
    }

    /**
     * C2-H-137, C2-W-109: the options are checked before any value is read.
     *
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    private static function validate(array $options): void
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, ['rules', 'platforms', 'upgrade', 'includes', 'extensions', 'headingIds'], true)) {
                throw new OptionError('option ' . $name . ': unknown option');
            }
        }
        $platforms = $options['platforms'] ?? null;
        if ($platforms !== null && (!is_array($platforms) || !array_is_list($platforms) || array_diff($platforms, ['github']) !== [])) {
            throw new OptionError('option platforms: not a list of supported platform names');
        }
        if (isset($options['upgrade']) && !is_bool($options['upgrade'])) {
            throw new OptionError('option upgrade: not a boolean');
        }
        $rules = $options['rules'] ?? null;
        if ($rules === null) {
            return;
        }
        if (!is_array($rules) || ($rules !== [] && array_is_list($rules))) {
            throw new OptionError('option rules: not a map');
        }
        foreach ($rules as $name => $value) {
            if (!isset(self::catalog()[$name]) || !is_string($value) || RuleState::tryFrom($value) === null) {
                throw new OptionError('option rules: invalid rule ' . $name);
            }
        }
    }
}
