<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use WeakMap;

/**
 * C2-I-081, C2-I-084: the references to headings of a document whose headings hold snippet uses. The parse resolved
 * them on the text without the copies, so only the headings that hold a use can change what a reference finds.
 *
 * @internal
 */
final class TypedHeadingReferences
{
    /**
     * The first heading of each expanded text among those that hold a use, by its place.
     *
     * @var array<string, int>
     */
    private array $expanded = [];

    /**
     * The first heading of each expanded text, read when a reference lost the heading the parse gave it.
     *
     * @var array<string, int>|null
     */
    private ?array $all = null;

    /**
     * The place of the heading each destination of the parse names, null where two headings have its id.
     *
     * @var array<string, int|null>
     */
    private array $places = [];

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, string|null> $ids The id each heading is written with, by its place.
     * @param array<int, string> $texts The expanded text of each heading that holds a use, by its place.
     * @param \MarkupCarve\Carve\Html\Typed\TypedPlainText $text
     * @param array<string, string> $keyTexts The key texts the parse read (ParseOrigin).
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    public function __construct(
        private readonly array $headings,
        private readonly array $ids,
        private readonly array $texts,
        private readonly TypedPlainText $text,
        private array $keyTexts,
        private readonly ?array $quotes,
    ) {
        // TypedHeadingIds adds the headings with an authored id last.
        ksort($texts);
        foreach ($texts as $at => $expanded) {
            $this->add($this->expanded, $expanded, $at);
        }
        foreach ($headings as $at => $heading) {
            $id = $heading->attrs->id ?? $heading->generatedId;
            if ($id !== null) {
                $this->places['#' . $id] = array_key_exists('#' . $id, $this->places) ? null : $at;
            }
        }
    }

    /**
     * The destinations that differ from those of the parse, false for a reference that names no heading.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node\Link> $references
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string|false>|null
     */
    public function changed(array $references): ?WeakMap
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string|false> $changed */
        $changed = new WeakMap();
        foreach ($references as $link) {
            $at = $this->heading($link);
            $destination = $at === null ? null : '#' . $this->ids[$at];
            if ($destination !== $link->href) {
                $changed[$link] = $destination ?? false;
            }
        }

        return count($changed) === 0 ? null : $changed;
    }

    /**
     * The place of the heading a reference names.
     */
    private function heading(Link $link): ?int
    {
        $key = (string)$link->key;
        $text = $this->keyTexts[$key] ??= $this->keyText($key);
        $expanded = $this->expanded[$text] ?? null;
        if ($link->href === null) {
            // The parse read every heading without a use and found none.
            return $expanded;
        }
        $parsed = $this->places[$link->href] ?? null;
        if ($parsed === null || isset($this->texts[$parsed])) {
            return $this->all()[$text] ?? null;
        }

        return $expanded === null ? $parsed : min($parsed, $expanded);
    }

    /**
     * @return array<string, int>
     */
    private function all(): array
    {
        if ($this->all === null) {
            $this->all = [];
            foreach ($this->headings as $at => $heading) {
                $this->add($this->all, $this->texts[$at] ?? $this->text->of($heading->children), $at);
            }
        }

        return $this->all;
    }

    /**
     * @param array<string, int> $places
     * @param string $text
     * @param int $at
     */
    private function add(array &$places, string $text, int $at): void
    {
        $text = Resolver::nfc(Chars::fold($text));
        if ($text !== '' && $this->ids[$at] !== null) {
            $places[$text] ??= $at;
        }
    }

    /**
     * C2-I-084: the folded plain text of a key read as inline content.
     */
    private function keyText(string $key): string
    {
        $nodes = InlineRunner::parse($key, [0, strlen($key)], new InlineContext());

        return Resolver::nfc(Chars::fold(PlainText::of($nodes, quotes: $this->quotes)));
    }
}
