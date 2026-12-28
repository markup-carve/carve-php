<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use WeakMap;

/**
 * What the writes of one call found out about collapsed and shortcut references: each round and each spelling writes
 * every link again. The answers depend on nothing but the node, the content and the key.
 *
 * @internal
 */
final class CollapsedReads
{
    /**
     * @var int The bytes each of the two stores holds at most before it starts again.
     */
    private const MAX_BYTES = 4_194_304;

    /**
     * @var array<string, string|null> The shape of `[candidate][]` by key and candidate.
     */
    private array $shapes = [];

    private int $shapeBytes = 0;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, array<string, string|null>> The key spelling of each written content.
     */
    private WeakMap $labels;

    private int $labelBytes = 0;

    public function __construct()
    {
        $this->labels = new WeakMap();
    }

    /**
     * @param string $key
     * @param string $candidate
     * @param \Closure(): (string|null) $read
     */
    public function shape(string $key, string $candidate, Closure $read): ?string
    {
        $memo = $key . "\0" . $candidate;
        if (array_key_exists($memo, $this->shapes)) {
            return $this->shapes[$memo];
        }
        $shape = $read();
        $bytes = strlen($memo) + strlen($shape ?? '');
        if ($this->shapeBytes + $bytes > self::MAX_BYTES) {
            $this->shapes = [];
            $this->shapeBytes = 0;
        }
        $this->shapeBytes += $bytes;

        return $this->shapes[$memo] = $shape;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $link
     * @param string $content
     * @param \Closure(): (string|null) $spell
     */
    public function label(Node $link, string $content, Closure $spell): ?string
    {
        if (array_key_exists($content, $this->labels[$link] ?? [])) {
            return $this->labels[$link][$content];
        }
        $label = $spell();
        $bytes = strlen($content) + strlen($label ?? '');
        if ($this->labelBytes + $bytes > self::MAX_BYTES) {
            $this->labels = new WeakMap();
            $this->labelBytes = 0;
        }
        $this->labelBytes += $bytes;
        $this->labels[$link] ??= [];
        $this->labels[$link][$content] = $label;

        return $label;
    }
}
