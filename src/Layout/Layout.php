<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use JsonSerializable;

/**
 * A source-layout record, version 2 (C2-L-007 to C2-L-015): the source as UTF-8 or base64, its line endings and
 * byte order mark, and the layout facts of the nodes. `json_encode()` gives the record's JSON. A record the parse or
 * `validateLayout()` gives sets every field; a sidecar passed to `write()` or `format()` may leave out the source
 * fields (null), which the JSON then omits.
 */
final readonly class Layout implements JsonSerializable
{
    /**
     * @var int
     */
    public const VERSION = 2;

    /**
     * @param array<\MarkupCarve\Carve\Layout\LayoutNode> $nodes
     * @param \MarkupCarve\Carve\Layout\LayoutEncoding|null $encoding
     * @param string|null $source
     * @param \MarkupCarve\Carve\Layout\LineEndings|null $lineEndings
     * @param bool|null $bom
     */
    public function __construct(
        public array $nodes,
        public ?LayoutEncoding $encoding = null,
        public ?string $source = null,
        public ?LineEndings $lineEndings = null,
        public ?bool $bom = null,
    ) {
    }

    /**
     * @return array<string, int|string|bool|array<array<string, string|int|bool|\stdClass|array<string, string>|array<array<string|int>>>>>
     */
    public function toArray(): array
    {
        $nodes = [];
        foreach ($this->nodes as $node) {
            $nodes[] = $node->toArray();
        }

        if ($this->encoding === null && $this->source === null && $this->lineEndings === null && $this->bom === null) {
            return ['nodes' => $nodes];
        }
        $out = ['version' => self::VERSION];
        $header = [
            'encoding' => $this->encoding?->value,
            'source' => $this->source,
            'lineEndings' => $this->lineEndings?->value,
            'bom' => $this->bom,
        ];
        foreach ($header as $key => $value) {
            if ($value !== null) {
                $out[$key] = $value;
            }
        }
        $out['nodes'] = $nodes;

        return $out;
    }

    /**
     * @return array<string, int|string|bool|array<array<string, string|int|bool|\stdClass|array<string, string>|array<array<string|int>>>>>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
