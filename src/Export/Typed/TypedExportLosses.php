<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\IncludeChains;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\StrictLosses;
use SplObjectStorage;

/**
 * The losses of a readonly export, reported as Exporter::finish() reports those of the engine path: in the order they
 * were recorded, with the JSON pointer and the source range of their node, or the document's for none.
 *
 * @internal
 */
final class TypedExportLosses
{
    /**
     * The slot order entry of an extension's named slots.
     *
     * @var string
     */
    private const SLOTS = 'slots.*';

    /**
     * @var string
     */
    private const FALLBACK = 'fallback';

    /**
     * @var array<array{0: string, 1: string, 2: string, 3: \MarkupCarve\Carve\Ast\Node|null}>
     */
    private array $losses = [];

    private bool $isBudgetReported = false;

    /**
     * The nodes a writer copied without their caption, by the node of the tree they stand for.
     *
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private SplObjectStorage $copies;

    /**
     * @param bool $writesFallback Whether the export writes the fallback of an extension, not its slots: a node that both
     *   hold is located in the one that was written (C2-H-205).
     */
    public function __construct(private readonly bool $writesFallback = false)
    {
        $this->copies = new SplObjectStorage();
    }

    /**
     * The derived-text budget is reported once, by the snippet expansion or by the writer (C2-H-201).
     */
    public function record(?Node $node, string $code, string $message, string $severity = 'warning'): void
    {
        if ($code === 'derived-text-budget') {
            if ($this->isBudgetReported) {
                return;
            }
            $this->isBudgetReported = true;
        }
        $this->losses[] = [$code, $severity, $message, $node === null ? null : $this->copies[$node] ?? $node];
    }

    /**
     * Takes back the loss of each abbreviation definition whose expansion a written `<abbr>` carries (C2-T-084).
     *
     * @param array<array<string, true>> $expansions The written expansions by the key of their abbreviation.
     */
    public function settleAbbreviations(array $expansions): void
    {
        if ($expansions === []) {
            return;
        }
        foreach ($this->losses as $at => [$code, , , $node]) {
            if (
                $code === ExportLossCode::MarkdownAbbreviationDropped->value && $node instanceof AbbreviationDef
                && isset($expansions[$node->key][$node->expansion])
            ) {
                unset($this->losses[$at]);
            }
        }
    }

    /**
     * A loss on `$copy` is reported on `$original`, the node of the tree it was copied from.
     */
    public function copied(Node $copy, Node $original): void
    {
        $this->copies[$copy] = $this->copies[$original] ?? $original;
    }

    /**
     * Placement::standIn() for the nodes a snippet expansion placed: a loss on one is reported on the authored node it
     * stands for. The uses the expansion refused are the first losses of the export (C2-N-093, C2-N-094).
     *
     * @param \MarkupCarve\Carve\Export\Typed\TypedStandIns $standIns
     */
    public function standIns(TypedStandIns $standIns): void
    {
        $this->copies->addAll($standIns->all());
        foreach ($standIns->refusals as $refusal) {
            if ($refusal->message !== null) {
                $this->record($refusal->authored ?? $refusal->use, $refusal->code, $refusal->message);
            }
        }
    }

    /**
     * Exporter::finish(): the first `maxLosses` losses, or the export error under `strictLosses`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc The tree the export wrote.
     * @param string $output
     * @param \MarkupCarve\Carve\EngineOptions $options
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $authored The tree before its snippet uses were expanded;
     *   a node it holds is located there (C2-A-173).
     *
     * @throws \MarkupCarve\Carve\Export\CarveExportError
     */
    public function finish(Document $doc, string $output, Options $options, ?Document $authored = null): ExportResult
    {
        $kept = [];
        $suppressed = 0;
        if ($this->losses !== []) {
            $paths = $this->paths($doc);
            if ($authored !== null && $authored !== $doc) {
                $paths->addAll($this->paths($authored));
            }
            $chains = $authored === null ? new IncludeChains($doc) : new IncludeChains($authored, $doc);
            foreach ($this->losses as [$code, $severity, $message, $node]) {
                // C2-H-204: an allowed loss is left out of the record.
                if (isset($options->allowLosses[$code])) {
                    continue;
                }
                if (count($kept) >= $options->maxLosses) {
                    $suppressed++;

                    continue;
                }
                $pos = $node !== null && property_exists($node, 'pos') ? $node->pos : null;
                $pos = $pos instanceof Position ? $pos : null;
                $kept[] = new Diagnostic(
                    new RecordCode(
                        $code,
                    ),
                    Severity::from($severity),
                    Channel::RenderLoss,
                    $message,
                    $node === null ? '' : $paths[$node] ?? null,
                    $pos === null ? null : new ByteRange($pos->startOffset, $pos->endOffset),
                    $pos?->file,
                    includedBy: $chains->of($node, $pos?->file),
                );
            }
        }
        if ($options->strictLosses && ($kept !== [] || $suppressed > 0)) {
            throw new CarveExportError((new StrictLosses($options))->asErrors($kept), $suppressed);
        }

        return new ExportResult($output, $kept, $suppressed);
    }

    /**
     * Findings::paths() over the readonly tree: each node's JSON pointer through its node slots.
     *
     * @return \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, string>
     */
    private function paths(Document $doc): SplObjectStorage
    {
        /** @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, string> $paths */
        $paths = new SplObjectStorage();
        $stack = [[$doc, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            $paths[$node] = $path;
            $slots = NodeSlotOrder::BY_KIND[$node->type()->value];
            if ($this->writesFallback && in_array(self::FALLBACK, $slots, true)) {
                // The slot that is visited last gives the path of a shared node.
                $slots = array_unique([self::FALLBACK, ...$slots]);
            }
            foreach ($slots as $slot) {
                if ($slot === self::SLOTS && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
                    foreach ($node->slots->items ?? [] as $name => $items) {
                        foreach ($items as $at => $item) {
                            $stack[] = [$item, $path . '/slots/' . $name . '/' . $at];
                        }
                    }

                    continue;
                }
                if (str_contains($slot, '.') || !property_exists($node, $slot)) {
                    continue;
                }
                $value = $node->{$slot};
                if ($value instanceof Node) {
                    $stack[] = [$value, $path . '/' . $slot];
                } elseif (is_array($value)) {
                    foreach ($value as $at => $item) {
                        if ($item instanceof Node) {
                            $stack[] = [$item, $path . '/' . $slot . '/' . $at];
                        }
                    }
                }
            }
        }

        return $paths;
    }
}
