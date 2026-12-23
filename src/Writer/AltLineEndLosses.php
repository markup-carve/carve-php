<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-016, C2-W-117: a carriage return before a line feed in an alt text is the end of its line in source, so the alt
 * text reads back without it.
 *
 * @internal
 */
final class AltLineEndLosses
{
    /**
     * @var string
     */
    private const LINE_END = "\r\n";

    /**
     * @var array<string>
     */
    private array $paths = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    public function with(Node $tree, WriteResult $written): WriteResult
    {
        if (!str_contains($written->source, self::LINE_END)) {
            return $written;
        }
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            $lost[(string)$entry->path] = true;
        }
        $this->collect($tree, '', $lost);
        if ($this->paths === []) {
            return $written;
        }
        $diagnostics = [];
        foreach ($written->diagnostics as $entry) {
            if (!$this->standsFor((string)$entry->path)) {
                $diagnostics[] = $entry;
            }
        }
        foreach ($this->paths as $path) {
            $diagnostics[] = new Diagnostic(
                new RecordCode('field-unspellable'),
                Severity::Warning,
                Channel::RenderLoss,
                'Carve source cannot spell the alt field of an image node here',
                $path,
            );
        }

        return new WriteResult($written->source, $diagnostics);
    }

    /**
     * The local write names the paragraph for a line end that no text of it holds.
     */
    private function standsFor(string $path): bool
    {
        if (!str_ends_with($path, '/value')) {
            return false;
        }
        $owner = substr($path, 0, -strlen('value'));
        foreach ($this->paths as $alt) {
            if (str_starts_with($alt, $owner)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, true> $lost
     */
    private function collect(Node $node, string $path, array $lost): void
    {
        if (isset($lost[$path])) {
            return;
        }
        if ($node instanceof Image) {
            if (str_contains((string)$node->alt, self::LINE_END) && !isset($lost[$path . '/alt'])) {
                $this->paths[] = $path . '/alt';
            }

            return;
        }
        foreach ($this->read->childList($node) as $at => $child) {
            $this->collect($child, $path . '/children/' . $at, $lost);
        }
        foreach ($this->read->nodes($node, 'title') ?? [] as $at => $child) {
            $this->collect($child, $path . '/title/' . $at, $lost);
        }
        $caption = $this->read->node($node, 'caption');
        if ($caption !== null) {
            $this->collect($caption, $path . '/caption', $lost);
        }
    }
}
