<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Html\Escape;
use function strlen;

/**
 * The headings that a text may resolve to, and the footnote keys named beside them. The first certain heading of the walk
 * ends the choice.
 *
 * @internal
 */
final class IndexHeadingText
{
    /**
     * @var array<array-key, true>
     */
    public array $marks = [];

    /**
     * The id that writes the most bytes for each text, and whether it is the only choice.
     *
     * @var array<string, array{id: string, certain: bool}>
     */
    private array $ids = [];

    /**
     * The texts with a certain heading.
     *
     * @var array<string, true>
     */
    private array $closed = [];

    /**
     * The texts with a heading outside an extension.
     *
     * @var array<string, true>
     */
    private array $read = [];

    public function add(string $text, string $id, IndexHeadingPlace $place): void
    {
        $isLate = $place === IndexHeadingPlace::RepeatedNote && isset($this->read[$text]);
        if ($text === '' || $isLate || isset($this->closed[$text])) {
            return;
        }
        $certain = $place === IndexHeadingPlace::Body;
        $known = $this->ids[$text]['id'] ?? null;
        $longest = $known !== null && strlen(Escape::attr($known)) >= strlen(Escape::attr($id)) ? $known : $id;
        $this->ids[$text] = ['id' => $longest, 'certain' => $certain && $known === null];
        if ($certain) {
            $this->closed[$text] = true;
        }
        if ($place !== IndexHeadingPlace::Extension) {
            $this->read[$text] = true;
        }
    }

    /**
     * Any note may come first, but a note keeps the order of its own headings.
     */
    public function addNote(self $note, IndexHeadingPlace $place = IndexHeadingPlace::Note): void
    {
        foreach ($note->ids as $text => ['id' => $id]) {
            $this->add((string)$text, $id, $place);
        }
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Extension\View\IndexTarget>
     */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->ids as $text => ['id' => $id, 'certain' => $certain]) {
            $targets[$text] = new IndexTarget('#' . $id, certain: $certain);
        }

        return $targets;
    }
}
