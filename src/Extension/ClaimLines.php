<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Generated\Tables;
use WeakMap;
use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function rtrim;
use function str_contains;
use function str_pad;
use function str_starts_with;
use function strlen;
use function strspn;
use function substr;

/**
 * The bodies of the divs inside a claimed div, cut from the lines written for it, so that a nest of claims is written
 * once and not once per level (carve-js `ClaimLines`).
 *
 * @internal
 */
final class ClaimLines
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Div, string>
     */
    private WeakMap $bodies;

    private ?EngineOptions $parseOptions = null;

    public function __construct()
    {
        $this->bodies = new WeakMap();
    }

    /**
     * The body of `$div` as `ExtensionSource::divParts()` reads it from its write alone, where a div around it gave it.
     */
    public function bodyOf(Div $div): ?string
    {
        return $this->bodies[$div] ?? null;
    }

    /**
     * Notes the bodies of the divs inside `$div`, written as `$written`. A backslash marks an escape the writer may
     * have placed for the group around a div, which that div written alone can spell otherwise.
     */
    public function noteInner(Div $div, string $written): void
    {
        if (str_contains($written, '\\') || !self::givesInnerLines($div)) {
            return;
        }
        $this->parseOptions ??= EngineOptions::from([], ['parse', 'resolve']);
        $read = (new TypedParse($this->parseOptions))->parse($written, true, findings: false)->tree->children;
        $root = $read[0] ?? null;
        if (count($read) !== 1 || !$root instanceof Div) {
            return;
        }
        $lines = explode("\n", $written);
        $pending = [new PlacedBlock($div, $root, '')];
        while (($placed = array_pop($pending)) !== null) {
            if ($placed->own !== $div && $placed->own instanceof Div) {
                $this->note($placed, $lines);
            }
            if (self::writesPlain($placed->own)) {
                foreach (self::placedChildren($placed, $lines) as $child) {
                    $pending[] = $child;
                }
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Extension\PlacedBlock $placed
     * @param list<string> $lines
     */
    private function note(PlacedBlock $placed, array $lines): void
    {
        $pos = self::posOf($placed->read);
        if ($pos === null || !$placed->own instanceof Div) {
            return;
        }
        $inner = self::withoutPrefix($lines, $pos, self::blockPrefix($placed->prefix, $pos));
        $run = $inner === null ? '' : substr($inner[0], 0, strspn($inner[0], ':'));
        if ($inner === null || strlen($run) < 3 || $inner[count($inner) - 1] !== $run) {
            return;
        }
        $body = count($inner) > 2 ? implode("\n", array_slice($inner, 1, -1)) . "\n" : '';
        $this->bodies[$placed->own] = $body === "\n" ? '' : $body;
    }

    /**
     * Containers that write their blocks as those blocks are written alone, but for a prefix on each line. In a
     * hard-break block a hard break is a bare line end.
     */
    private static function writesPlain(Node $node): bool
    {
        $plain = $node instanceof Div || $node instanceof Admonition || $node instanceof Directive
            || $node instanceof FigureGroup || $node instanceof ListNode || $node instanceof ListItem
            || $node instanceof BlockQuote || $node instanceof DefinitionList || $node instanceof DefinitionDescription;

        return $plain && !in_array('hardbreaks', $node->attributes()->classes ?? [], true);
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private static function blocksOf(Node $node): array
    {
        $children = match (true) {
            $node instanceof Div, $node instanceof Admonition, $node instanceof Directive, $node instanceof FigureGroup,
            $node instanceof ListNode, $node instanceof ListItem, $node instanceof BlockQuote,
            $node instanceof DefinitionList, $node instanceof DefinitionDescription => $node->children,
            default => [],
        };

        return array_values(array_filter($children, static fn ($child): bool => $child instanceof Node));
    }

    private static function posOf(Node $node): ?Position
    {
        return match (true) {
            $node instanceof Div, $node instanceof Admonition, $node instanceof Directive, $node instanceof FigureGroup,
            $node instanceof ListNode, $node instanceof ListItem, $node instanceof BlockQuote,
            $node instanceof DefinitionList, $node instanceof DefinitionDescription => $node->pos,
            default => null,
        };
    }

    /**
     * Whether the lines of `$div` give those of a div inside it. At the depth cap (C2-B-190) nothing opens, so text
     * there is spelled without the escapes it needs in a div written alone.
     */
    private static function givesInnerLines(Div $div): bool
    {
        $found = false;
        $pending = [[$div, 1, true]];
        while (($entry = array_pop($pending)) !== null) {
            [$at, $level, $outerPlain] = $entry;
            if ($level >= Tables::BLOCK_DEPTH) {
                return false;
            }
            $plain = $outerPlain && self::writesPlain($at);
            foreach (self::blocksOf($at) as $child) {
                $found = $found || ($plain && $child instanceof Div);
                $pending[] = [$child, $level + 1, $plain];
            }
        }

        return $found;
    }

    /**
     * The lines of `$pos` without the prefix of their container, or null when one does not hold it.
     *
     * @param list<string> $lines
     * @param string $prefix
     * @param \MarkupCarve\Carve\Ast\Value\Position $pos
     *
     * @return non-empty-list<string>|null
     */
    private static function withoutPrefix(array $lines, Position $pos, string $prefix): ?array
    {
        $blank = rtrim($prefix);
        // The marker of an item can stand before the first line.
        $out = [substr($lines[$pos->startLine - 1] ?? '', strlen($prefix))];
        foreach (array_slice($lines, $pos->startLine, $pos->endLine - $pos->startLine) as $line) {
            if (str_starts_with($line, $prefix)) {
                $out[] = substr($line, strlen($prefix));
            } elseif ($line === $blank) {
                $out[] = '';
            } else {
                return null;
            }
        }

        return $out;
    }

    /**
     * The prefix of the lines of the block at `$pos`, in a container whose lines start with `$prefix`.
     */
    private static function blockPrefix(string $prefix, Position $pos): string
    {
        return str_pad($prefix, $pos->startColumn - 1);
    }

    /**
     * The prefix of the lines inside `$node`: a quote in its marker form adds a marker, one in a fence does not.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $prefix
     * @param list<string> $lines
     */
    private static function innerPrefix(Node $node, string $prefix, array $lines): string
    {
        $pos = self::posOf($node);
        if ($pos === null) {
            return $prefix;
        }
        $own = self::blockPrefix($prefix, $pos);
        $last = $lines[$pos->endLine - 1] ?? '';

        return $node instanceof BlockQuote && substr($last, strlen($own), 1) === '>' ? $own . '> ' : $own;
    }

    /**
     * The blocks below `$placed` whose types read back.
     *
     * @param \MarkupCarve\Carve\Extension\PlacedBlock $placed
     * @param list<string> $lines
     *
     * @return list<\MarkupCarve\Carve\Extension\PlacedBlock>
     */
    private static function placedChildren(PlacedBlock $placed, array $lines): array
    {
        $inner = self::innerPrefix($placed->read, $placed->prefix, $lines);
        $own = self::blocksOf($placed->own);
        $read = self::blocksOf($placed->read);
        if (count($own) !== count($read)) {
            return [];
        }
        $out = [];
        foreach ($own as $at => $child) {
            if ($read[$at]->type() === $child->type()) {
                $out[] = new PlacedBlock($child, $read[$at], $inner);
            }
        }

        return $out;
    }
}
