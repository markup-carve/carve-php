<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * Raw HTML of Markdown stays raw, as the 0.1 importer kept it: a block behind a placeholder, inline HTML as `data-carve-raw`.
 *
 * @internal
 */
final class RawHtmlRenderer implements NodeRendererInterface
{
    public function __construct(
        private Sink $sink,
        private ?GfmAssessments $assessments = null,
        private ?GfmSemanticTags $tags = null,
    ) {
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if ($node instanceof HtmlBlock) {
            return $this->sink->rawBlock('html', $node->getLiteral());
        }

        if (!$node instanceof HtmlInline) {
            return Sink::rawInline('html', '');
        }
        if ($this->tags?->holds($node) === true) {
            return $node->getLiteral();
        }

        return Sink::rawInline('html', $this->trimmedSpan($node->getLiteral(), $this->assessments?->lineOf($node)));
    }

    /**
     * carve#2804: a raw span cannot end a content line in whitespace, so the span keeps its text without it.
     */
    private function trimmedSpan(string $value, ?int $line): string
    {
        if (!str_contains($value, " \n") && !str_contains($value, "\t\n") && preg_match('/[ \t]\r/', $value) !== 1) {
            return $value;
        }

        return preg_replace_callback('/[ \t]+(?=\r\n?|\n)/', function (array $space) use ($value, $line): string {
            $this->sink->losses[] = new Diagnostic(
                new RecordCode(
                    'raw-span-whitespace-trimmed',
                ),
                Severity::Warning,
                Channel::RenderLoss,
                'A raw span ends a content line in whitespace, which Carve drops; the whitespace did not reach the converted source',
                foreignType: 'htmlText',
                sourceLine: $line === null ? null : $line + preg_match_all('/\r\n?|\n/', substr($value, 0, $space[0][1])),
                fidelity: $line === null ? null : Fidelity::Degraded,
                confidence: $line === null ? null : Confidence::Exact,
            );

            return '';
        }, $value, flags: PREG_OFFSET_CAPTURE) ?? $value;
    }
}
