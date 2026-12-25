<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Json\TreeReader;
use stdClass;
use function is_array;
use function is_string;

/**
 * C2-T-054: the resolved render view of a document. `tree()` is the view as a `Document`; `json()` is the view as
 * render-view-schema.json writes it, with the transient fields no interchange tree holds, such as a snippet copy's
 * `origin`.
 */
final class RenderView
{
    /**
     * The nesting the view is decoded with to drop its transient fields.
     *
     * @var int
     */
    private const JSON_DEPTH = 100000;

    private ?Document $tree = null;

    /**
     * @internal Built by `Carve::renderView()`.
     *
     * @param string $json The view as render-view-schema.json writes it.
     */
    public function __construct(private readonly string $json)
    {
    }

    /**
     * The view as render-view-schema.json writes it, transient fields included.
     */
    public function json(): string
    {
        return $this->json;
    }

    /**
     * The view as a tree, without its transient fields; read on the first call.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! A view the reader refuses: an engine defect.
     */
    public function tree(): Document
    {
        if ($this->tree !== null) {
            return $this->tree;
        }
        $json = $this->json;
        if (str_contains($json, '"origin"')) {
            $view = json_decode($json, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
            if ($view instanceof stdClass) {
                $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
                $json = (string)json_encode($this->withoutOrigins($view), $flags, self::JSON_DEPTH);
            }
        }

        return $this->tree = TreeReader::document($json);
    }

    /**
     * A decoded node of the view without its `origin` field, nor that of any node in its slots (C2-T-054). Only node
     * slots are walked: `data` and other fields keep an `origin` of their own.
     */
    private function withoutOrigins(stdClass $node, bool $slots = false): stdClass
    {
        $out = new stdClass();
        foreach (get_object_vars($node) as $key => $value) {
            if (!$slots && $key === 'origin') {
                continue;
            }
            if (!$slots && $key === 'data') {
                $out->{$key} = $value;

                continue;
            }
            if ($value instanceof stdClass && ($key === 'slots' || $this->isNode($value))) {
                $value = $this->withoutOrigins($value, $key === 'slots');
            } elseif (is_array($value)) {
                $value = array_map(
                    fn ($item) => $item instanceof stdClass && $this->isNode($item) ? $this->withoutOrigins($item) : $item,
                    $value,
                );
            }
            $out->{$key} = $value;
        }

        return $out;
    }

    private function isNode(stdClass $value): bool
    {
        return is_string($value->type ?? null);
    }
}
