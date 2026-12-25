<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Whether the lines of a container so far end in a block attribute group. djot.js reads such a group as a block of its
 * own, also while it is open, so no lazy line continues it.
 *
 * @internal
 */
final class DjotOpenRun
{
    private ?string $state = null;

    private bool $complete = false;

    private int $indent = 0;

    /**
     * Whether a block can start on the next line: not below the text of a paragraph.
     */
    private bool $fresh = true;

    public function __construct(private readonly DjotListParser $lists)
    {
    }

    /**
     * Whether the last line belongs to a group, open or complete.
     */
    public function endsInGroup(): bool
    {
        return $this->state !== null || $this->complete;
    }

    /**
     * @param string $line A line without the markers of the container.
     */
    public function read(string $line): void
    {
        $this->complete = false;
        $text = ltrim($line, " \t");
        $indent = strlen($line) - strlen($text);
        if (trim($text) === '') {
            $this->state = null;
            $this->fresh = true;

            return;
        }
        if ($this->state !== null && $indent > $this->indent) {
            $this->feed($this->state, $text, 0);

            return;
        }
        $fresh = $this->state === null && $this->fresh;
        $this->state = null;
        while (preg_match('/^>[ \t]+/', $text, $match) === 1 || $this->lists->parseListItemMarker($text) !== null) {
            $rest = isset($match[0]) ? substr($text, strlen($match[0])) : ($this->lists->parseListItemMarker($text)['content'] ?? '');
            $indent += strlen($text) - strlen($rest);
            $text = $rest;
            $fresh = $fresh || !isset($match[0]);
            $match = [];
        }
        $this->fresh = false;
        if ($fresh && str_starts_with($text, '{')) {
            $this->indent = $indent;
            $this->feed('scan', $text, 1);
        }
    }

    private function feed(string $state, string $text, int $at): void
    {
        [$state, $end] = DjotAttributeOpener::advance($state, $text . "\n", $at);
        $this->state = $state === 'done' || $state === 'fail' ? null : $state;
        $this->complete = $state === 'done' && trim(substr($text, $end + 1)) === '';
        $this->fresh = $this->complete;
    }
}
