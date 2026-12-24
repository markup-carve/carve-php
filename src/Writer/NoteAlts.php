<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;

/**
 * C2-W-005, C2-W-097: behind an open `^[` an alt text can read back in the form of C2-W-097 that does not read back in
 * the image alone, so `AltSource` wrote another form. Here the form is tested where the image stands.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class NoteAlts
{
    /**
     * @var int The parses of one write at most (C2-W-133).
     */
    private const MAX_ROUNDS = 16;

    /**
     * @param \MarkupCarve\Carve\Writer\CompareSession $compare
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\TextWriteContext $text
     * @param array<string, DecodedValue> $options
     */
    public function __construct(
        private CompareSession $compare,
        private NodeRead $read,
        private TextWriteContext $text,
        private array $options,
    ) {
    }

    public function in(string $source): string
    {
        $note = $this->text->wroteOtherAltForm() ? strpos($source, '^[') : false;
        if ($note === false) {
            return $source;
        }
        $tree = $this->compare->read($source, $this->options);
        $found = $this->candidates($tree, $source, $note);
        if ($found === []) {
            return $source;
        }
        $print = $this->compare->print($tree);
        $all = $this->replaced($source, $found);
        if ($this->readsAs($all, $print)) {
            return $all;
        }
        $kept = [];
        foreach (count($found) === 1 ? [] : array_slice($found, 0, self::MAX_ROUNDS - 1) as $candidate) {
            if ($this->readsAs($this->replaced($source, [...$kept, $candidate]), $print)) {
                $kept[] = $candidate;
            }
        }

        return $this->replaced($source, $kept);
    }

    private function readsAs(string $source, string $print): bool
    {
        return $this->compare->print($this->compare->unpositioned($source, $this->options)) === $print;
    }

    /**
     * @param string $source
     * @param list<array{int, int, string}> $spans The offset, the length and the new text of each alt, in source order.
     */
    private function replaced(string $source, array $spans): string
    {
        $out = '';
        $from = 0;
        foreach ($spans as [$at, $length, $text]) {
            $out .= substr($source, $from, $at - $from) . $text;
            $from = $at + $length;
        }

        return $out . substr($source, $from);
    }

    /**
     * @return list<array{int, int, string}>
     */
    private function candidates(Node $node, string $source, int $note): array
    {
        $found = [];
        foreach ((new ImageRanges($this->read))->of($node) as $start => [, $image]) {
            $span = $this->candidate($image, $start, $source, $note);
            if ($span !== null) {
                $found[] = $span;
            }
        }

        return $found;
    }

    /**
     * @return array{int, int, string}|null
     */
    private function candidate(Image $image, int $start, string $source, int $note): ?array
    {
        $alt = $image->alt ?? '';
        // A reference keeps its raw text (C2-W-075).
        if ($start <= $note || !str_contains($alt, '[') && !str_contains($alt, ']') || $this->read->has($image, 'refForm')) {
            return null;
        }
        $written = $this->text->imageSpelling($alt, '()');
        $spelled = AltSpelling::spell($alt);
        $length = strlen($written);

        return $written !== $spelled && substr($source, $start + 2, $length + 1) === $written . ']'
            ? [$start + 2, $length, $spelled] : null;
    }
}
