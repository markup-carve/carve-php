<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-117: the losses in the captions that the read-back of a write is not compared with. The comparison ends at a lost
 * block, so a caption below a section, which is written as its content, is written once more alone and has the reports that
 * it gets there. A caption with a loss that reads back as a paragraph is lost itself.
 *
 * @phpstan-import-type TreeWrite from \MarkupCarve\Carve\Writer\MovedLayout
 * @phpstan-type UnreadCaption = array{
 *   \MarkupCarve\Carve\Writer\CaptionPlace, \MarkupCarve\Carve\Ast\Node\Caption, \MarkupCarve\Carve\Writer\CaptionPlace|null
 * }
 *
 * @internal
 */
final class LostCaptions
{
    /**
     * @var string The line of a caption mark without content, and content below it.
     */
    private const BARE_MARK = '/\G\n[ \t>]*\^[ \t]*\n[ \t>]*[^ \t>\n]/';

    /**
     * @var string
     */
    private const CAPTION = '~^(.*?/caption)(?:/|$)~D';

    /**
     * @var string A field at the end of a path, behind the place of its node.
     */
    private const FIELD = '~(?<=/caption|/\d)/(?!children/|children$|caption$)[a-zA-Z]+(?:/[a-zA-Z]+(?:/\d+)*)?$~D';

    /**
     * @var int The characters that captions are written with alone, for each one of the source and for a short source. The
     *   definitions that many captions share would else make the work grow with both.
     */
    private const ROOM = 64;

    /**
     * @var int
     */
    private const LEAST_ROOM = 1 << 20;

    private readonly ReadonlyInput $arrays;

    private int $room = 0;

    /**
     * @var array<string, true> The paths of the blocks around a caption that were looked at.
     */
    private array $visited = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param TreeWrite $write Writes a small document that holds a caption.
     */
    public function __construct(private readonly NodeRead $read, private readonly Closure $write)
    {
        $this->arrays = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
    }

    public function with(Document $tree, ReadWrite $spelled): WriteResult
    {
        $written = $spelled->result;
        $lost = $this->lostBlocks($tree, $written);
        if ($lost === null) {
            return $written;
        }
        $entries = [];
        $known = [];
        $found = [];
        foreach ($written->diagnostics as $entry) {
            if (preg_match(self::CAPTION, (string)$entry->path, $match) === 1) {
                $found[$match[1]][] = $entry;
            } else {
                $entries[] = $entry;
                $known[(string)$entry->path] = true;
            }
        }
        $before = $found;
        $copy = new CaptionCopy($this->read, $tree);
        $wrappers = new RubyWrappers($this->read, $this->arrays);
        $lines = null;
        $around = [];
        $this->visited = [];
        $this->room = self::LEAST_ROOM + self::ROOM * strlen($written->source);
        foreach ($this->unread((new CaptionPlaces($this->read, $lost))->in($tree), $spelled) as [$place, $caption, $read]) {
            $path = $place->path . '/caption';
            $reports = $this->reportsIn($found[$path] ?? [], $caption, $path, $read, $wrappers, $written->source);
            if ($place->isBelowLost && !$this->isReported($reports, $caption, $path, $read?->caption)) {
                $lines ??= array_fill_keys(array_map($this->content(...), explode("\n", $written->source)), true);
                $reports = $this->reportsAlone($copy, $place, $caption, $reports, $lines, $read?->caption);
            }
            if ($reports === []) {
                unset($found[$path]);

                continue;
            }
            $found[$path] = (new CaptionEndBreaks($this->read))->with($reports, $caption, $path);
            $around += $place->isBelowLost ? $this->sectionsAround($tree, $place->path, $lost)
                : $this->lostRole($place, $read, $known);
        }

        if ($found === $before && $around === []) {
            return $written;
        }
        $entries = array_merge($entries, array_values($around), ...array_values($found));

        return new WriteResult($written->source, EntryOrder::sort($tree, $entries));
    }

    /**
     * `$entries`, the reports of a caption in the tree, as its read-back settles them.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\CaptionPlace|null $read
     * @param \MarkupCarve\Carve\Writer\RubyWrappers $wrappers
     * @param string $source
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function reportsIn(
        array $entries,
        Caption $caption,
        string $path,
        ?CaptionPlace $read,
        RubyWrappers $wrappers,
        string $source,
    ): array {
        if ($entries === []) {
            return [];
        }
        $entries = $wrappers->settled($entries, $caption, $path, $read?->caption);

        if ($read === null || $read->caption !== null) {
            return $entries;
        }

        return $this->withLostCaption($entries, $caption, $path, $this->isJoinedToMark($read->host, $source));
    }

    /**
     * The report of the role of an image that reads as text with its caption mark, unless `$known` holds it.
     *
     * @param \MarkupCarve\Carve\Writer\CaptionPlace $place
     * @param \MarkupCarve\Carve\Writer\CaptionPlace|null $read
     * @param array<string, true> $known The reported paths.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lostRole(CaptionPlace $place, ?CaptionPlace $read, array $known): array
    {
        $path = $place->path . '/role';
        if (
            !$place->host instanceof Paragraph || $place->host->role === null || !$read?->host instanceof Paragraph
            || $read->host->role !== null || isset($known[$path])
        ) {
            return [];
        }

        return [$path => (new LossEntry())->field($place->host, $place->path, 'role')];
    }

    /**
     * The reports of the sections around the block at `$path` that `$lost` does not hold, by path.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param string $path
     * @param array<string, true> $lost
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function sectionsAround(Document $tree, string $path, array $lost): array
    {
        $found = [];
        while (preg_match('~^(.+)/(?:children|fallback)/\d+$~D', $path, $match) === 1 && !isset($this->visited[$match[1]])) {
            $path = $match[1];
            $this->visited[$path] = true;
            $node = $this->read->at($tree, $path);
            if ($node instanceof Section && !isset($lost[$path])) {
                $found[$path] = (new LossEntry())->node($node, $path);
            }
        }

        return $found;
    }

    /**
     * The paths of the lost sections and extensions, or null where the write has nothing to look for in a caption.
     *
     * @return array<string, true>|null
     */
    private function lostBlocks(Document $tree, WriteResult $written): ?array
    {
        $lost = [];
        $hasCaption = false;
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($entry->code->value === 'writer-refused') {
                return null;
            }
            $hasCaption = $hasCaption || str_contains($path, '/caption/');
            if ($entry->code->value !== 'structure-unspellable') {
                continue;
            }
            $node = $this->read->at($tree, $path);
            if ($node instanceof Section || $node instanceof BlockExtension) {
                $lost[$path] = true;
            }
        }

        return $lost === [] && !$hasCaption ? null : $lost;
    }

    /**
     * The captions that the source does not give back, each with its block in the source. The blocks of a type
     * are matched by their number, so without a match a caption counts as one that does not read back.
     *
     * @param array<string, array<\MarkupCarve\Carve\Writer\CaptionPlace>> $places
     * @param \MarkupCarve\Carve\Writer\ReadWrite $spelled
     *
     * @return iterable<UnreadCaption>
     */
    private function unread(array $places, ReadWrite $spelled): iterable
    {
        $written = $places === [] ? [] : (new CaptionPlaces($this->read))->in($spelled->source());
        foreach ($places as $type => $hosts) {
            $isMatched = count($hosts) === count($written[$type] ?? []);
            foreach ($hosts as $at => $place) {
                if ($place->caption === null || $place->caption->children === []) {
                    continue;
                }
                $read = $isMatched ? $written[$type][$at] : null;
                if ($read?->caption === null || !$this->isEqual($place->caption, $read->caption)) {
                    yield [$place, $place->caption, $read];
                }
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node\Caption|null $read
     */
    private function isReported(array $entries, Caption $caption, string $path, ?Caption $read): bool
    {
        return $read !== null && (new ReportedLosses($this->arrays))->areAll($entries, $caption, $path, $read);
    }

    private function isEqual(Caption $caption, Caption $read): bool
    {
        return TreeEquality::equal($this->arrays->subtree($caption), $this->arrays->subtree($read));
    }

    /**
     * Whether what stands below the bare caption mark behind the block `$read` reads as one paragraph with it.
     */
    private function isJoinedToMark(Node $read, string $source): bool
    {
        if ($read instanceof Paragraph) {
            return count($read->children) > 3;
        }
        $end = $this->read->offsets($read)[1] ?? null;

        return $end !== null && preg_match(self::BARE_MARK, $source, $match, 0, $end) === 1;
    }

    /**
     * `$entries` with the report of `$caption` itself. Where its mark and its content read as one paragraph, the line end
     * between them reads as a break, so the caption has no report for the break that ends it.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param string $path
     * @param bool $isJoined
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function withLostCaption(array $entries, Caption $caption, string $path, bool $isJoined): array
    {
        if (in_array($path, $this->paths($entries), true)) {
            return $entries;
        }
        $blocks = $this->read->childList($caption);
        $content = $this->read->childList(end($blocks) ?: null);
        $last = $path . '/children/' . array_key_last($blocks) . '/children/' . array_key_last($content);
        if ($isJoined && end($content) instanceof SoftBreak) {
            $entries = array_filter($entries, static fn (Diagnostic $entry): bool => $entry->path !== $last);
        }

        return [(new LossEntry())->node($caption, $path), ...$entries];
    }

    /**
     * The reports of a caption that is written alone. `$entries`, its reports in the tree, stay for a node without one
     * there where a report on what is around the caption can stand for it. They all stay where the caption has other lines
     * and where no room is left.
     *
     * @param \MarkupCarve\Carve\Writer\CaptionCopy $copy
     * @param \MarkupCarve\Carve\Writer\CaptionPlace $place
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param array<string, true> $lines The lines of the source.
     * @param \MarkupCarve\Carve\Ast\Node\Caption|null $read What the caption reads back as in the source, if that is known.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function reportsAlone(
        CaptionCopy $copy,
        CaptionPlace $place,
        Caption $caption,
        array $entries,
        array $lines,
        ?Caption $read,
    ): array {
        if ($this->room <= 0) {
            return $entries;
        }
        $small = $copy->of($place, $caption);
        [$path, $alone] = [$place->path . '/caption', $copy->path() . '/caption'];
        $moved = new MovedLayout(static fn (string $at): ?string => str_starts_with($at . '/', $path . '/')
            ? $alone . substr($at, strlen($path)) : null);
        $written = ($this->write)($small, $moved);
        $this->room -= strlen($written->source);
        if (in_array('writer-refused', $written->codes(), true) || !$this->isSameWrite($written->source, $place, $lines, $read)) {
            return $entries;
        }
        $found = [];
        foreach ($written->diagnostics as $entry) {
            $at = (string)$entry->path;
            if (str_starts_with($at . '/', $alone . '/')) {
                $found[] = (new LossEntry())->at($entry, $path . substr($at, strlen($alone)));
            }
        }

        // A report on what is around the caption can stand for losses in it. That of the caption itself covers them.
        $isWhole = count($found) === count($written->diagnostics) || in_array($path, $this->paths($found), true);

        return $isWhole ? $found : [...$found, ...$this->unnamed($entries, $found)];
    }

    /**
     * The reports of `$entries` whose node, or a field of it, `$found` does not name.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $found
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function unnamed(array $entries, array $found): array
    {
        $named = array_fill_keys(array_map($this->nodePath(...), $this->paths($found)), true);

        return array_values(array_filter(
            $entries,
            fn (Diagnostic $entry): bool => !isset($named[$this->nodePath((string)$entry->path)]),
        ));
    }

    /**
     * The path of the node that a report names, or the one that holds the named field.
     */
    private function nodePath(string $path): string
    {
        return (string)preg_replace(self::FIELD, '', $path);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string>
     */
    private function paths(array $entries): array
    {
        return array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $entries);
    }

    /**
     * Whether the only caption of `$source` loses what the one of `$place` does: it reads as `$read` too or, where that is not
     * known, has the same lines, all of which `$lines` hold.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Writer\CaptionPlace $place
     * @param array<string, true> $lines
     * @param \MarkupCarve\Carve\Ast\Node\Caption|null $read
     */
    private function isSameWrite(string $source, CaptionPlace $place, array $lines, ?Caption $read): bool
    {
        if ($read === null) {
            return $this->holdsLines($source, $lines);
        }
        $hosts = (new CaptionPlaces($this->read))->in((new ReadbackParse())->tree($source, true))[$place->host::class] ?? [];
        // A quote that holds the block stands in front of it.
        $alone = $hosts === [] ? null : end($hosts)->caption;

        return $alone !== null && $this->isEqual($alone, $read);
    }

    /**
     * Whether `$lines` hold each line of the only caption of `$source`, which stands behind its block.
     *
     * @param string $source
     * @param array<string, true> $lines
     */
    private function holdsLines(string $source, array $lines): bool
    {
        $isCaption = false;
        foreach (explode("\n", $source) as $line) {
            $content = $this->content($line);
            $isCaption = $isCaption || str_starts_with($content, '^');
            if ($isCaption && !isset($lines[$content]) && preg_match('/^:{3,}$/D', $content) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * A line without the indent and the quote marks in front of it.
     */
    private function content(string $line): string
    {
        return ltrim($line, " \t>");
    }
}
