<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Json\DeepJson;

/**
 * Decides which imports the writer reads back.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class ReadBack
{
    /**
     * The input bytes up to which the writer reads a titled import back. A larger import keeps the local write: a parse
     * of one 32,000-span paragraph does not fit beside it (carve-php#5664, #5722).
     *
     * @var int
     */
    private const READ_BACK_BYTES = 64 * 1024;

    /**
     * C2-W-040: the containers whose quoted title rereads escapes, which the local write cannot check.
     *
     * @var array<string, true>
     */
    private const QUOTED_TITLES = ['div' => true, 'admonition' => true, 'directive' => true];

    /**
     * @var array<string, true>
     */
    private const NOTE_CALLS = ['footnote_ref' => true, 'inline_footnote' => true];

    /**
     * Whether the writer reads the import back, as carve-js does for every write: only where a quoted container title
     * can spell a quote or a backslash, a line of an alt text opens a list item, or a bracket follows a shortcut
     * reference, since the other importer trees read back as written and a read-back costs a parse.
     *
     * @param string $html
     * @param array<DecodedValue> $document
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    public function needed(string $html, array $document, ImportContext $context): bool
    {
        if ($context->altMarker) {
            return true;
        }
        if (strlen($html) > self::READ_BACK_BYTES) {
            return false;
        }
        /** @var array<array<DecodedValue>> $pending */
        $pending = [$document];
        while (($node = array_pop($pending)) !== null) {
            $type = $node['type'] ?? null;
            if (is_string($type) && isset(self::QUOTED_TITLES[$type]) && $this->quotesInTitle($node['title'] ?? null)) {
                return true;
            }
            $children = $node['children'] ?? null;
            $shortcut = false;
            foreach (is_array($children) ? $children : [] as $child) {
                if (!is_array($child)) {
                    continue;
                }
                if ((($shortcut || ($child['type'] ?? null) === 'inline_footnote')) && $this->needsReader($child, $shortcut)) {
                    return true;
                }
                $shortcut = ($child['refForm'] ?? null) === 'shortcut';
                if (isset($child['children'])) {
                    $pending[] = $child;
                }
            }
        }

        return false;
    }

    /**
     * Whether a bracket text behind a shortcut reference, or a note call inside an inline footnote, stands in the slot.
     *
     * @param array<DecodedValue> $child
     * @param bool $afterShortcut
     */
    private function needsReader(array $child, bool $afterShortcut): bool
    {
        if (($child['type'] ?? null) === 'inline_footnote') {
            return $this->holdsNote($child);
        }

        return $afterShortcut && is_string($child['value'] ?? null) && str_starts_with($child['value'], '[');
    }

    /**
     * C2-I-089: a note call inside an inline footnote reads as text.
     *
     * @param array<DecodedValue> $note
     */
    private function holdsNote(array $note): bool
    {
        $pending = [$note];
        while (($node = array_pop($pending)) !== null) {
            $children = $node['children'] ?? null;
            foreach (is_array($children) ? $children : [] as $child) {
                if (!is_array($child)) {
                    continue;
                }
                if (is_string($child['type'] ?? null) && isset(self::NOTE_CALLS[$child['type']])) {
                    return true;
                }
                $pending[] = $child;
            }
        }

        return false;
    }

    /**
     * C2-W-040: a title spells a quote or a backslash only from a string holding one, a tooltip or an attribute value.
     */
    private function quotesInTitle(mixed $title): bool
    {
        if (!is_array($title) || $title === []) {
            return false;
        }

        return preg_match('/\\\\["\\\\]|"(?:tooltip|keyValues)":/', (string)json_encode($title, 0, DeepJson::DEPTH)) === 1;
    }
}
