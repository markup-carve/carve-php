<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Inline\InlineBuilder;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/**
 * C2-B-218: NUL and malformed UTF-8 read as U+FFFD while offsets keep the source byte positions.
 *
 * @internal
 */
final class NulReplacer
{
    /**
     * Strings at least this long are repaired once per pass and shared.
     *
     * @var int
     */
    private const SHARED_BYTES = 32;

    /**
     * Every abbreviation node holds its definition's expansion: repaired once per repairer, not once per use (uses
     * times length).
     *
     * @var array<string, string>
     */
    private array $repaired = [];

    public static function apply(Node $doc): void
    {
        (new self())->repair($doc);
    }

    /**
     * Repairs one tree; strings already repaired by this instance are shared.
     */
    public function repair(Node $doc): void
    {
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (is_array($node->layout['cellWraps'] ?? null)) {
                self::repairWraps($node);
            }
            foreach ($node->f as $key => $value) {
                $node->f[$key] = $this->value($value, $stack);
            }
            foreach ($node->children ?? [] as $child) {
                $stack[] = $child;
            }
        }
    }

    /**
     * Repairs the string fields of scanned inline builders before resolution reads their keys and texts.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function repairBuilders(array $nodes): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof InlineBuilder) {
                continue;
            }
            $node->value = $this->string($node->value);
            $node->variant = $this->string($node->variant);
            $node->href = $this->string($node->href);
            $node->alt = $this->string($node->alt);
            $node->tooltip = $this->string($node->tooltip);
            $node->key = $this->string($node->key);
            $node->name = $this->string($node->name);
            $node->text = $this->string($node->text);
            $node->lang = $this->string($node->lang);
            if ($node->attrs !== null) {
                $stack = [];
                $this->value($node->attrs, $stack);
            }
            if ($node->children !== null) {
                $this->repairBuilders($node->children);
            }
        }
    }

    private function string(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return strlen($value) < self::SHARED_BYTES ? Utf8::repair($value) : ($this->repaired[$value] ??= Utf8::repair($value));
    }

    /**
     * Cell continuation offsets precede text repair. Translate them through each repaired fragment once, so many
     * continuation rows do not repeatedly scan the same prefix of their text node.
     */
    private static function repairWraps(Node $node): void
    {
        $wraps = $node->layout['cellWraps'] ?? null;
        if (!is_array($wraps)) {
            return;
        }
        $byChild = [];
        foreach ($wraps as $index => $wrap) {
            if (is_int($index) && is_array($wrap) && is_int($wrap['child'] ?? null) && is_int($wrap['offset'] ?? null)) {
                $byChild[$wrap['child']][] = ['index' => $index, 'offset' => $wrap['offset']];
            }
        }
        foreach ($byChild as $childIndex => $entries) {
            $child = $node->children[$childIndex] ?? null;
            $value = $child instanceof Node ? ($child->f['value'] ?? null) : null;
            if (!is_string($value)) {
                continue;
            }
            usort($entries, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);
            $from = 0;
            $written = 0;
            foreach ($entries as $entry) {
                $to = $entry['offset'];
                $written += strlen(Utf8::repair(substr($value, $from, $to - $from)));
                $wrap = $wraps[$entry['index']];
                if (!is_array($wrap)) {
                    continue;
                }
                $wrap['offset'] = $written;
                $wraps[$entry['index']] = $wrap;
                $from = $to;
            }
        }
        $node->layout['cellWraps'] = $wraps;
    }

    /**
     * @param mixed $value
     * @param array<\MarkupCarve\Carve\Node> $stack
     *
     * @return mixed
     */
    private function value(mixed $value, array &$stack): mixed
    {
        if (is_string($value)) {
            return strlen($value) < self::SHARED_BYTES ? Utf8::repair($value) : ($this->repaired[$value] ??= Utf8::repair($value));
        }
        if ($value instanceof Node) {
            $stack[] = $value;

            return $value;
        }
        if ($value instanceof Attrs) {
            $value->id = $value->id === null ? null : Utf8::repair($value->id);
            $value->lang = $value->lang === null ? null : Utf8::repair($value->lang);
            $value->classes = array_map(Utf8::repair(...), $value->classes);
            foreach ($value->pairs as $k => [$name, $v]) {
                $value->pairs[$k] = [Utf8::repair($name), Utf8::repair($v)];
            }

            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->value($v, $stack);
            }
        }

        return $value;
    }
}
