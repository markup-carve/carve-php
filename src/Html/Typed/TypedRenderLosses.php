<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\OffsetRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Diagnostics\TypedNodePaths;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Html\RenderLossRange;

/**
 * The render-loss entries of a render of readonly nodes (C2-H-132, C2-A-173): each loss with the path, range and
 * file of its node.
 *
 * @internal
 */
final class TypedRenderLosses
{
    public function __construct(private readonly Options $o)
    {
    }

    /**
     * C2-H-204: the losses `allowLosses` does not name, which alone count for `strictLosses` and `maxLosses`.
     *
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     *
     * @return list<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public function counted(array $losses): array
    {
        if ($this->o->allowLosses === []) {
            return $losses;
        }

        return array_values(array_filter($losses, fn (RenderLoss $loss): bool => !isset($this->o->allowLosses[$loss->code])));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     * @param string|null $source The source the node offsets point into; null for a tree without one.
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $authored The tree before expansion, when `$doc`
     *   is an expanded view.
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node, string): bool)|null $skips The slots of `$doc` whose nodes have no
     *   path of their own there.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function diagnostics(Document $doc, array $losses, ?string $source, ?Document $authored = null, ?Closure $skips = null): array
    {
        $targets = [];
        foreach ($losses as $loss) {
            if ($loss->at !== null) {
                $targets[] = $loss->at;
            }
        }
        // A node the expansion kept is located in the authored tree, as the engine locates it; only the nodes it
        // rebuilt are located in the view.
        $paths = (new TypedNodePaths())->collect($authored ?? $doc, $targets);
        if ($authored !== null) {
            $missing = array_values(array_filter($targets, static fn (Node $node): bool => !isset($paths[$node])));
            foreach ((new TypedNodePaths($skips))->collect($doc, $missing) as $node => $path) {
                $paths[$node] = $path;
            }
        }
        $out = [];
        $ranges = new RenderLossRange();
        foreach ($losses as $loss) {
            $node = $loss->at;
            $path = $node === null ? '' : ($paths[$node] ?? null);
            if ($path !== null && $loss->field !== null) {
                $path .= '/' . str_replace(['~', '/'], ['~0', '~1'], $loss->field);
            }
            [$start, $end] = $this->range($source, $loss, $ranges);
            $file = $loss->file ?? $this->position($node)?->file;
            $out[] = new Diagnostic(
                new RecordCode(
                    $loss->code,
                ),
                $this->o->strictLosses ? Severity::Error : Severity::from($loss->severity),
                Channel::RenderLoss,
                $loss->message,
                $path,
                (new OffsetRange())($start, $end),
                $file,
            );
        }

        return $out;
    }

    /**
     * The node's range, narrowed to the dropped attribute or the denied destination where the source holds it.
     *
     * @return array{0: int, 1: int}
     */
    private function range(?string $source, RenderLoss $loss, RenderLossRange $ranges): array
    {
        $pos = $this->position($loss->at);
        if ($pos === null) {
            return [-1, -1];
        }
        $start = $pos->startOffset;
        $end = $pos->endOffset;
        // C2-N-063: a node of an included file is ranged in that file, by its own position, not by a search of the source.
        if ($source === null || $pos->file !== null) {
            return [$start, $end];
        }

        if (isset($loss->slots['attribute'])) {
            return $this->attributeRange($source, $loss, $start, $end);
        }
        if (isset($loss->slots['definitionStart'])) {
            $from = (int)$loss->slots['definitionStart'];
            $text = substr($source, $from, (int)$loss->slots['definitionEnd'] - $from);
            $colon = strpos($text, ']:');
            $url = (string)$loss->slots['url'];
            $at = $colon === false ? false : strpos($text, $url, $colon + 2);
            if ($at !== false) {
                return [$from + $at, $from + $at + strlen($url)];
            }
        }

        return match (DiagnosticCode::tryFrom($loss->code)) {
            DiagnosticCode::CarrierAttributeDropped => $this->carrierRange($source, $loss->slots['key'] ?? null, $start, $end),
            DiagnosticCode::DestinationDenied => $this->destinationRange($source, $loss->at, $start, $end, $ranges),
            default => [$start, $end],
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function attributeRange(string $source, RenderLoss $loss, int $start, int $end): array
    {
        $text = substr($source, $start, $end - $start);
        $name = preg_quote((string)$loss->slots['attribute'], '/');
        $value = (string)$loss->slots['value'];
        $offset = (int)$loss->slots['offset'];
        if (preg_match('/[{ \t]' . $name . '=["\x27]?/i', $text, $match, PREG_OFFSET_CAPTURE)) {
            $at = $match[0][1] + strlen($match[0][0]);
            if (substr($text, $at, strlen($value)) === $value) {
                return [$start + $at + $offset, $start + $at + (int)$loss->slots['end']];
            }
        }

        return [$start, $end];
    }

    /**
     * The dropped attribute through the end of its attribute block.
     *
     * @return array{0: int, 1: int}
     */
    private function carrierRange(string $source, string|int|null $key, int $start, int $end): array
    {
        $at = is_string($key) ? stripos($source, $key, $start) : false;
        if ($at === false || $at >= $end) {
            return [$start, $end];
        }
        $close = strpos($source, '}', $at);

        return [$at, $close === false ? $at + strlen((string)$key) : $close];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function destinationRange(string $source, ?Node $node, int $start, int $end, RenderLossRange $ranges): array
    {
        $url = $this->destinationOf($node);
        if ($url === null) {
            return [$start, $end];
        }
        if ((!$node instanceof Link && !$node instanceof Image) || $node->refForm !== null) {
            return $ranges->literalRange($source, $url, $start, $end);
        }
        $children = $node instanceof Link ? $node->children : [];
        $last = $children === [] ? null : $children[array_key_last($children)];
        $labelEnd = $last instanceof Node ? $this->position($last)?->endOffset : null;
        $alt = $node instanceof Image ? $node->alt : null;

        return $ranges->destinationRange($source, $url, $start, $end, $labelEnd, $alt);
    }

    private function destinationOf(?Node $node): ?string
    {
        return match (true) {
            $node instanceof Image => $node->src,
            $node instanceof Link, $node instanceof Autolink, $node instanceof Xref => $node->href,
            default => null,
        };
    }

    private function position(?Node $node): ?Position
    {
        $pos = $node !== null && property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $pos : null;
    }
}
