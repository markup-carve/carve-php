<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;

/**
 * C2-W-005, C2-W-097: beside an open `^[` an alt text can read back in a form that does not read back in the image
 * alone, so `AltSource` wrote a later one of its forms. Here the earlier ones are tested where the image stands, in all
 * leaf blocks at once.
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

    private NoteLeaves $blocks;

    private AltLines $lines;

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
        $this->blocks = new NoteLeaves($compare, $read, $options);
        $this->lines = new AltLines();
    }

    public function in(string $source): string
    {
        if (!$this->text->wroteOtherAltForm() || preg_match('/\^\\\\?\[/', $source, $note, PREG_OFFSET_CAPTURE) !== 1) {
            return $source;
        }
        $tree = $this->compare->read($source, $this->options);
        $leaves = $this->blocks->of($tree);
        $open = [];
        $prints = [];
        foreach ($leaves as $index => $leaf) {
            $alts = $this->alts($leaf, $source, $note[0][1]);
            if ($alts !== []) {
                $open[$index] = new NoteAltLeaf($alts);
                $prints[$index] = $this->blocks->fingerprint($leaf);
            }
        }
        for ($round = 0; $round < self::MAX_ROUNDS && $this->isOpen($open); $round++) {
            $read = $this->blocks->read($this->trial($source, $open));
            foreach ($open as $index => $leaf) {
                if ($leaf->isOpen()) {
                    $same = count($read) === count($leaves) && $this->blocks->fingerprint($read[$index]) === $prints[$index];
                    $leaf->decide($same);
                }
            }
        }
        foreach ($open as $leaf) {
            $leaf->settle();
        }
        $result = $this->trial($source, $open);

        return $result !== $source && $this->blocks->same($result, $tree) ? $result : $source;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\NoteAltLeaf> $leaves
     */
    private function isOpen(array $leaves): bool
    {
        foreach ($leaves as $leaf) {
            if ($leaf->isOpen()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $source
     * @param array<int, \MarkupCarve\Carve\Writer\NoteAltLeaf> $leaves
     */
    private function trial(string $source, array $leaves): string
    {
        $replaced = [];
        foreach ($leaves as $leaf) {
            $replaced += $leaf->replaced();
        }
        ksort($replaced);
        $out = '';
        $from = 0;
        foreach ($replaced as $start => [$end, $text]) {
            $out .= substr($source, $from, $start - $from) . $text;
            $from = $end;
        }

        return $out . substr($source, $from);
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\NoteAlt>
     */
    private function alts(Node $leaf, string $source, int $note): array
    {
        $found = [];
        foreach ((new ImageRanges($this->read))->of($leaf) as $start => [$end, $image]) {
            // A reference keeps its raw text (C2-W-075).
            $alt = $end > $note && !$this->read->has($image, 'refForm') ? $this->alt($image, $start + 2, $source) : null;
            if ($alt !== null) {
                $found[] = $alt;
            }
        }

        return $found;
    }

    private function alt(Image $image, int $start, string $source): ?NoteAlt
    {
        $alt = $image->alt ?? '';
        $written = $this->text->imageSpelling($alt, '()');
        $forms = [];
        $earlier = [AltSpelling::spell($alt), AltSpelling::spell($alt, bare: true), AltSpelling::spell($alt, swap: false)];
        foreach ($earlier as $form) {
            if ($form === $written) {
                break;
            }
            $forms[] = $form;
        }
        if ($forms === []) {
            return null;
        }
        foreach ([false, true] as $inCell) {
            $text = $this->lines->escaped($written, $inCell);
            if (substr($source, $start, strlen($text) + 1) === $text . ']') {
                $forms = array_map(fn (string $form): string => $this->lines->escaped($form, $inCell), $forms);

                return new NoteAlt($start, $start + strlen($text), array_values(array_unique($forms)));
            }
        }

        return null;
    }
}
