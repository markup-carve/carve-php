<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use stdClass;

/**
 * One range of an annotation sidecar (C2-A-203, C2-A-214). `data` maps qualified keys the tree declares to opaque
 * JSON values; the reader checks the keys against the tree.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final readonly class AnnotationRange implements JsonSerializable
{
    /**
     * @param string $id
     * @param \MarkupCarve\Carve\Json\AnnotationEndpoint $start
     * @param \MarkupCarve\Carve\Json\AnnotationEndpoint $end
     * @param array<string, \MarkupCarve\Carve\Ast\Value\JsonValue>|null $data
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError With a path relative to the range.
     */
    public function __construct(
        public string $id,
        public AnnotationEndpoint $start,
        public AnnotationEndpoint $end,
        public ?array $data = null,
    ) {
        if ($id === '') {
            throw new CarveTreeError('/id', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
        $this->checkData($data ?? []);
    }

    /**
     * @param array<object> $data Declared `JsonValue`; PHP does not check the items of an array.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function checkData(array $data): void
    {
        foreach ($data as $key => $value) {
            if (!$value instanceof JsonValue) {
                throw new CarveTreeError(
                    '/data/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key),
                    TreeErrorReason::InvalidAnnotations,
                    'annotation-range-schema',
                );
            }
        }
    }

    /**
     * @return array{
     *     id: string,
     *     start: \MarkupCarve\Carve\Json\AnnotationEndpoint,
     *     end: \MarkupCarve\Carve\Json\AnnotationEndpoint,
     *     data?: \stdClass,
     * }
     */
    public function jsonSerialize(): array
    {
        $out = ['id' => $this->id, 'start' => $this->start, 'end' => $this->end];
        if ($this->data !== null) {
            $data = new stdClass();
            foreach ($this->data as $key => $value) {
                $data->{$key} = json_decode($value->json, false, 512, JSON_THROW_ON_ERROR);
            }
            $out['data'] = $data;
        }

        return $out;
    }
}
