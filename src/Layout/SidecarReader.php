<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use JsonException;
use stdClass;
use function is_string;

/**
 * The reader of a source-layout sidecar (C2-L-058), as `write` and `writeWithDiagnostics` run it before they write
 * (C2-W-001): a record given as JSON gets the fields of `data/layout-schema.json` first; every record
 * then gets the checks of `LayoutCheck` against the tree it is written with.
 *
 * @internal
 */
final class SidecarReader
{
    public function __construct(private ?DeclaredSlots $tree = null)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Layout\Layout|string|null $sidecar A typed record, or its JSON.
     */
    public function read(Layout|string|null $sidecar): ?Layout
    {
        if ($sidecar === null) {
            return null;
        }

        return is_string($sidecar) ? $this->json($sidecar) : (new LayoutCheck($this->tree))->check($sidecar);
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    public function json(string $json): Layout
    {
        try {
            $record = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new CarveLayoutError('', LayoutErrorReason::InvalidRecord, 'not JSON', $error);
        }
        if (!$record instanceof stdClass) {
            throw new CarveLayoutError('', LayoutErrorReason::InvalidRecord, 'not an object');
        }
        (new LayoutShape())->check($record);
        $layout = (new LayoutDecoder())->layout((array)json_decode($json, true, 512, JSON_THROW_ON_ERROR));

        return (new LayoutCheck($this->tree))->check($layout);
    }
}
