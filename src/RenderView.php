<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Json\TreeReader;
use stdClass;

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
     * @throws \MarkupCarve\Carve\Json\TreeError ! A view the reader refuses: an engine defect.
     */
    public function tree(): Document
    {
        if ($this->tree !== null) {
            return $this->tree;
        }
        $json = $this->json;
        if (str_contains($json, '"origin"')) {
            $view = json_decode($json, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
            $json = (string)json_encode(self::withoutOrigins($view), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, self::JSON_DEPTH);
        }

        return $this->tree = TreeReader::document($json);
    }

    /**
     * The decoded view without the `origin` field of a node (C2-T-054).
     */
    private static function withoutOrigins(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::withoutOrigins(...), $value);
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        $out = new stdClass();
        foreach (get_object_vars($value) as $key => $item) {
            if ($key === 'origin' && is_string($value->type ?? null)) {
                continue;
            }
            $out->{$key} = self::withoutOrigins($item);
        }

        return $out;
    }
}
