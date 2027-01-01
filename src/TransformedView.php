<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Html\LossOrder;
use MarkupCarve\Carve\Html\RenderLossRange;
use MarkupCarve\Carve\Resolve\Facts;

/**
 * The resolved view of a render after the heading shift and the document transforms, with what its HTML and findings need.
 *
 * @internal
 */
final readonly class TransformedView
{
    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param string|null $source
     * @param \MarkupCarve\Carve\Resolve\Facts|null $facts
     * @param \MarkupCarve\Carve\Diagnostics\Findings $findings The parse findings of a source.
     * @param \MarkupCarve\Carve\Node $findingsRoot The tree whose nodes the parse findings name.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $failures The failed transforms.
     * @param \MarkupCarve\Carve\Node|null $shiftAbove The first heading the shift raised above level 6.
     * @param string|null $shiftPath Its place before the transforms.
     */
    public function __construct(
        public Node $doc,
        public ?string $source,
        public ?Facts $facts,
        public Findings $findings,
        public Node $findingsRoot,
        public array $failures,
        public ?Node $shiftAbove,
        public ?string $shiftPath,
    ) {
    }

    /**
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $parseEntries Whether the caller reads the parse channel.
     */
    public function result(EngineOptions $opts, bool $parseEntries): RenderResult
    {
        [$doc, $source] = [$this->doc, $this->source];
        [$html, $log] = HtmlRenderer::renderWithLog($doc, $opts, $source, $this->facts, true, $this->shiftAbove, true);
        $entries = $parseEntries ? $this->findings->finish($this->findingsRoot) : [];
        array_push($entries, ...$this->failures);
        if (count($log->entries) > 1) {
            (new LossOrder($doc))->apply($log);
        }
        $losses = $log->entries === [] ? [] : (new RenderLossRange())->findings($log, $source, $doc)->finish($doc);
        foreach ($losses as $i => $loss) {
            $entry = $log->entries[$i];
            $severity = $opts->strictLosses ? Severity::Error : Severity::from($entry['severity']);
            $path = $entry['code'] === HeadingShift::CODE ? $this->shiftPath : $loss->path;
            // C2-W-138: on source the path names the node. The clause cases keep the field for a link and an image.
            $isNode = $entry['node']?->type === NodeType::Autolink->value && ($source !== null || $loss->file !== null);
            if ($path !== null && $entry['field'] !== null && !$isNode) {
                $path .= '/' . str_replace(['~', '/'], ['~0', '~1'], $entry['field']);
            }
            $entries[] = new Diagnostic(
                new RecordCode(
                    $entry['code'],
                ),
                $severity,
                Channel::from($entry['channel']),
                $entry['message'],
                $path,
                $loss->range,
                $loss->file,
                includedBy: $loss->includedBy,
            );
        }

        if ($log->escapedRaw && $opts->replay?->facts !== null) {
            $opts->replay->facts->escapedRawHtml = true;
        }

        return (new StrictLosses($opts))->record($html, $entries);
    }

    /**
     * What `render()` writes for the view; no transform runs again.
     */
    public function html(EngineOptions $opts): string
    {
        $strict = new StrictLosses($opts);

        return $strict->html($this->result($strict->keepingOne(), $opts->strictLosses));
    }
}
