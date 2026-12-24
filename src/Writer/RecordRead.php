<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;

/**
 * The source form of an extension node as a parse without extensions reads it.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class RecordRead
{
    /**
     * @var string
     */
    private const HARD_BREAKS = 'hardbreaks';

    public string $source;

    /**
     * @param string $form
     * @param array<string> $classes The classes of the node. C2-A-068: the class of a hard-break div decides how the line
     *   ends of its body read, so it stands above the opener.
     * @param string $text
     */
    public function __construct(private string $form, array $classes, string $text)
    {
        $above = $form === 'div' && in_array(self::HARD_BREAKS, $classes, true) ? '{.' . self::HARD_BREAKS . "}\n" : '';
        $this->source = $above . $text;
    }

    /**
     * One parse gives the tree and, for a div, the form of each hard-break block inside it.
     *
     * @return array{array<string, DecodedValue>, \MarkupCarve\Carve\Layout\Layout|null}
     */
    public function read(?State $state, string $path): array
    {
        $state?->chargeRepair($path, 'extension-core', $this->source);
        if ($state !== null) {
            ++$state->extensionReadBackParses;
        }
        $compare = $state->compare ?? new CompareSession(new TextWriteContext());
        if (!$this->holdsHardBreakBlock()) {
            return [$compare->tree($compare->unpositioned($this->source)), null];
        }
        $read = $compare->readWithLayout($this->source, textPositions: false);

        return [(new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->tree($read->tree), $this->forms($read->layout)];
    }

    private function holdsHardBreakBlock(): bool
    {
        return $this->form === 'div'
            && (str_contains($this->source, self::HARD_BREAKS) || str_contains($this->source, Shape::DIV_FENCE . " \\\n"));
    }

    /**
     * C2-X-023: the opener or the class form, as the text has it. The claimed div itself, the first block, has no fact.
     */
    private function forms(Layout $layout): ?Layout
    {
        $facts = [];
        foreach ($layout->nodes as $entry) {
            if ($entry->hardBreakOpener !== null && $entry->path !== '/children/0') {
                $facts[] = new LayoutNode($entry->path, hardBreakOpener: $entry->hardBreakOpener);
            }
        }

        return $facts === [] ? null : new Layout($facts);
    }
}
