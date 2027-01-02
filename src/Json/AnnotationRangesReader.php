<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use stdClass;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

/**
 * Reads the JSON text of an annotation-range sidecar (C2-T-005) into `AnnotationRanges`, checked against the
 * annotation-range schema.
 */
final class AnnotationRangesReader
{
    /**
     * @var int
     */
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError `annotation-range-schema` with the pointer into the sidecar.
     */
    public function fromJson(string $json): AnnotationRanges
    {
        $value = AnnotationRangeCheck::validatedSidecar($json);
        $ranges = [];
        $list = $value->ranges ?? null;
        foreach (is_array($list) ? $list : [] as $index => $range) {
            if (!$range instanceof stdClass || !is_string($range->id ?? null)) {
                throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
            }
            $data = $range->data ?? null;
            $ranges[] = new AnnotationRange(
                $range->id,
                $this->endpoint($range, 'start'),
                $this->endpoint($range, 'end'),
                $data instanceof stdClass ? $this->data($data, '/ranges/' . $index . '/data/') : null,
            );
        }

        return new AnnotationRanges($ranges);
    }

    /**
     * A schema-checked endpoint.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function endpoint(stdClass $range, string $side): AnnotationEndpoint
    {
        $endpoint = $range->{$side} ?? null;
        if (!$endpoint instanceof stdClass) {
            throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
        $offset = $endpoint->offset ?? null;
        // The schema's `integer` also takes an integral float such as `0.0`.
        if (is_float($offset) && floor($offset) === $offset && abs($offset) < 2 ** 53) {
            $offset = (int)$offset;
        }
        if (!is_string($endpoint->path ?? null) || !is_int($offset)) {
            throw new CarveTreeError('', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }

        return new AnnotationEndpoint($endpoint->path, $offset);
    }

    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError A value such as `1e999` that decodes to infinity.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Value\JsonValue>
     */
    private function data(stdClass $data, string $at): array
    {
        $out = [];
        foreach (get_object_vars($data) as $key => $value) {
            try {
                $json = (string)(new TreeNumbers())->encode($value, self::FLAGS | JSON_THROW_ON_ERROR, DeepJson::DEPTH);
                $out[(string)$key] = new JsonValue($json);
            } catch (JsonException) {
                throw new CarveTreeError(
                    $at . str_replace(['~', '/'], ['~0', '~1'], (string)$key),
                    TreeErrorReason::InvalidAnnotations,
                    'annotation-range-schema',
                );
            }
        }

        return $out;
    }
}
