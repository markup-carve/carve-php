<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use stdClass;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

// The schema, pointer, slot and byte-boundary checks form one reader gate.
/**
 * Internal engine type.
 *
 * @internal
 */
final class AnnotationRangeCheck
{
    /**
     * The qualified data key grammar of the tree schema (C2-A-123).
     *
     * @var string
     */
    private const QUALIFIED = '/^[A-Za-z][A-Za-z0-9_-]*(?:\\.[A-Za-z][A-Za-z0-9_-]*)+$/D';

    private static ?stdClass $schema = null;

    private static ?stdClass $rangeSchema = null;

    /**
     * @var array<string, array<string>>|null
     */
    private static ?array $slots = null;

    /**
     * @param \stdClass $root
     * @param array<string, mixed> $options Under `annotations` the record, or the decoded JSON internal callers hold.
     * @param array<string, \stdClass> $declared
     */
    public static function check(stdClass $root, array $options, array $declared): void
    {
        if (!array_key_exists('annotations', $options)) {
            return;
        }
        $sidecar = $options['annotations'];
        if (!$sidecar instanceof AnnotationRanges) {
            $sidecar = (new AnnotationRangesReader())->fromJson((string)(new TreeNumbers())->encode($sidecar, 0, DeepJson::DEPTH));
        }
        $ranges = self::checkRanges($root, $sidecar, $declared);
        self::checkBindings($root, $ranges);
    }

    /**
     * The sidecar JSON text checked against the annotation-range schema (C2-T-005).
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public static function validatedSidecar(string $json): stdClass
    {
        try {
            $value = DeepJson::decode($json);
        } catch (JsonException) {
            throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
        $schemaText = (string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/annotation-ranges.schema.json');
        $schema = self::$schema ?? json_decode($schemaText, false, 512, JSON_THROW_ON_ERROR);
        if (!$schema instanceof stdClass) {
            throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
        self::$schema = $schema;
        $validator = new SchemaValidator($schema);
        if (!$validator->valid($value, $schema)) {
            $at = explode(': ', $validator->errors[0] ?? '$', 2)[0];
            $at = preg_replace_callback(
                '/\[([0-9]+)\]|\.([^\.\[]+)/',
                static fn (array $m): string => '/' . str_replace(['~', '/'], ['~0', '~1'], $m[1] !== '' ? $m[1] : $m[2]),
                $at,
            );

            throw new CarveTreeError(substr((string)$at, 1), TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
        if (!$value instanceof stdClass) {
            throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }

        return $value;
    }

    /**
     * @phpstan-param array<string, \stdClass> $declared
     *
     * @phpstan-return array<string, \MarkupCarve\Carve\Json\AnnotationRange>
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkRanges(stdClass $root, AnnotationRanges $sidecar, array $declared): array
    {
        $ranges = [];
        foreach ($sidecar->ranges as $index => $range) {
            if (isset($ranges[$range->id])) {
                throw new CarveTreeError('/ranges/' . $index . '/id', TreeErrorReason::InvalidAnnotations, 'annotation-range-id');
            }
            $ranges[$range->id] = $range;
            self::checkEndpoint($root, $range->start, '/ranges/' . $index . '/start', $declared);
            self::checkEndpoint($root, $range->end, '/ranges/' . $index . '/end', $declared);
            if ($range->data !== null) {
                self::checkData($range->data, '/ranges/' . $index . '/data', $declared);
            }
        }

        return $ranges;
    }

    /**
     * @phpstan-param array<string, \stdClass> $declared
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkEndpoint(stdClass $root, AnnotationEndpoint $endpoint, string $at, array $declared): void
    {
        $node = self::nodeAt($root, $endpoint->path);
        if ($node === null) {
            throw new CarveTreeError($at . '/path', TreeErrorReason::InvalidAnnotations, 'annotation-range-path');
        }
        $text = self::annotationText($node, $declared);
        $boundaries = [0 => true];
        $bytes = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $bytes += strlen($char);
            $boundaries[$bytes] = true;
        }
        if (!isset($boundaries[$endpoint->offset])) {
            throw new CarveTreeError($at . '/offset', TreeErrorReason::InvalidAnnotations, 'annotation-range-offset');
        }
    }

    /**
     * @phpstan-param array<string, \MarkupCarve\Carve\Json\AnnotationRange> $ranges
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkBindings(stdClass $root, array $ranges): void
    {
        $pending = [[$root, '']];
        while ($pending !== []) {
            [$item, $path] = array_pop($pending);
            if (is_array($item)) {
                foreach ($item as $index => $child) {
                    $pending[] = [$child, $path . '/' . $index];
                }

                continue;
            }
            if (!$item instanceof stdClass) {
                continue;
            }
            if (isset($item->type) && is_string($item->type)) {
                foreach (self::annotationIds($item) as $id) {
                    $range = $ranges[$id] ?? null;
                    if ($range === null || !self::under($range->start->path, $path) && !self::under($range->end->path, $path)) {
                        throw new CarveTreeError(
                            $path . '/data/carve.annotation',
                            TreeErrorReason::InvalidAnnotations,
                            'annotation-range-binding',
                        );
                    }
                }
            }
            foreach (get_object_vars($item) as $name => $child) {
                if (in_array($name, ['data', 'props', 'payload', 'source', 'resources', 'extensions'], true)) {
                    continue;
                }
                if ($child instanceof stdClass || is_array($child)) {
                    $pending[] = [$child, $path . '/' . str_replace(['~', '/'], ['~0', '~1'], $name)];
                }
            }
        }
    }

    /**
     * C2-A-214: range data follows the node data rules of C2-A-029 and C2-A-189.
     *
     * @param array<string, \MarkupCarve\Carve\Ast\Value\JsonValue> $data
     * @param string $path
     * @param array<string, \stdClass> $declared
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkData(array $data, string $path, array $declared): void
    {
        foreach ($data as $key => $json) {
            $value = DeepJson::decode($json->json);
            $keyPath = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
            if (!preg_match(self::QUALIFIED, (string)$key)) {
                throw new CarveTreeError($keyPath, TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
            }
            if (!isset($declared[$key])) {
                throw new CarveTreeError($keyPath, TreeErrorReason::InvalidAnnotations, 'data-undeclared');
            }
            if ($key === 'carve.range' && $declared[$key]->version === '1') {
                self::checkRangeValue($value, $keyPath);
            }
            $stack = [[$value, $keyPath]];
            while ($stack !== []) {
                [$item, $at] = array_pop($stack);
                if ($item instanceof stdClass) {
                    if (isset($item->type) && is_string($item->type)) {
                        throw new CarveTreeError($at, TreeErrorReason::InvalidAnnotations, 'data-holds-node');
                    }
                    $item = get_object_vars($item);
                }
                foreach (is_array($item) ? $item : [] as $name => $child) {
                    $stack[] = [$child, $at . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$name)];
                }
            }
        }
    }

    private static function checkRangeValue(mixed $value, string $path): void
    {
        if (self::$rangeSchema === null) {
            $text = (string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/schemas/carve-range.schema.json');
            $schema = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            if (!$schema instanceof stdClass) {
                throw new CarveTreeError($path, TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
            }
            self::$rangeSchema = $schema;
        }
        $schema = self::$rangeSchema;
        $validator = new SchemaValidator($schema);
        if (!$validator->valid($value, $schema)) {
            throw new CarveTreeError($path, TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
    }

    /**
     * The range ids a node binds in its `carve.annotation` data.
     *
     * @return array<string>
     */
    private static function annotationIds(stdClass $node): array
    {
        $data = $node->data ?? null;
        $annotation = $data instanceof stdClass ? ($data->{'carve.annotation'} ?? null) : null;
        $ids = $annotation instanceof stdClass ? ($annotation->ids ?? null) : null;

        $out = [];
        // A non-string id names no range, so it still fails the binding check.
        foreach (is_array($ids) ? $ids : [] as $id) {
            $out[] = is_string($id) ? $id : '';
        }

        return $out;
    }

    private static function under(string $endpoint, string $node): bool
    {
        return $endpoint === $node || str_starts_with($endpoint, $node . '/');
    }

    private static function nodeAt(stdClass $root, string $pointer): ?stdClass
    {
        $at = $root;
        foreach (explode('/', ltrim($pointer, '/')) as $token) {
            if ($pointer === '') {
                break;
            }
            $key = str_replace(['~1', '~0'], ['/', '~'], $token);
            $at = $at instanceof stdClass ? ($at->{$key} ?? null) : (is_array($at) ? ($at[$key] ?? null) : null);
        }

        return $at instanceof stdClass && isset($at->type) ? $at : null;
    }

    /**
     * @param \stdClass $node
     * @param array<string, \stdClass> $declared
     */
    private static function annotationText(stdClass $node, array $declared): string
    {
        self::loadSlots();
        $type = is_string($node->type ?? null) ? $node->type : '';
        $own = match ($type) {
            'soft_break', 'hard_break' => "\n",
            'non_breaking_space' => "\u{00A0}",
            'smart_punctuation' => $node->source ?? '',
            default => $node->value ?? $node->alt ?? '',
        };
        $text = is_string($own) ? $own : '';
        foreach (self::$slots[$type] ?? [] as $slot) {
            $text .= self::childText(self::slotValue($node, $slot, $declared), $declared);
        }

        return $text;
    }

    private static function loadSlots(): void
    {
        $slotText = (string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/node-slots.json');
        if (self::$slots === null) {
            $decoded = json_decode($slotText, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !isset($decoded['nodes']) || !is_array($decoded['nodes'])) {
                throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-slots');
            }
            $slots = [];
            foreach ($decoded['nodes'] as $name => $entries) {
                if (!is_string($name) || !is_array($entries) || !array_is_list($entries)) {
                    throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-slots');
                }
                foreach ($entries as $entry) {
                    if (!is_string($entry)) {
                        throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-slots');
                    }
                }
                $slots[$name] = $entries;
            }
            self::$slots = $slots;
        }
    }

    /**
     * @phpstan-param array<string, \stdClass> $declared
     */
    private static function slotValue(stdClass $node, string $slot, array $declared): mixed
    {
        $value = $node;
        foreach (explode('.', $slot) as $key) {
            if ($key === '*') {
                $name = is_string($node->name ?? null) ? $node->name : '';
                $names = $declared[$name]->slots ?? [];
                $record = $value;
                $value = [];
                foreach (is_array($names) ? $names : [] as $slotName) {
                    $value[] = $record instanceof stdClass && is_string($slotName) ? ($record->{$slotName} ?? null) : null;
                }
            } else {
                $value = $value instanceof stdClass ? ($value->{$key} ?? null) : null;
            }
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @param array<string, \stdClass> $declared
     */
    private static function childText(mixed $value, array $declared): string
    {
        if (is_array($value)) {
            return implode('', array_map(static fn (mixed $child): string => self::childText($child, $declared), $value));
        }
        if (!$value instanceof stdClass) {
            return '';
        }
        if (isset($value->type)) {
            return self::annotationText($value, $declared);
        }

        return implode('', array_map(static fn (mixed $child): string => self::childText($child, $declared), get_object_vars($value)));
    }
}
